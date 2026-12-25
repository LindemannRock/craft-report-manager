<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\records;

use Craft;
use craft\db\ActiveRecord;
use craft\helpers\Json;
use lindemannrock\reportmanager\storage\ExportJson;

/**
 * Export Record
 *
 * Represents a generated export file in the database.
 *
 * @property int $id
 * @property int|null $reportId
 * @property string $dataSource
 * @property int $entityId
 * @property string|null $entityName
 * @property string|null $combinedEntityIds JSON array of entity IDs for combined exports
 * @property string|null $providerHandle
 * @property string|null $payload JSON provider payload
 * @property string|null $metadata JSON provider metadata
 * @property string|null $warnings JSON provider warnings
 * @property string|null $dateRangeUsed
 * @property \DateTime|null $dateStartUsed
 * @property \DateTime|null $dateEndUsed
 * @property string|null $dateFieldUsed Which date column the export's date range filtered on
 * @property string|null $fieldHandlesUsed JSON array
 * @property string|null $siteIdsUsed JSON array of site IDs
 * @property string $format
 * @property string $filename
 * @property string $filePath
 * @property string|null $storageType
 * @property string|null $storageVolumeUid
 * @property int $fileSize
 * @property int $recordCount
 * @property string $status
 * @property int $progress
 * @property string|null $errorMessage
 * @property string $triggeredBy
 * @property int|null $triggeredByUserId
 * @property \DateTime|null $startedAt
 * @property \DateTime|null $completedAt
 * @property \DateTime $dateCreated
 * @property \DateTime $dateUpdated
 * @property string $uid
 *
 * @author    LindemannRock
 * @package   ReportManager
 * @since     5.0.0
 */
class ExportRecord extends ActiveRecord
{
    // Status constants
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    // Trigger constants
    public const TRIGGER_MANUAL = 'manual';
    public const TRIGGER_SCHEDULED = 'scheduled';
    public const TRIGGER_API = 'api';

    /**
     * @inheritdoc
     */
    public static function tableName(): string
    {
        return '{{%reportmanager_exports}}';
    }

    /**
     * Get report relation
     *
     * @return \yii\db\ActiveQuery
     */
    public function getReport(): \yii\db\ActiveQuery
    {
        return $this->hasOne(ReportRecord::class, ['id' => 'reportId']);
    }

    /**
     * @var array|null Cached entity IDs for combined exports
     */
    private ?array $entityIdsArray = null;

    /**
     * Get provider payload as an array.
     *
     * @return array
     */
    public function getPayloadArray(): array
    {
        return $this->decodeJsonArray($this->payload);
    }

    /**
     * Set provider payload from an array.
     *
     * @param array $payload
     */
    public function setPayloadArray(array $payload): void
    {
        $this->payload = $payload === [] ? null : ExportJson::encode($payload, provider: true);
    }

    /**
     * Get provider metadata as an array.
     *
     * @return array
     */
    public function getMetadataArray(): array
    {
        return $this->decodeJsonArray($this->metadata);
    }

    /**
     * Set provider metadata from an array.
     *
     * @param array $metadata
     */
    public function setMetadataArray(array $metadata): void
    {
        $this->metadata = $this->encodeJsonArray($metadata);
    }

    /**
     * Get provider warnings as an array.
     *
     * @return string[]
     */
    public function getWarningsArray(): array
    {
        $warnings = $this->decodeJsonArray($this->warnings);

        return array_values(array_filter($warnings, static fn($warning) => is_string($warning) && $warning !== ''));
    }

    /**
     * Set provider warnings from an array.
     *
     * @param string[] $warnings
     */
    public function setWarningsArray(array $warnings): void
    {
        $this->warnings = $this->encodeJsonArray(array_values($warnings));
    }

    /**
     * Check if this export was created by a queued export provider.
     *
     * @return bool
     */
    public function isProviderExport(): bool
    {
        return !empty($this->providerHandle);
    }

    /**
     * Get a provider-specific permission by operation.
     *
     * @param string $operation Permission operation, e.g. `status` or `download`
     * @return string|null
     */
    public function getProviderPermission(string $operation): ?string
    {
        $metadata = $this->getMetadataArray();
        $permissions = $metadata['permissions'] ?? null;

        if (!is_array($permissions)) {
            return null;
        }

        $permission = $permissions[$operation] ?? null;

        return is_string($permission) && $permission !== '' ? $permission : null;
    }

    /**
     * Get field handles used as array
     *
     * @return array
     */
    public function getFieldHandlesUsedArray(): array
    {
        if (empty($this->fieldHandlesUsed)) {
            return [];
        }

        $decoded = json_decode($this->fieldHandlesUsed, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Set field handles used from array
     *
     * @param array $handles
     */
    public function setFieldHandlesUsedArray(array $handles): void
    {
        $this->fieldHandlesUsed = json_encode($handles);
    }

    /**
     * Get site IDs used as array
     *
     * @return int[]
     */
    public function getSiteIdsUsedArray(): array
    {
        if (empty($this->siteIdsUsed)) {
            return [];
        }

        $decoded = json_decode($this->siteIdsUsed, true);

        return is_array($decoded) ? array_map('intval', $decoded) : [];
    }

    /**
     * Set site IDs used from array
     *
     * @param int[] $siteIds
     */
    public function setSiteIdsUsedArray(array $siteIds): void
    {
        $this->siteIdsUsed = !empty($siteIds) ? json_encode(array_map('intval', $siteIds)) : null;
    }

    /**
     * Check if this is a combined export (multiple entities)
     *
     * @return bool
     */
    public function isCombinedExport(): bool
    {
        return !$this->isProviderExport() && !empty($this->combinedEntityIds);
    }

    /**
     * Get entity IDs for combined exports
     *
     * @return int[]
     */
    public function getEntityIdsArray(): array
    {
        if ($this->entityIdsArray !== null) {
            return $this->entityIdsArray;
        }

        if (!$this->isCombinedExport()) {
            return $this->entityId > 0 ? [$this->entityId] : [];
        }

        $decoded = json_decode($this->combinedEntityIds, true);

        $this->entityIdsArray = is_array($decoded) ? array_map('intval', $decoded) : [];

        return $this->entityIdsArray;
    }

    /**
     * Set entity IDs for combined exports
     *
     * @param int[] $entityIds
     */
    public function setEntityIdsArray(array $entityIds): void
    {
        $this->entityId = 0;
        $this->combinedEntityIds = json_encode(array_map('intval', $entityIds));
        $this->entityIdsArray = array_map('intval', $entityIds);
    }

    /**
     * Check if export is pending
     *
     * @return bool
     */
    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Check if export is processing
     *
     * @return bool
     */
    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    /**
     * Check if export is completed
     *
     * @return bool
     */
    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * Check if export failed
     *
     * @return bool
     */
    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    /**
     * Get formatted file size
     *
     * @return string
     */
    public function getFormattedFileSize(): string
    {
        $bytes = $this->fileSize;

        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2) . ' GB';
        }

        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        }

        return $bytes . ' bytes';
    }

    /**
     * Get status label
     *
     * @return string
     */
    public function getStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => Craft::t('report-manager', 'Pending'),
            self::STATUS_PROCESSING => Craft::t('report-manager', 'Processing'),
            self::STATUS_COMPLETED => Craft::t('report-manager', 'Completed'),
            self::STATUS_FAILED => Craft::t('report-manager', 'Failed'),
            default => ucfirst($this->status),
        };
    }

    /**
     * Get status color for UI
     *
     * @return string
     */
    public function getStatusColor(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'grey',
            self::STATUS_PROCESSING => 'blue',
            self::STATUS_COMPLETED => 'green',
            self::STATUS_FAILED => 'red',
            default => 'grey',
        };
    }

    /**
     * Get trigger label
     *
     * @return string
     */
    public function getTriggerLabel(): string
    {
        return match ($this->triggeredBy) {
            self::TRIGGER_MANUAL => Craft::t('report-manager', 'Manual'),
            self::TRIGGER_SCHEDULED => Craft::t('report-manager', 'Scheduled'),
            self::TRIGGER_API => Craft::t('report-manager', 'API'),
            default => ucfirst($this->triggeredBy),
        };
    }

    /**
     * Decode a JSON array field.
     *
     * @param string|null $value JSON value
     * @return array
     */
    private function decodeJsonArray(?string $value): array
    {
        if (empty($value)) {
            return [];
        }

        try {
            $decoded = Json::decode($value);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Encode an array for a nullable JSON field.
     *
     * @param array $value Array value
     * @return string|null
     */
    private function encodeJsonArray(array $value): ?string
    {
        return !empty($value) ? Json::encode($value) : null;
    }
}
