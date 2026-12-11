<?php
/**
 * LindemannRock Report Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\tests\Integration;

use lindemannrock\reportmanager\datasources\FormieDataSource;
use lindemannrock\reportmanager\tests\TestCase;
use ReflectionMethod;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Password;
use verbb\formie\fields\Radio;
use verbb\formie\fields\Table;
use verbb\formie\models\FieldLayout;

/**
 * @since 5.6.5
 */
final class FormieSubmissionExportTest extends TestCase
{
    public function testReportCellsPreserveRowsLabelsAndZeroAndOmitPasswords(): void
    {
        $layout = new FieldLayout();
        $layout->setPages([['label' => 'Details', 'rows' => [['fields' => [
            ['uid' => \craft\helpers\StringHelper::UUID(), 'type' => Table::class, 'label' => 'Counts', 'handle' => 'counts', 'columns' => [
                'col1' => ['handle' => 'amount', 'type' => 'number', 'heading' => 'Amount'],
            ]],
            ['uid' => \craft\helpers\StringHelper::UUID(), 'type' => Radio::class, 'label' => 'Plan', 'handle' => 'plan', 'options' => [
                ['label' => 'Standard plan', 'value' => 'standard'],
            ]],
            ['uid' => \craft\helpers\StringHelper::UUID(), 'type' => Password::class, 'label' => 'Password', 'handle' => 'secret'],
        ]]]]]);
        $form = new Form(['handle' => 'cellTest']);
        $form->setFormLayout($layout);
        $submission = new Submission();
        $submission->setForm($form);
        $submission->setFieldValue('counts', [['col1' => '0'], ['col1' => '42']]);
        $submission->setFieldValue('plan', 'standard');
        $submission->setFieldValue('secret', 'private-test-value');

        $source = new FormieDataSource();
        $read = new ReflectionMethod($source, 'getSubmissionFieldValue');
        self::assertSame("0\n42", $read->invoke($source, $submission, 'counts'));
        self::assertSame('Standard plan', $read->invoke($source, $submission, 'plan'));
        self::assertSame('', $read->invoke($source, $submission, 'secret'));
    }
}
