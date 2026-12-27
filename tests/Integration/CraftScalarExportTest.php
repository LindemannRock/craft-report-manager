<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\tests\Integration;

use Craft;
use craft\fields\data\JsonData;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\reportmanager\controllers\ExportsController;
use lindemannrock\reportmanager\export\ExportContinuation;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\ReportManager;
use lindemannrock\reportmanager\services\DataSourcesService;
use lindemannrock\reportmanager\storage\ExportWorkStorage;
use lindemannrock\reportmanager\tests\Stubs\StubExportVolume;
use lindemannrock\reportmanager\tests\Support\ExportStepQueue;
use lindemannrock\reportmanager\tests\TestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * @since 5.7.0
 */
final class CraftScalarExportTest extends TestCase
{
    private const FIELDS = ['title', 'dateCreated', 'smallAmount', 'details', 'switchOff', 'switchOn', 'switchDefault', 'clockTime', 'midnightTime', 'unsetTime', 'datedValue'];
    private const HEADERS = ['Title', 'Date Created', 'SmallAmount', 'Details', 'Off', 'On', 'Default', 'Clock', 'Midnight', 'Unset', 'Dated'];

    public static function sources(): iterable
    {
        yield 'entries' => ['entries', 'Entries', 'Entry', 'Section Name'];
        yield 'categories' => ['categories', 'Categories', 'Category', 'Category Group Name'];
    }

    public function testJsonFieldRetainsNormalizedShapesAndRequestErrors(): void
    {
        $source = new \lindemannrock\reportmanager\datasources\EntriesDataSource();
        $entry = \craft\elements\Entry::find()->section('reportFixtureEntries')->one();
        self::assertInstanceOf(\craft\elements\Entry::class, $entry);
        $field = $entry->getFieldLayout()->getFieldByHandle('details');
        self::assertInstanceOf(\craft\fields\Json::class, $field);
        $format = new \ReflectionMethod($source, 'formatCraftField');
        $previous = ini_get('serialize_precision');
        $locale = setlocale(LC_NUMERIC, '0');
        try {
            ini_set('serialize_precision', '3');
            foreach ([
                [[], '[]'],
                [new \stdClass(), '{}'],
                [(object)['0' => 123456.78, '1' => []], '{"0":123456.78,"1":[]}'],
                [['key"quoted' => ['000', false, null]], '{"key\\"quoted":["000",false,null]}'],
                [123456.78, '123456.78'],
                [1.0, '1.0'],
                [-0.0, '-0.0'],
                ['0012', '"0012"'],
                [false, 'false'],
                [null, 'null'],
            ] as [$value, $text]) {
                $entry->setFieldValue('details', new JsonData($value));
                self::assertSame($text, $format->invoke($source, $entry, 'details'));
            }
            $entry->setFieldValue('details', $field->normalizeValueFromRequest('{invalid', $entry));
            self::assertSame('{invalid', $format->invoke($source, $entry, 'details'));
            $entry->setFieldValue('details', null);
            self::assertSame('', $format->invoke($source, $entry, 'details'));
            self::assertSame('', $format->invoke($source, $entry, 'missingHandle'));
            foreach (['2000-01-01', '2026-07-20'] as $day) {
                $entry->setFieldValue('clockTime', new \DateTime("$day 03:04:05"));
                self::assertSame('03:04:05', $format->invoke($source, $entry, 'clockTime'));
            }
            $entry->setFieldValue('details', $field->normalizeValueFromRequest('1e999', $entry));
            $this->expectException(\JsonException::class);
            $this->expectExceptionCode(JSON_ERROR_INF_OR_NAN);
            $format->invoke($source, $entry, 'details');
        } finally {
            $after = [ini_get('serialize_precision'), setlocale(LC_NUMERIC, '0')];
            ini_set('serialize_precision', $previous);
            setlocale(LC_NUMERIC, $locale);
            self::assertSame(['3', $locale], $after);
        }
    }

    public static function fieldCases(): iterable
    {
        foreach (self::sources() as $source => [$handle, $plural]) {
            yield "$source JSON" => [$handle, $plural, 'details', 123456.78];
            yield "$source switch" => [$handle, $plural, 'switchOff', '0'];
            yield "$source time" => [$handle, $plural, 'clockTime', '03:04:05'];
        }
    }

    #[DataProvider('fieldCases')]
    public function testSelectedRecordPreservesFieldMeaning(string $handle, string $plural, string $field, mixed $expected): void
    {
        $source = (new DataSourcesService())->getDataSource($handle);
        self::assertInstanceOf(\lindemannrock\reportmanager\datasources\ResumableDataSourceInterface::class, $source);
        $id = array_column($source->getAvailableEntities(), 'id', 'name')["Report Fixture $plural"];
        $options = ['siteIds' => [Craft::$app->getSites()->getPrimarySite()->id]];
        $previous = ini_get('serialize_precision');
        try {
            ini_set('serialize_precision', '5');
            $identity = array_values(iterator_to_array($source->getExportSelection($id, $options)))[0];
            $value = $source->exportSelectedRecord($id, $identity, [$field], $options)['rows'][0][0];
            self::assertSame($expected, $field === 'details' ? json_decode($value, true, flags: JSON_THROW_ON_ERROR)['nested'][0] : $value);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    #[DataProvider('sources')]
    public function testSavedFieldsReachCheckpointsAndDownloads(string $handle, string $plural, string $singular, string $label): void
    {
        $app = Craft::$app;
        $saved = [$app->getRequest(), $app->getResponse(), $app->getQueue(), $app->getVolumes()];
        $previous = [ini_get('precision'), ini_get('serialize_precision'), setlocale(LC_NUMERIC, '0'), $app->getTimeZone()];
        $directory = $this->createTrackedTempDirectory('craft-fields-');
        $this->settings()->exportVolumeUid = '';
        $this->settings()->exportPath = $directory;
        $this->settings()->csvIncludeBom = false;
        $this->settings()->csvDelimiter = ',';
        try {
            $app->set('request', new Request(['enableCookieValidation' => false, 'enableCsrfValidation' => false]));
            $admin = $this->createTestUser(self::MARKER . 'scalar_admin', ['admin' => true]);
            $admin->admin = true;
            self::assertTrue($app->getElements()->saveElement($admin, false));
            $this->actingAs($admin);
            $queue = new ExportStepQueue();
            $app->set('queue', $queue);
            $source = (new DataSourcesService())->getDataSource($handle);
            $ids = array_column($source->getAvailableEntities(), 'id', 'name');
            $name = "Report Fixture $plural";
            $other = "Report Plain $plural";
            $options = ['fieldHandles' => self::FIELDS, 'dateRange' => 'all', 'siteIds' => [$app->getSites()->getPrimarySite()->id]];
            $record = $source->getRecords($ids[$name], $options)[0];
            $missing = $source->getRecords($ids[$other], $options)[0];
            self::assertNull($missing->getFieldLayout()->getFieldByHandle('switchOff'));
            $json = $record->getFieldValue('details');
            self::assertInstanceOf(JsonData::class, $json);
            $data = $json->getValue();
            self::assertSame([123456.78, 0.0000123456789, '0007', '9007199254740993', false, true, 0, null, []], $data['nested']);
            self::assertSame('Å', $data['a/b']);
            self::assertFalse($record->getFieldValue('switchOff'));
            self::assertTrue($record->getFieldValue('switchOn'));
            self::assertTrue($record->getFieldValue('switchDefault'));
            self::assertSame(123456.78, $record->getFieldValue('smallAmount'));
            foreach (['clockTime' => '03:04:05', 'midnightTime' => '00:00:00', 'unsetTime' => null] as $field => $clock) {
                self::assertSame($clock, $record->getFieldLayout()->getFieldByHandle($field)->serializeValue($record->getFieldValue($field), $record));
            }
            ini_set('serialize_precision', '-1');
            $text = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $date = new \DateTimeImmutable('2020-02-03 12:34 UTC');
            $row = ["Report Fixture $singular", $record->dateCreated->format('Y-m-d H:i:s'), '123456.78', $text, '0', '1', '1', '03:04:05', '00:00:00', '', $date->setTimezone(new \DateTimeZone($previous[3]))->format('Y-m-d H:i:s')];
            $blank = [$other, "Report Plain $singular", $missing->dateCreated->format('Y-m-d H:i:s'), ...array_fill(0, count(self::FIELDS) - 2, '')];
            foreach (['-1', '5'] as $precision) {
                ini_set('serialize_precision', $precision);
                ini_set('precision', '5');
                setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'C');
                $locale = setlocale(LC_NUMERIC, '0');
                $mapped = $source->exportToArray($ids[$name], self::FIELDS, $options);
                self::assertSame(self::HEADERS, array_values($mapped['headers']));
                self::assertSame([$row], $mapped['rows']);
                self::assertSame($data, json_decode($mapped['rows'][0][3], true, flags: JSON_THROW_ON_ERROR));
                self::assertSame([$precision, '5', $locale], [ini_get('serialize_precision'), ini_get('precision'), setlocale(LC_NUMERIC, '0')]);
            }
            foreach (['Asia/Dubai', 'America/Los_Angeles'] as $zone) {
                $app->setTimeZone($zone);
                $local = $source->exportToArray($ids[$name], self::FIELDS, $options)['rows'][0];
                self::assertSame(['03:04:05', '00:00:00', ''], array_slice($local, 7, 3));
                self::assertSame($date->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i:s'), $local[10]);
            }
            $app->setTimeZone($previous[3]);
            foreach ([false, true] as $combined) {
                if ($combined) {
                    $this->useVolume($directory);
                }
                $headers = $combined ? [$label, ...self::HEADERS] : self::HEADERS;
                $rows = $combined ? [[$name, ...$row], $blank] : [$row];
                foreach (['csv', 'json', 'xlsx'] as $format) {
                    foreach ([false, true] as $queued) {
                        $export = $combined
                            ? $this->exports->createCombinedExport($handle, [$ids[$name], $ids[$other]], $format, $options)
                            : $this->exports->createExport($handle, $ids[$name], $format, $options);
                        try {
                            if ($queued) {
                                $this->runQueue($queue, $export, $headers, $rows, $directory);
                            } else {
                                self::assertNotNull($this->exports->generateImmediateExport($export->id, $export->uid));
                            }
                            $export->refresh();
                            self::assertTrue($export->isCompleted(), (string)$export->errorMessage);
                            self::assertSame(count($rows), (int)$export->recordCount);
                            $bytes = $this->download($export);
                            self::assertSame((int)$export->fileSize, strlen($bytes));
                            self::assertSame($rows, $this->parseDownload($format, $bytes, $headers));
                        } finally {
                            self::assertTrue($this->exports->deleteExport($export->id));
                        }
                    }
                }
            }
        } finally {
            ini_set('precision', $previous[0]);
            ini_set('serialize_precision', $previous[1]);
            setlocale(LC_NUMERIC, $previous[2]);
            $app->setTimeZone($previous[3]);
            foreach (['request', 'response', 'queue', 'volumes'] as $index => $component) {
                $app->set($component, $saved[$index]);
            }
        }
    }

    private function useVolume(string $directory): void
    {
        $fs = new \craft\fs\Local(['handle' => 'fields', 'name' => 'Fields', 'path' => $directory]);
        $volume = new StubExportVolume($fs, ['uid' => '__rm_test_fields', 'handle' => 'fields', 'name' => 'Fields', 'subpath' => 'nested']);
        $volumes = $this->createMock(\craft\services\Volumes::class);
        $volumes->method('getVolumeByUid')->with($volume->uid)->willReturn($volume);
        Craft::$app->set('volumes', $volumes);
        $this->settings()->exportVolumeUid = $volume->uid;
    }

    private function runQueue(ExportStepQueue $queue, ExportRecord $export, array $headers, array $rows, string $directory): void
    {
        self::assertTrue($this->exports->queueExportGeneration($export, $export->isCombinedExport()));
        $checked = false;
        for ($step = 0; $queue->messages && $step < 12; $step++) {
            $message = array_shift($queue->messages);
            $phase = $export->getMetadataArray()[ExportContinuation::STATE_KEY]['phase'] ?? '';
            if ($phase === 'rows' && !$export->isCombinedExport()) {
                $job = $queue->serializer->unserialize($message);
                self::assertInstanceOf(\lindemannrock\reportmanager\jobs\GenerateExportJob::class, $job);
                $spool = $directory . '/messages.json';
                // Simulate a host that refuses serialization precision changes even during bootstrap.
                $lock = $directory . '/locked.php';
                file_put_contents($lock, <<<'LOCK'
<?php
function ini_set(string $option, mixed $value): string|false
{
    return $option === 'serialize_precision' ? false : ini_alter($option, $value);
}
LOCK);
                foreach (['chunk', '-'] as $boundary) {
                    $process = new Process([
                        PHP_BINARY, '-d', 'disable_functions=ini_set', '-d', 'auto_prepend_file=' . $lock,
                        '-d', 'precision=4', '-d', 'serialize_precision=3',
                        dirname(__DIR__) . '/Fixtures/Project/export-worker.php',
                        (string)$export->id, (string)$job->sequence, $spool, $boundary,
                    ]);
                    try {
                        $process->run();
                    } catch (\Symfony\Component\Process\Exception\ProcessSignaledException $exception) {
                        self::assertSame('chunk', $boundary);
                        self::assertSame(SIGKILL, $exception->getSignal());
                    }
                    if ($boundary === 'chunk') {
                        self::assertTrue($process->hasBeenSignaled());
                        self::assertFileDoesNotExist($spool);
                        $export->refresh();
                        self::assertSame('rows', $export->getMetadataArray()[ExportContinuation::STATE_KEY]['phase']);
                        self::assertFileDoesNotExist($export->filePath);
                    } else {
                        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
                        $queue->messages = json_decode(file_get_contents($spool), true, flags: JSON_THROW_ON_ERROR);
                        unlink($spool);
                    }
                }
            } else {
                self::assertTrue($queue->runReserved($message, 1));
            }
            $export->refresh();
            $state = $export->getMetadataArray()[ExportContinuation::STATE_KEY];
            if ($state['phase'] === 'assembly') {
                $work = new ExportWorkStorage($export);
                self::assertSame($headers, $work->read('plan')['headers']);
                $parts = [];
                for ($i = $state['firstOutput']; $i <= $state['lastOutput']; $i++) {
                    array_push($parts, ...$work->read('output-' . $i));
                }
                self::assertSame($rows, $parts);
                $checked = true;
            }
        }
        self::assertTrue($checked && !$queue->messages);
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
                self::assertSame($headers, array_keys($record));
            }
            return array_map('array_values', $records);
        }
        if ($format === 'csv') {
            $stream = fopen('php://memory', 'w+b');
            try {
                fwrite($stream, $bytes);
                rewind($stream);
                $records = [];
                while (($row = fgetcsv($stream, escape: '')) !== false) {
                    $records[] = $row;
                }
            } finally {
                fclose($stream);
            }
        } else {
            $path = $this->createTrackedTempDirectory('fields-workbook-') . '/download.xlsx';
            file_put_contents($path, $bytes);
            $book = IOFactory::load($path);
            try {
                $records = $book->getActiveSheet()->toArray('', false, false);
            } finally {
                $book->disconnectWorksheets();
            }
        }
        self::assertSame($headers, array_shift($records));
        return $records;
    }
}
