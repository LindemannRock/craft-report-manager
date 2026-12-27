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
use craft\elements\Category;
use craft\elements\Entry;
use lindemannrock\reportmanager\datasources\FormieDataSource;
use lindemannrock\reportmanager\tests\Support\FormieExportTestCase;
use ReflectionMethod;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Agree;
use verbb\formie\fields\Categories;
use verbb\formie\fields\Entries;
use verbb\formie\fields\Group;
use verbb\formie\fields\MultiLineText;
use verbb\formie\fields\Repeater;
use verbb\formie\fields\Table;
use verbb\formie\fields\Users;
use verbb\formie\Formie;
use verbb\formie\models\FieldLayout;

/**
 * @since 5.7.0
 */
final class FormieAnswerExportTest extends FormieExportTestCase
{
    private const HEADERS = ['Items', 'Guests', 'Articles', 'Topics', 'People', 'Consent', 'Details', 'Marker'];

    public function testSavedAnswersReachOrderedCheckpointsAndDownloads(): void
    {
        $entry = Entry::find()->section('reportFixtureEntries')->one();
        $category = Category::find()->group('reportFixtureCategories')->one();
        $first = $this->createTestUser(self::MARKER . 'left');
        $second = $this->createTestUser(self::MARKER . 'right');
        $agree = ['checkedValue' => 'Accepté', 'uncheckedValue' => '拒否'];
        $form = $this->answerForm([
            $this->tableQuestion(),
            $this->question('guests', Repeater::class, [
                $this->question('note', MultiLineText::class),
                $this->question('article', Entries::class),
                $this->question('choice', Agree::class) + $agree,
            ]),
            $this->question('articles', Entries::class),
            $this->question('topics', Categories::class),
            $this->question('people', Users::class) + ['displayType' => 'checkboxes'],
            $this->question('consent', Agree::class) + $agree,
            $this->question('details', Group::class, [$this->question('topic', Categories::class)]),
            $this->question('marker'),
        ]);
        $handles = array_map('strtolower', self::HEADERS);
        $source = new FormieDataSource();
        $legacy = new ReflectionMethod($source, 'legacyValue');
        $expected = [];
        $text = "A, 二\n🍎";
        foreach ([true, false, null] as $index => $accepted) {
            $marker = 'row' . $index;
            $items = [['col1' => '0', 'col2' => $text], ['col1' => '0', 'col2' => '']];
            $guests = [
                ['choice' => false, 'article' => [$entry->id], 'note' => $text],
                ['choice' => true, 'article' => [$entry->id], 'note' => '0'],
            ];
            $answers = $accepted === null ? [] : [
                'items' => array_slice($items, 0, $index + 1),
                'guests' => array_slice($guests, 0, $index + 1),
                'articles' => [$entry->id], 'topics' => [$category->id],
                'people' => $accepted ? [$first->id] : [$second->id, $first->id],
                'consent' => $accepted, 'details' => ['topic' => [$category->id]],
            ];
            $saved = $this->saveAnswers($form, $answers + ['marker' => $marker]);
            $modern = method_exists($saved, 'getFieldValueForReport');
            self::assertSame($accepted ?? ($modern ? false : null), $saved->getFieldValue('consent'));
            $row = ['', '', '', '', '', $modern ? '拒否' : '', '', $marker];
            if ($accepted !== null) {
                self::assertSame($answers['people'], $saved->getFieldValue('people')->ids());
                self::assertSame($text, $saved->getFieldValue('items')[0]['col2']);
                self::assertCount($index + 1, $saved->getFieldValue('guests'));
                $row = [
                    "$text, 0" . ($accepted ? '' : "\n, 0"),
                    "$text, $entry->title, 拒否" . ($accepted ? '' : "\n0, $entry->title, Accepté"),
                    $entry->title, $category->title, ($accepted ? '' : "$second->email, ") . $first->email,
                    $accepted ? 'Accepté' : '拒否', $category->title, $marker,
                ];
            }
            // Exercise the legacy converter on the default Formie 4 installation too.
            foreach ($handles as $column => $handle) {
                $preparations = 0;
                $value = $saved->getFieldValue($handle);
                if ($handle === 'people') {
                    $value->on(\craft\elements\db\ElementQuery::EVENT_BEFORE_PREPARE, static function() use (&$preparations) {
                        $preparations++;
                    });
                }
                $actual = $legacy->invoke($source, $saved->getFieldByHandle($handle), $saved, $value);
                if ($handle === 'people') {
                    self::assertLessThanOrEqual(1, $preparations);
                }
                self::assertSame($row[$column], $actual, $handle);
            }
            array_unshift($expected, $row);
        }

        $data = $source->exportToArray($form->id, $handles);
        self::assertSame(self::HEADERS, array_values($data['headers']));
        self::assertSame($expected, $data['rows']);
        $this->checkDelivery($form, self::HEADERS, $expected, []);
    }

    public function testLargeSavedRowsRemainCompleteBeforeSpreadsheetLimits(): void
    {
        $form = $this->answerForm([$this->tableQuestion(), $this->question('guests', Repeater::class, [
            $this->question('guest'), $this->question('hiddenAnswer') + ['enabled' => false],
        ]), ['handle' => 'longitems', 'label' => 'Longitems'] + $this->tableQuestion()]);
        $rows = $longRows = [];
        $source = new FormieDataSource();
        $legacy = new ReflectionMethod($source, 'legacyValue');
        foreach ([254, 255] as $count) {
            $items = $guests = $lines = $names = [];
            foreach (range(1, $count) as $i) {
                $name = (string)$i;
                $items[] = ['col1' => '0', 'col2' => $name];
                $guests[] = ['guest' => (string)$i, 'hiddenAnswer' => 'excluded'];
                $lines[] = "$name, 0";
                $names[] = (string)$i;
            }
            // Include the separator and zero in each projected UTF-16 length.
            $length = $count === 254 ? 32767 : 32768;
            $long = '😀' . str_repeat('x', $length - 5);
            $saved = $this->saveAnswers($form, [
                'items' => $items, 'guests' => $guests, 'longitems' => [['col1' => '0', 'col2' => $long]],
            ]);
            self::assertTrue("$long, 0" === $source->exportToArray($form->id, ['longitems'])['rows'][0][0]);
            foreach (['items' => $lines, 'guests' => $names] as $handle => $expected) {
                $value = $saved->getFieldValue($handle);
                self::assertCount($count, $value);
                $value[0]['unknown'] = 'excluded';
                self::assertTrue(implode("\n", $expected) === $legacy->invoke($source, $saved->getFieldByHandle($handle), $saved, $value));
            }
            if ($count === 254) {
                $this->checkDelivery($form, ['Items', 'Guests', 'Longitems'], [[implode("\n", $lines), implode("\n", $names), "$long, 0"]], []);
            }
            array_unshift($longRows, ["$long, 0"]);
            array_unshift($rows, [implode("\n", $lines), implode("\n", $names)]);
        }
        self::assertTrue($rows === $source->exportToArray($form->id, ['items', 'guests'])['rows']);
        $this->checkDelivery($form, ['Items', 'Guests'], $rows, [], 'A');
        $this->checkDelivery($form, ['Guests'], array_map(static fn($row) => [$row[1]], $rows), [], 'A');
        $this->checkDelivery($form, ['Longitems'], $longRows, [], 'A');
    }

    public function testSavedMultilineTextAndOverlappingEscapes(): void
    {
        $form = $this->answerForm([$this->question('note', MultiLineText::class)]);
        $rows = [];
        foreach (["日本 😀\r\n_x0041_\rEnd", '_x0041_x0042_'] as $index => $note) {
            $saved = $this->saveAnswers($form, ['note' => $note]);
            // Formie 3 normalizes multiline values when saving the submission.
            if (!method_exists($saved, 'getFieldValueForReport')) {
                $note = str_replace(["\r\n", "\r"], "\n", $note);
            }
            self::assertSame($note, $saved->getFieldValue('note'));
            array_unshift($rows, [$note]);
            $this->checkDelivery($form, ['Note'], $rows, [], $index === 0 ? null : 'A');
        }
    }

    public function testMissingLabelsAndRestrictedSelectionsRespectSavedValues(): void
    {
        $form = $this->answerForm([$this->question('choice', Agree::class), $this->question('people', Users::class)]);
        $user = $this->createTestUser(self::MARKER . 'related');
        $saved = $this->saveAnswers($form, ['choice' => '0', 'people' => [$user->id]]);
        $source = new FormieDataSource();
        $legacy = new ReflectionMethod($source, 'legacyValue');
        $field = clone $saved->getFieldByHandle('choice');
        self::assertInstanceOf(Agree::class, $field);
        $field->checkedValue = '';
        $field->uncheckedValue = null;
        self::assertFalse($saved->getFieldValue('choice'));
        foreach ([[true, '1'], [false, '0'], ['0', '0'], [null, '']] as [$value, $expected]) {
            self::assertSame($expected, $legacy->invoke($source, $field, $saved, $value));
        }
        $field->checkedValue = '0';
        self::assertSame('0', $legacy->invoke($source, $field, $saved, true));

        $people = $saved->getFieldByHandle('people');
        $query = $saved->getFieldValue('people');
        self::assertSame($user->email, $legacy->invoke($source, $people, $saved, $query));
        self::assertSame('', $legacy->invoke($source, $people, $saved, (clone $query)->andWhere(['elements.id' => -1])));
        self::assertTrue(Craft::$app->getElements()->deleteElement($user));
        $fresh = Submission::find()->id($saved->id)->one();
        self::assertSame('', $legacy->invoke($source, $people, $fresh, $fresh->getFieldValue('people')));
    }

    public function testPrivateUploadsUseFilenamesAlongsideTagTitles(): void
    {
        $directory = $this->createTrackedTempDirectory('private-answers-');
        $fs = new \craft\fs\Local([
            'name' => 'Private answers', 'handle' => 'privateAnswers', 'hasUrls' => false,
            'path' => $directory,
        ]);
        $volume = new \craft\models\Volume([
            'name' => 'Survey uploads', 'handle' => 'surveyUploads', 'fsHandle' => $fs->handle,
        ]);
        $group = new \craft\models\TagGroup(['name' => 'Survey tags', 'handle' => 'surveyTags']);
        self::assertTrue(Craft::$app->getFs()->saveFilesystem($fs));
        try {
            self::assertTrue(Craft::$app->getVolumes()->saveVolume($volume));
            self::assertTrue(Craft::$app->getTags()->saveTagGroup($group));
            $tag = new \craft\elements\Tag(['groupId' => $group->id, 'title' => 'Topic 二']);
            self::assertTrue(Craft::$app->getElements()->saveElement($tag, updateSearchIndex: false));
            $this->trackElementForCleanup((int)$tag->id);
            $asset = new \craft\elements\Asset();
            $asset->tempFilePath = $this->createTrackedTempDirectory('upload-') . '/sample.txt';
            file_put_contents($asset->tempFilePath, 'sample');
            $asset->setFilename('sample.txt');
            $asset->newFolderId = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id;
            $asset->setVolumeId($volume->id);
            $asset->setScenario(\craft\elements\Asset::SCENARIO_CREATE);
            self::assertTrue(Craft::$app->getElements()->saveElement($asset, updateSearchIndex: false));
            $this->trackElementForCleanup((int)$asset->id);
            self::assertNull($asset->getUrl());
            $form = $this->answerForm([
                $this->question('topics', \verbb\formie\fields\Tags::class),
                $this->question('attachment', \verbb\formie\fields\FileUpload::class) + ['restrictFiles' => false, 'uploadLocationSource' => 'volume:' . $volume->uid],
            ]);
            $saved = $this->saveAnswers($form, ['topics' => [$tag->id], 'attachment' => [$asset->id]]);
            $source = new FormieDataSource();
            $legacy = new ReflectionMethod($source, 'legacyValue');
            foreach (['topics' => $tag->title, 'attachment' => 'sample.txt'] as $handle => $label) {
                self::assertSame($label, $legacy->invoke($source, $saved->getFieldByHandle($handle), $saved, $saved->getFieldValue($handle)));
            }
            $rows = [[$tag->title, 'sample.txt']];
            self::assertSame($rows, $source->exportToArray($form->id, ['topics', 'attachment'])['rows']);
            $this->checkDelivery($form, ['Topics', 'Attachment'], $rows, []);
        } finally {
            if ($group->id) {
                Craft::$app->getTags()->deleteTagGroup($group);
            }
            if ($volume->id) {
                Craft::$app->getVolumes()->deleteVolume($volume);
            }
            Craft::$app->getFs()->removeFilesystem($fs);
        }
    }

    private function tableQuestion(): array
    {
        return $this->question('items', Table::class) + ['defaults' => [], 'columns' => [
            'col2' => ['handle' => 'item', 'type' => 'multiline', 'heading' => 'Item'],
            'col1' => ['handle' => 'amount', 'type' => 'number', 'heading' => 'Amount'],
        ]];
    }

    private function answerForm(array $questions): Form
    {
        $form = new Form([
            'title' => 'Survey', 'handle' => 'answerSurvey',
            'defaultStatusId' => Formie::$plugin->getStatuses()->getDefaultStatus()->id,
        ]);
        $layout = new FieldLayout();
        $layout->setPages([['label' => 'Questions', 'rows' => [['fields' => $questions]]]]);
        $form->setFormLayout($layout);
        self::assertTrue(Craft::$app->getElements()->saveElement($form, updateSearchIndex: false));
        $this->trackElementForCleanup((int)$form->id);
        return $form;
    }

    private function saveAnswers(Form $form, array $answers): Submission
    {
        $submission = new Submission([
            'formId' => $form->id, 'statusId' => $form->defaultStatusId,
            'title' => 'Answers', 'isIncomplete' => false, 'isSpam' => false,
        ]);
        $submission->setFieldValues($answers);
        self::assertTrue(Craft::$app->getElements()->saveElement($submission, updateSearchIndex: false));
        $this->trackElementForCleanup((int)$submission->id);
        $saved = Submission::find()->id($submission->id)->one();
        self::assertInstanceOf(Submission::class, $saved);
        return $saved;
    }
}
