<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\datasources;

use Craft;
use craft\db\Query;
use craft\elements\db\ElementQueryInterface;
use DateTime;
use lindemannrock\base\helpers\DateRangeHelper;
use lindemannrock\base\helpers\PluginHelper;
use verbb\formie\base\ElementField;
use verbb\formie\base\FieldInterface;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Agree;
use verbb\formie\fields\FileUpload;
use verbb\formie\fields\Group;
use verbb\formie\fields\MissingField;
use verbb\formie\fields\Password;
use verbb\formie\fields\Repeater;
use verbb\formie\fields\Table;

/**
 * Formie Data Source
 *
 * Data source integration for Verbb Formie plugin.
 * Provides access to forms and submissions for reporting.
 *
 * @author    LindemannRock
 * @package   ReportManager
 * @since     5.0.0
 */
class FormieDataSource extends BaseDataSource implements ResumableDataSourceInterface
{
    /**
     * @inheritdoc
     */
    public static function handle(): string
    {
        return 'formie';
    }

    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return PluginHelper::getPluginName('formie', 'Formie');
    }

    /**
     * @inheritdoc
     */
    public static function description(): string
    {
        return Craft::t('report-manager', 'Generate reports from Formie form submissions');
    }

    /**
     * @inheritdoc
     */
    public static function uiLabels(): array
    {
        return array_merge(parent::uiLabels(), [
            'entitySingular' => Craft::t('report-manager', 'Form'),
            'entityPlural' => Craft::t('report-manager', 'Forms'),
            'recordSingular' => Craft::t('report-manager', 'submission'),
            'recordPlural' => Craft::t('report-manager', 'submissions'),
            'entitySelectionLabel' => Craft::t('report-manager', 'Forms to Export'),
            'entitySelectionInstructions' => Craft::t('report-manager', 'Select one or more forms to include in this report.'),
            'quickExportEntitySelectionInstructions' => Craft::t('report-manager', 'Select one or more forms to export. Each form will generate a separate export file.'),
            'emptyEntitiesMessage' => Craft::t('report-manager', 'No forms available.'),
            'selectedEntitiesLabel' => Craft::t('report-manager', 'Selected Forms'),
            'combinedPrimaryColumnLabel' => Craft::t('report-manager', 'Form Name'),
            'dateRangeInstructions' => Craft::t('report-manager', 'Filter submissions by date range.'),
            'exportModeInstructions' => Craft::t('report-manager', 'How to handle multiple forms.'),
            'dateFilterInfo' => Craft::t('report-manager', 'Includes submissions from the selected forms whose Filter by date falls within the Date Range.'),
        ]);
    }

    /**
     * @inheritdoc
     */
    public static function dateFieldOptions(): array
    {
        // A submission's dateCreated is its submission time.
        return [
            ['value' => 'dateCreated', 'label' => Craft::t('report-manager', 'Submission Date')],
            ['value' => 'dateUpdated', 'label' => Craft::t('report-manager', 'Date Updated')],
        ];
    }

    /**
     * @inheritdoc
     */
    public static function defaultDateField(): string
    {
        return 'dateCreated';
    }

    /**
     * @inheritdoc
     */
    public static function iconUrl(): ?string
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public static function isAvailable(): bool
    {
        return PluginHelper::isPluginInstalled('formie')
            && PluginHelper::isPluginEnabled('formie');
    }

    /**
     * @inheritdoc
     */
    public function getAvailableEntities(): array
    {
        if (!self::isAvailable()) {
            return [];
        }

        $forms = \verbb\formie\elements\Form::find()->all();

        $rows = (new Query())
            ->from(['s' => '{{%formie_submissions}}'])
            ->innerJoin(['el' => '{{%elements}}'], '[[el.id]] = [[s.id]]')
            ->where([
                'el.draftId' => null,
                'el.revisionId' => null,
                'el.dateDeleted' => null,
                's.isIncomplete' => false,
                's.isSpam' => false,
            ])
            ->select(['formId' => 's.formId', 'cnt' => 'COUNT(*)'])
            ->groupBy('s.formId')
            ->all();

        $counts = array_column($rows, 'cnt', 'formId');

        $entities = [];

        foreach ($forms as $form) {
            if (!$form instanceof \verbb\formie\elements\Form) {
                continue;
            }

            $recordCount = (int) ($counts[$form->id] ?? 0);

            $entities[] = [
                'id' => $form->id,
                'name' => $form->title,
                'handle' => $form->handle,
                'recordCount' => $recordCount,
                'recordLabel' => Craft::t('report-manager', 'submissions'),
            ];
        }

        return $entities;
    }

    /**
     * @inheritdoc
     */
    public function getEntity(int $entityId): ?array
    {
        if (!self::isAvailable()) {
            return null;
        }

        $form = \verbb\formie\elements\Form::find()->id($entityId)->one();

        if (!$form instanceof \verbb\formie\elements\Form) {
            return null;
        }

        return [
            'id' => $form->id,
            'name' => $form->title,
            'handle' => $form->handle,
        ];
    }

    /**
     * @inheritdoc
     */
    public function getEntityFields(int $entityId): array
    {
        if (!self::isAvailable()) {
            return [];
        }

        $form = \verbb\formie\elements\Form::find()->id($entityId)->one();

        if (!$form instanceof \verbb\formie\elements\Form) {
            return [];
        }

        $fields = [];

        // Add system fields
        $fields[] = [
            'handle' => 'id',
            'label' => Craft::t('report-manager', 'Submission ID'),
            'type' => 'system',
            'exportable' => true,
        ];

        $fields[] = [
            'handle' => 'dateCreated',
            'label' => Craft::t('report-manager', 'Date Created'),
            'type' => 'system',
            'exportable' => true,
        ];

        $fields[] = [
            'handle' => 'status',
            'label' => Craft::t('report-manager', 'Status'),
            'type' => 'system',
            'exportable' => true,
        ];

        $fields[] = [
            'handle' => 'ipAddress',
            'label' => Craft::t('report-manager', 'IP Address'),
            'type' => 'system',
            'exportable' => true,
        ];

        // Add form fields
        foreach ($form->getFields() as $field) {
            $fields[] = [
                'handle' => $field->handle,
                'label' => $field->label ?? $field->handle,
                'type' => (new \ReflectionClass($field))->getShortName(),
                'exportable' => true,
            ];
        }

        return $fields;
    }

    /**
     * @inheritdoc
     */
    public function getRecords(int $entityId, array $options = []): array
    {
        if (!self::isAvailable() || $this->getEntity($entityId) === null) {
            return [];
        }
        return $this->exportQuery($entityId, $options)->all();
    }

    /** @inheritdoc */
    public static function supportsExportContinuation(): bool
    {
        return static::class === self::class;
    }

    /** @inheritdoc */
    public function getExportSelection(int $entityId, array $options = []): iterable
    {
        return ElementExportSelection::identities($this->exportQuery($entityId, $options));
    }

    /** @inheritdoc */
    public function exportSelectedRecord(int $entityId, array $identity, array $fieldHandles, array $options = []): array
    {
        return $this->exportToArray($entityId, $fieldHandles, array_merge($options, [
            '_exportIdentity' => $identity,
            'limit' => 1,
            'offset' => 0,
        ]));
    }

    private function exportQuery(int $entityId, array $options): \verbb\formie\elements\db\SubmissionQuery
    {
        $query = \verbb\formie\elements\Submission::find()
            ->formId($entityId)
            ->isIncomplete(false)
            ->isSpam(false)
            ->orderBy([
                'dateCreated' => SORT_DESC,
                'elements.id' => SORT_DESC,
                'elements_sites.siteId' => SORT_DESC,
            ]);

        // Apply site filter
        if (!empty($options['siteIds']) && is_array($options['siteIds'])) {
            $query->siteId($options['siteIds']);
        } else {
            // Include all sites by default
            $query->siteId('*');
        }

        // Apply date range filter against the report's chosen date field
        $this->applyDateFilter($query, $options, $this->dateColumn($this->resolveDateField($options)));

        // Apply status filter
        if (!empty($options['statusId'])) {
            $query->statusId($options['statusId']);
        }

        // Apply limit and offset
        if (!empty($options['limit'])) {
            $query->limit($options['limit']);
        }

        if (!empty($options['offset'])) {
            $query->offset($options['offset']);
        }

        ElementExportSelection::restrict($query, $options);

        return $query;
    }

    /**
     * @inheritdoc
     */
    public function getRecordCount(int $entityId, array $options = []): int
    {
        if (!self::isAvailable()) {
            return 0;
        }

        $query = \verbb\formie\elements\Submission::find()
            ->formId($entityId)
            ->isIncomplete(false)
            ->isSpam(false);

        // Apply site filter
        if (!empty($options['siteIds']) && is_array($options['siteIds'])) {
            $query->siteId($options['siteIds']);
        } else {
            // Include all sites by default
            $query->siteId('*');
        }

        // Apply date range filter against the report's chosen date field
        $this->applyDateFilter($query, $options, $this->dateColumn($this->resolveDateField($options)));

        // Apply status filter
        if (!empty($options['statusId'])) {
            $query->statusId($options['statusId']);
        }

        return $query->count();
    }

    /**
     * @inheritdoc
     */
    public function getAnalytics(int $entityId, string $dateRange = 'last30days'): array
    {
        if (!self::isAvailable()) {
            return $this->getEmptyAnalytics();
        }

        $form = \verbb\formie\elements\Form::find()->id($entityId)->one();

        if (!$form instanceof \verbb\formie\elements\Form) {
            return $this->getEmptyAnalytics();
        }

        // Current period submissions
        $currentCount = $this->getRecordCount($entityId, ['dateRange' => $dateRange]);

        // Previous period for comparison
        $previousDateRange = $this->getPreviousDateRange($dateRange);
        $previousCount = $previousDateRange
            ? $this->getRecordCount($entityId, [
                'dateStart' => $previousDateRange['start'],
                'dateEnd' => $previousDateRange['end'],
            ])
            : 0;

        // All time total
        $totalCount = $this->getRecordCount($entityId);

        // Spam count
        $spamCount = \verbb\formie\elements\Submission::find()
            ->formId($entityId)
            ->isSpam(true)
            ->count();

        // Incomplete count
        $incompleteCount = \verbb\formie\elements\Submission::find()
            ->formId($entityId)
            ->isIncomplete(true)
            ->count();

        return [
            'formId' => $entityId,
            'formName' => $form->title,
            'dateRange' => $dateRange,
            'currentPeriod' => [
                'submissions' => $currentCount,
                'change' => $this->calculatePercentageChange($currentCount, $previousCount),
            ],
            'totals' => [
                'submissions' => $totalCount,
                'spam' => $spamCount,
                'incomplete' => $incompleteCount,
            ],
            'averagePerDay' => $this->calculateAveragePerDay($entityId, $dateRange),
        ];
    }

    /**
     * @inheritdoc
     */
    public function getTrendData(int $entityId, string $dateRange = 'last30days'): array
    {
        if (!self::isAvailable()) {
            return ['labels' => [], 'values' => []];
        }

        $submissions = $this->getRecords($entityId, ['dateRange' => $dateRange]);
        $dateFormat = $this->getDateFormatForRange($dateRange);
        $trendData = [];

        foreach ($submissions as $submission) {
            if (!$submission instanceof \verbb\formie\elements\Submission) {
                continue;
            }

            $date = $submission->dateCreated->format($dateFormat);

            if (!isset($trendData[$date])) {
                $trendData[$date] = 0;
            }

            $trendData[$date]++;
        }

        // Sort by date
        ksort($trendData);

        return [
            'labels' => array_keys($trendData),
            'values' => array_values($trendData),
        ];
    }

    /**
     * @inheritdoc
     */
    public function exportToArray(int $entityId, array $fieldHandles = [], array $options = []): array
    {
        if (!self::isAvailable()) {
            return ['headers' => [], 'rows' => []];
        }

        $form = \verbb\formie\elements\Form::find()->id($entityId)->one();

        if (!$form instanceof \verbb\formie\elements\Form) {
            return ['headers' => [], 'rows' => []];
        }

        // Get all available fields
        $allFields = $this->getEntityFields($entityId);

        // Filter to requested fields or use all
        $fieldsToExport = empty($fieldHandles)
            ? $allFields
            : array_filter($allFields, fn($f) => in_array($f['handle'], $fieldHandles, true));

        // Build headers
        $headers = array_map(fn($f) => $f['label'], $fieldsToExport);
        $fieldHandlesToExport = array_map(fn($f) => $f['handle'], $fieldsToExport);

        // Get submissions
        $submissions = $this->getRecords($entityId, $options);

        // Build rows
        $rows = [];
        foreach ($submissions as $submission) {
            if (!$submission instanceof \verbb\formie\elements\Submission) {
                continue;
            }

            $row = [];
            foreach ($fieldHandlesToExport as $handle) {
                $row[] = $this->getSubmissionFieldValue($submission, $handle);
            }
            $rows[] = $row;
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /**
     * Get a field value from a submission
     *
     * @param \verbb\formie\elements\Submission $submission
     * @param string $handle Field handle
     * @return string
     */
    private function getSubmissionFieldValue(\verbb\formie\elements\Submission $submission, string $handle): string
    {
        // Handle system fields
        switch ($handle) {
            case 'id':
                return (string) $submission->id;

            case 'dateCreated':
                return $submission->dateCreated?->format('Y-m-d H:i:s') ?? '';

            case 'status':
                $status = $submission->getStatus();

                if (is_string($status)) {
                    return $status;
                }

                return '';

            case 'ipAddress':
                return $submission->ipAddress ?? '';
        }

        $field = $submission->getFieldByHandle($handle);
        if ($field instanceof Password) {
            return '';
        }

        if (method_exists($submission, 'getFieldValueForReport') && $field !== null) {
            if ($field instanceof \verbb\formie\base\Field && isset($submission->getContentState()->lockedValuesByUid[$field->uid])) {
                return (string)$submission->getFieldValueForReport($handle);
            }

            // Keep suite ratings numeric and bookings tied to the saved schedule.
            if ($field::class === 'lindemannrock\formieratingfield\fields\Rating') {
                return (string)$submission->getFieldValue($handle);
            }
            if ($field::class === 'lindemannrock\formiebookingslotfield\fields\BookingSlot') {
                $booking = $submission->getFieldValue($handle);
                return implode(', ', array_filter([
                    $booking['service'] ?? $booking['bookableKey'] ?? null,
                    $booking['date'] ?? null,
                    $booking['slot'] ?? null,
                ], static fn($part) => $part !== null && $part !== ''));
            }

            if ($field instanceof Table || $field instanceof Repeater) {
                $rows = [];
                foreach ($submission->getFieldValue($handle) ?? [] as $key => $row) {
                    $rows[] = (string)$field->getValueForReport([$key => $row], $submission);
                }

                return implode("\n", $rows);
            }

            $value = $submission->getFieldValueForReport($handle);
            return is_array($value) ? \craft\helpers\Json::encode($value) : (string)$value;
        }

        return $this->legacyValue($field, $submission, $submission->getFieldValue($handle));
    }

    private function legacyValue(?FieldInterface $field, Submission $submission, mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if ($field instanceof Agree) {
            $label = $value ? $field->checkedValue : $field->uncheckedValue;
            return $label !== null && $label !== '' ? $label : ($value ? '1' : '0');
        }

        if ($field instanceof ElementField) {
            return $value instanceof ElementQueryInterface ? $this->legacyRelationValue($field, $value) : '';
        }

        if ($field instanceof Table) {
            return is_array($value) ? $this->legacyTableValue($field, $value) : '';
        }

        if ($field instanceof Group || $field instanceof Repeater) {
            if (!is_array($value)) {
                return '';
            }

            // Only read declared enabled answers. Password values can contain stored hashes.
            $children = array_filter($field->getEnabledFields($submission), static fn($child) =>
                !$child instanceof Password && !$child instanceof MissingField);
            $lines = [];
            foreach ($field instanceof Group ? [$value] : $value as $row) {
                $parts = [];
                foreach ($children as $child) {
                    $answer = $row[$child->handle] ?? null;
                    $parts[] = $this->legacyValue($child, $submission, $answer);
                }
                $lines[] = implode(', ', $parts);
            }
            return implode("\n", $lines);
        }

        // Handle different value types
        if (is_array($value)) {
            return implode(', ', array_map('strval', $value));
        }

        if (is_object($value)) {
            // Handle element fields (entries, categories, etc.)
            if (property_exists($value, 'title')) {
                return (string) $value->title;
            }

            // Handle name fields, address fields, etc.
            if (method_exists($value, '__toString')) {
                return (string) $value;
            }

            return json_encode($value) ?: '';
        }

        return (string) $value;
    }

    private function legacyRelationValue(ElementField $field, ElementQueryInterface $query): string
    {
        // Keep Formie's site, order and restrictions. Never look up missing IDs separately.
        $labels = [];
        foreach ($query->all() as $target) {
            if ($field instanceof FileUpload) {
                if ($target instanceof \craft\elements\Asset) {
                    $labels[] = $target->filename;
                }
            } elseif ($target instanceof \craft\elements\User) {
                $labels[] = match ($field->labelSource) {
                    'email', 'username', 'firstName', 'lastName', 'fullName' => $target->{$field->labelSource},
                    default => $target->getName(),
                };
            } else {
                $labels[] = $target->title;
            }
        }
        return implode(', ', $labels);
    }

    private function legacyTableValue(Table $field, array $value): string
    {
        $lines = [];
        foreach ($value as $row) {
            $parts = [];
            // Normalized rows also contain aliases for the same cells.
            foreach ($field->columns as $id => $column) {
                $cell = $row[$id] ?? null;
                $parts[] = match (true) {
                    $cell instanceof \DateTimeInterface => $cell->format($column['type'] === 'time' ? 'H:i:s' : 'Y-m-d'),
                    is_bool($cell) => (string)(int)$cell,
                    default => (string)$cell,
                };
            }
            $lines[] = implode(', ', $parts);
        }
        return implode("\n", $lines);
    }

    /**
     * Get empty analytics structure
     *
     * @return array
     */
    private function getEmptyAnalytics(): array
    {
        return [
            'formId' => 0,
            'formName' => '',
            'dateRange' => '',
            'currentPeriod' => [
                'submissions' => 0,
                'change' => 0,
            ],
            'totals' => [
                'submissions' => 0,
                'spam' => 0,
                'incomplete' => 0,
            ],
            'averagePerDay' => 0,
        ];
    }

    /**
     * Calculate average submissions per day
     *
     * @param int $entityId Form ID
     * @param string $dateRange Date range
     * @return float
     */
    private function calculateAveragePerDay(int $entityId, string $dateRange): float
    {
        $count = $this->getRecordCount($entityId, ['dateRange' => $dateRange]);
        $days = $this->getDateRangeDays($dateRange);

        if ($days === 0) {
            return 0;
        }

        return round($count / $days, 1);
    }

    /**
     * Get number of days in a date range
     *
     * @param string $dateRange Date range identifier
     * @return int
     */
    private function getDateRangeDays(string $dateRange): int
    {
        return DateRangeHelper::getDaysCount($dateRange);
    }

    /**
     * Get previous date range for comparison
     *
     * @param string $dateRange Current date range
     * @return array{start: DateTime, end: DateTime}|null
     */
    private function getPreviousDateRange(string $dateRange): ?array
    {
        $days = $this->getDateRangeDays($dateRange);
        $now = new DateTime();

        if ($dateRange === 'all') {
            return null;
        }

        $end = $this->getDateRangeStart($dateRange);
        if ($end === null) {
            return null;
        }

        $start = (clone $end)->modify("-{$days} days");

        return [
            'start' => $start,
            'end' => (clone $end)->modify('-1 second'),
        ];
    }
}
