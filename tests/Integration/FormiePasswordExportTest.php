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
use lindemannrock\reportmanager\datasources\FormieDataSource;
use lindemannrock\reportmanager\tests\Support\FormieExportTestCase;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Group;
use verbb\formie\fields\Password;
use verbb\formie\fields\Repeater;
use verbb\formie\Formie;
use verbb\formie\models\FieldLayout;

/**
 * @since 5.7.0
 */
final class FormiePasswordExportTest extends FormieExportTestCase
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
                $legacy = new \ReflectionMethod($source, 'legacyValue');
                $cell = $legacy->invoke($source, $saved->getFieldByHandle('details'), $saved, $saved->getFieldValue('details'));
                self::assertTrue($cell === 'first, 0');
                $rows = $legacy->invoke($source, $saved->getFieldByHandle('guests'), $saved, $guests);
                self::assertTrue($rows === "one\ntwo");
            }
            $mask = $modern && $populated ? ', ' . $native : '';
            array_unshift($expected, ['', "first$mask, 0", "one$mask\ntwo$mask", $marker]);
        }

        $handles = array_map('strtolower', self::HEADERS);
        $data = $source->exportToArray($form->id, $handles);
        self::assertTrue(array_values($data['headers']) === self::HEADERS);
        $this->checkRows($data['rows'], $expected, $sensitive);
        $this->checkDelivery($form, self::HEADERS, $expected, $sensitive);
    }
}
