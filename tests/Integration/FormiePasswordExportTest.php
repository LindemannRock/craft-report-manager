<?php
/**
 * LindemannRock Report Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\tests\Integration;

use Craft;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\reportmanager\controllers\ExportsController;
use lindemannrock\reportmanager\datasources\FormieDataSource;
use lindemannrock\reportmanager\export\ExportContinuation;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\ReportManager;
use lindemannrock\reportmanager\storage\ExportWorkStorage;
use lindemannrock\reportmanager\tests\Support\ExportStepQueue;
use lindemannrock\reportmanager\tests\TestCase;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Group;
use verbb\formie\fields\Password;
use verbb\formie\fields\Repeater;
use verbb\formie\fields\SingleLineText;
use verbb\formie\Formie;
use verbb\formie\models\FieldLayout;
use ZipArchive;

/**
 * @since 5.7.0
 */
final class FormiePasswordExportTest extends TestCase
{
    private const HEADERS = ['Credential', 'Details', 'Guests', 'Marker'];

    public function testSavedPasswordsStayOutOfProjectedRowsAndDownloads(): void
    {
        $form = new Form([
            'title' => 'Private questions',
            'handle' => 'privateQuestions',
            'defaultStatusId' => Formie::$plugin->getStatuses()->getDefaultStatus()->id,
        ]);
        $layout = new FieldLayout();
        $layout->setPages([['label' => 'Questions', 'rows' => [['fields' => [
            $this->question('credential', Password::class),
            $this->question('details', Group::class, [
                $this->question('before'), $this->question('pin', Password::class), $this->question('after'),
            ]),
            $this->question('guests', Repeater::class, [
                $this->question('guest'), $this->question('code', Password::class),
            ]),
            $this->question('marker'),
        ]]]]]);
        $form->setFormLayout($layout);
        self::assertTrue(Craft::$app->getElements()->saveElement($form, updateSearchIndex: false));
        $this->trackElementForCleanup((int)$form->id);
        $source = new FormieDataSource();
        $expected = [];
        $sensitive = [];
        foreach ([true, false] as $populated) {
            $submission = new Submission([
                'formId' => $form->id, 'statusId' => $form->defaultStatusId,
                'title' => 'Private answers', 'isIncomplete' => false, 'isSpam' => false,
            ]);
            $answers = $populated ? array_map(static fn() => bin2hex(random_bytes(16)), range(1, 4)) : array_fill(0, 4, null);
            $marker = $populated ? 'filled' : 'omitted';
            $submission->setFieldValue('credential', $answers[0]);
            $submission->setFieldValue('details', ['before' => 'first', 'pin' => $answers[1], 'after' => '0']);
            $submission->setFieldValue('guests', [
                ['guest' => 'one', 'code' => $answers[2]], ['guest' => 'two', 'code' => $answers[3]],
            ]);
            $submission->setFieldValue('marker', $marker);
            self::assertTrue(Craft::$app->getElements()->saveElement($submission, updateSearchIndex: false));
            $this->trackElementForCleanup((int)$submission->id);
            $saved = Submission::find()->id($submission->id)->one();
            self::assertInstanceOf(Submission::class, $saved);
            $guests = array_values($saved->getFieldValue('guests'));
            $stored = [$saved->getFieldValue('credential'), $saved->getFieldValue('details')['pin'], $guests[0]['code'], $guests[1]['code']];
            foreach ($stored as $i => $value) {
                if ($populated) {
                    self::assertTrue(is_string($value) && Craft::$app->getSecurity()->validatePassword($answers[$i], $value));
                    array_push($sensitive, $answers[$i], $value);
                } else {
                    self::assertTrue(empty($value));
                }
            }
            $modern = method_exists($saved, 'getFieldValueForReport');
            $native = $modern ? $saved->getFieldValueForReport('credential') : $saved->getValueForExport('credential');
            self::assertTrue($populated ? preg_match('/^•+$/u', (string)$native) === 1 : !$native);
            foreach (['details', 'guests'] as $handle) {
                $projection = $modern ? $saved->getFieldValueForReport($handle) : $saved->getValueForExport($handle);
                $this->checkPrivacy([$projection], $sensitive);
            }
            // Exercise the legacy allowlist even when the package suite installs Formie 4.
            if ($modern) {
                $legacy = new \ReflectionMethod($source, 'legacyGroupValue');
                $cell = $legacy->invoke($source, $saved->getFieldByHandle('details'), $saved, $saved->getFieldValue('details'));
                self::assertTrue($cell === 'first, 0');
            }
            $mask = $modern && $populated ? ', ' . $native : '';
            array_unshift($expected, ['', "first$mask, 0", $modern ? "one$mask\ntwo$mask" : 'Array, Array', $marker]);
        }

        $handles = array_map('strtolower', self::HEADERS);
        $data = $source->exportToArray($form->id, $handles);
        self::assertTrue(array_values($data['headers']) === self::HEADERS);
        $this->checkRows($data['rows'], $expected, $sensitive);
        $this->checkDelivery($form, $handles, $expected, $sensitive);
    }

    private function checkDelivery(Form $form, array $handles, array $expected, array $sensitive): void
    {
        $request = Craft::$app->getRequest();
        $response = Craft::$app->getResponse();
        $queue = Craft::$app->getQueue();
        $steps = new ExportStepQueue();
        $this->settings()->exportVolumeUid = '';
        $this->settings()->exportPath = $this->createTrackedTempDirectory('form-exports-');
        $this->settings()->csvIncludeBom = false;
        $this->settings()->csvDelimiter = ',';
        try {
            Craft::$app->set('request', new Request(['enableCookieValidation' => false, 'enableCsrfValidation' => false]));
            $admin = $this->createTestUser(self::MARKER . 'form_admin', ['admin' => true]);
            $admin->admin = true;
            self::assertTrue(Craft::$app->getElements()->saveElement($admin, false));
            $this->actingAs($admin);
            Craft::$app->set('queue', $steps);
            foreach ([false, true] as $combined) {
                $headers = $combined ? ['Form Name', ...self::HEADERS] : self::HEADERS;
                $rows = $combined ? array_map(static fn($row) => [$form->title, ...$row], $expected) : $expected;
                foreach (['csv', 'json', 'xlsx'] as $format) {
                    foreach ([false, true] as $queued) {
                        $options = ['fieldHandles' => $handles];
                        $export = $combined
                            ? $this->exports->createCombinedExport('formie', [$form->id], $format, $options)
                            : $this->exports->createExport('formie', $form->id, $format, $options);
                        try {
                            if ($queued) {
                                $this->runQueue($steps, $export, $headers, $rows, $sensitive);
                            } else {
                                self::assertNotNull($this->exports->generateImmediateExport($export->id, $export->uid));
                            }
                            $export->refresh();
                            self::assertTrue($export->isCompleted() && (int)$export->recordCount === 2);
                            $download = $this->download($export);
                            self::assertTrue(hash_file('sha256', $export->filePath) === hash('sha256', $download));
                            self::assertSame((int)$export->fileSize, strlen($download));
                            $parsed = $this->parseDownload($format, $download, $headers);
                            $this->checkRows($parsed, $rows, $sensitive);
                        } finally {
                            self::assertTrue($this->exports->deleteExport($export->id));
                        }
                    }
                }
            }
        } finally {
            Craft::$app->set('queue', $queue);
            Craft::$app->set('request', $request);
            Craft::$app->set('response', $response);
        }
    }

    private function runQueue(ExportStepQueue $queue, ExportRecord $export, array $headers, array $rows, array $sensitive): void
    {
        self::assertTrue($this->exports->queueExportGeneration($export));
        $checked = false;
        for ($step = 0; $queue->messages !== [] && $step < 20; $step++) {
            $job = $queue->serializer->unserialize(array_shift($queue->messages));
            $job->execute($queue);
            $export->refresh();
            $state = $export->getMetadataArray()[ExportContinuation::STATE_KEY] ?? [];
            if (($state['phase'] ?? null) === 'assembly') {
                $work = new ExportWorkStorage($export);
                self::assertTrue($work->read('plan')['headers'] === $headers);
                $pending = [];
                for ($part = $state['firstOutput']; $part <= $state['lastOutput']; $part++) {
                    array_push($pending, ...$work->read('output-' . $part));
                }
                $this->checkRows($pending, $rows, $sensitive);
                $checked = true;
            }
        }
        self::assertTrue($checked && $queue->messages === []);
    }

    private function download(ExportRecord $export): string
    {
        Craft::$app->set('response', new Response());
        // Craft clears an output buffer when sending a local file.
        $level = ob_get_level();
        ob_start();
        try {
            $response = (new ExportsController('exports', ReportManager::$plugin))->actionDownload($export->id);
        } finally {
            if (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        [$stream, $start, $end] = $response->stream;
        try {
            return stream_get_contents($stream, $end - $start + 1, $start);
        } finally {
            fclose($stream);
            $response->stream = null;
        }
    }

    private function parseDownload(string $format, string $bytes, array $headers): array
    {
        if ($format === 'json') {
            $records = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            foreach ($records as $record) {
                self::assertTrue(array_keys($record) === $headers);
            }
            return array_map('array_values', $records);
        }

        $rows = [];
        if ($format === 'csv') {
            $stream = fopen('php://memory', 'w+b');
            try {
                fwrite($stream, $bytes);
                rewind($stream);
                while (($row = fgetcsv($stream, escape: '')) !== false) {
                    $rows[] = $row;
                }
            } finally {
                fclose($stream);
            }
        } else {
            $path = $this->createTrackedTempDirectory('form-workbook-') . '/report.xlsx';
            file_put_contents($path, $bytes);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path, ZipArchive::CHECKCONS) === true);
            try {
                $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'), options: LIBXML_NONET);
                foreach ($xml->sheetData->row as $row) {
                    $cells = array_fill(0, count($headers), '');
                    foreach ($row->c as $cell) {
                        $column = ord((string)$cell['r']) - ord('A');
                        self::assertTrue(!isset($cell->f) && (string)$cell['r'] === chr(65 + $column) . (count($rows) + 1));
                        $cells[$column] = (string)$cell->is->t;
                    }
                    $rows[] = $cells;
                }
            } finally {
                $zip->close();
            }
        }
        self::assertTrue(array_shift($rows) === $headers);
        return $rows;
    }

    private function question(string $handle, string $type = SingleLineText::class, array $children = []): array
    {
        $field = ['uid' => StringHelper::UUID(), 'type' => $type, 'label' => ucfirst($handle), 'handle' => $handle];
        if ($children !== []) {
            $field['rows'] = [['fields' => $children]];
        }
        return $field;
    }

    private function checkRows(array $rows, array $expected, array $sensitive): void
    {
        $this->checkPrivacy($rows, $sensitive);
        self::assertTrue($rows === $expected, 'Unexpected report cells or order.');
    }

    private function checkPrivacy(array $rows, array $sensitive): void
    {
        // Keep both inputs and stored hashes out of PHPUnit failure diffs.
        $encoded = serialize($rows);
        foreach ($sensitive as $secret) {
            self::assertFalse(str_contains($encoded, $secret), 'Sensitive answer in export.');
        }
    }
}
