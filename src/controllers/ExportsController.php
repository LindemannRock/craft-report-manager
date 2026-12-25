<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use craft\web\ServiceUnavailableHttpException;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\reportmanager\exceptions\ExportStorageUnavailableException;
use lindemannrock\reportmanager\export\ExportContinuation;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\records\ReportRecord;
use lindemannrock\reportmanager\ReportManager;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Exports Controller
 *
 * @author    LindemannRock
 * @package   ReportManager
 * @since     5.0.0
 */
class ExportsController extends Controller
{
    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        if (!in_array($action->id, ['download', 'status'], true)) {
            $this->requirePermission('reportManager:manageExports');
        }

        // Additional permissions for specific actions
        if (in_array($action->id, ['new', 'quick-export', 'create'], true)) {
            $this->requirePermission('reportManager:createExports');
        }

        if (in_array($action->id, ['delete', 'bulk-delete'], true)) {
            $this->requirePermission('reportManager:deleteExports');
        }

        return true;
    }

    /**
     * Exports index action
     *
     * @return Response
     */
    public function actionIndex(): Response
    {
        $plugin = ReportManager::getInstance();
        $settings = $plugin->getSettings();
        $request = Craft::$app->getRequest();

        // ---- Param parsing + allowlist validation -------------------------
        $statusFilter = (string) $request->getParam('status', 'all');
        $validStatuses = ['all', 'pending', 'processing', 'completed', 'failed'];
        if (!in_array($statusFilter, $validStatuses, true)) {
            $statusFilter = 'all';
        }

        $formatFilter = (string) $request->getParam('format', 'all');
        $validFormats = array_merge(
            ['all'],
            array_column(ExportHelper::getFormatOptions(), 'value')
        );
        if (!in_array($formatFilter, $validFormats, true)) {
            $formatFilter = 'all';
        }

        $search = trim((string) $request->getParam('search', ''));
        if (mb_strlen($search) > 64) {
            $search = mb_substr($search, 0, 64);
        }

        $validSortFields = [
            'entityName',
            'dataSource',
            'format',
            'status',
            'recordCount',
            'fileSize',
            'triggeredBy',
            'dateCreated',
        ];
        $sort = (string) $request->getParam('sort', 'dateCreated');
        if (!in_array($sort, $validSortFields, true)) {
            $sort = 'dateCreated';
        }
        $dir = strtolower((string) $request->getParam('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $page = max(1, (int) $request->getParam('page', 1));
        $limit = max(1, (int) $settings->itemsPerPage);

        // Get filtered and paginated exports.
        $result = $plugin->exports->getFilteredExports([
            'search' => $search,
            'status' => $statusFilter !== 'all' ? $statusFilter : null,
            'format' => $formatFilter !== 'all' ? $formatFilter : null,
            'sort' => $sort,
            'dir' => $dir,
            'page' => $page,
            'limit' => $limit,
        ]);

        $exportStats = $plugin->exports->getExportStats();
        $exportStorage = $plugin->exports->getFilePresentationMap($result['exports']);
        $storageError = null;
        foreach ($exportStorage as $storagePresentation) {
            if ($storagePresentation['state'] === 'unavailable') {
                $storageError = $storagePresentation['error'];
                break;
            }
        }

        $userComponent = Craft::$app->getUser();

        return $this->renderTemplate('report-manager/exports/index', [
            'settings' => $settings,
            'exports' => $result['exports'],
            'exportStorage' => $exportStorage,
            'hasUnresolvedStorage' => array_filter(
                $exportStorage,
                static fn(array $item): bool => $item['state'] === 'unresolved',
            ) !== [],
            'storageError' => $storageError,
            'exportStats' => $exportStats,
            'statusFilter' => $statusFilter,
            'formatFilter' => $formatFilter,
            'search' => $search,
            'sort' => $sort,
            'dir' => $dir,
            'page' => $page,
            'limit' => $limit,
            'offset' => $result['offset'],
            'totalCount' => $result['totalCount'],
            'totalPages' => $result['totalPages'],
            'canCreate' => $userComponent->checkPermission('reportManager:createExports'),
            'canDownload' => $userComponent->checkPermission('reportManager:downloadExports'),
            'canDelete' => $userComponent->checkPermission('reportManager:deleteExports'),
        ]);
    }

    /**
     * View export action
     *
     * @param int $exportId Export ID
     * @return Response
     */
    public function actionView(int $exportId): Response
    {
        $plugin = ReportManager::getInstance();
        $settings = $plugin->getSettings();

        $export = $plugin->exports->getExportById($exportId);

        if (!$export) {
            throw new NotFoundHttpException(Craft::t('report-manager', 'Export not found'));
        }

        $report = $export->reportId !== null ? ReportRecord::findOne($export->reportId) : null;
        $storagePresentation = $plugin->exports->getFilePresentation($export);
        $fileAvailable = $storagePresentation['available'];
        $storageError = $storagePresentation['error'];
        $dataSources = $plugin->dataSources->getAvailableDataSources();

        return $this->renderTemplate('report-manager/exports/view', [
            'settings' => $settings,
            'export' => $export,
            'report' => $report,
            'fileAvailable' => $fileAvailable,
            'storageError' => $storageError,
            'storagePresentation' => $storagePresentation,
            'dataSources' => $dataSources,
        ]);
    }

    /**
     * New export action (quick export form)
     *
     * @return Response
     */
    public function actionNew(array $submittedValues = [], ?string $customDateRangeError = null): Response
    {
        $plugin = ReportManager::getInstance();
        $settings = $plugin->getSettings();

        $dataSources = $plugin->dataSources->getAvailableDataSources();
        $dataSourceOptions = $plugin->dataSources->getDataSourceOptions();
        $allEntities = $plugin->dataSources->getAllEntities();

        return $this->renderTemplate('report-manager/exports/new', [
            'settings' => $settings,
            'dataSources' => $dataSources,
            'dataSourceOptions' => $dataSourceOptions,
            'allEntities' => $allEntities,
            'dateRangeOptions' => $settings->getDateRangeOptions(true),
            'exportFormatOptions' => $settings->getExportFormatOptions(),
            'submittedValues' => $submittedValues,
            'customDateRangeError' => $customDateRangeError,
        ]);
    }

    /**
     * Quick export action (create exports for multiple entities)
     *
     * @return Response|null
     */
    public function actionQuickExport(): ?Response
    {
        $this->requirePostRequest();

        $plugin = ReportManager::getInstance();
        $request = Craft::$app->getRequest();
        $settings = $plugin->getSettings();

        $dataSource = $request->getRequiredBodyParam('dataSource');
        $entityIds = $request->getBodyParam('entityIds', []);
        $format = $request->getBodyParam('format', $settings->defaultExportFormat);
        $dateRange = $request->getBodyParam('dateRange', $settings->defaultDateRange);
        $exportMode = $request->getBodyParam('exportMode', 'separate');
        $siteIds = $request->getBodyParam('siteIds', []);

        // Validate export format is enabled
        // Map xlsx to excel for config check
        $configFormat = $format === 'xlsx' ? 'excel' : $format;
        if (!ExportHelper::isFormatEnabled($configFormat)) {
            throw new BadRequestHttpException(Craft::t('report-manager', 'Export format "{format}" is not enabled.', [
                'format' => $format,
            ]));
        }

        // Empty site IDs means all sites.
        $siteIds = is_array($siteIds)
            ? array_values(array_unique(array_filter(array_map('intval', $siteIds))))
            : [];

        // Validate at least one entity selected.
        if (empty($entityIds) || !is_array($entityIds)) {
            $this->setSessionError(Craft::t('report-manager', 'Please select at least one item.'));

            return $this->redirect('report-manager/exports/new');
        }

        $customDateStart = $request->getBodyParam('customDateStart', []);
        $customDateEnd = $request->getBodyParam('customDateEnd', []);

        $dateStart = null;
        $dateEnd = null;

        if ($dateRange === 'custom') {
            // The date picker is date-only, so a custom range covers whole days:
            // start of day for the start date, end of day for the end date.
            if (!empty($customDateStart['date'])) {
                $dateStart = DateTimeHelper::toDateTime($customDateStart['date']) ?: null;
                $dateStart?->setTime(0, 0, 0);
            }

            if (!empty($customDateEnd['date'])) {
                $dateEnd = DateTimeHelper::toDateTime($customDateEnd['date']) ?: null;
                $dateEnd?->setTime(23, 59, 59);
            }
        }

        if ($dateStart !== null && $dateEnd !== null && $dateStart > $dateEnd) {
            $error = Craft::t('report-manager', 'End date must be on or after the start date.');
            $this->setSessionError($error);
            Craft::$app->getUrlManager()->setRouteParams([
                'submittedValues' => [
                    'dataSource' => $dataSource,
                    'entityIds' => array_map('intval', $entityIds),
                    'format' => $format,
                    'dateRange' => $dateRange,
                    'exportMode' => $exportMode,
                    'siteIds' => $siteIds,
                    'customDateStart' => $dateStart,
                    'customDateEnd' => $dateEnd,
                    'processImmediately' => (bool)$request->getBodyParam('processImmediately', false),
                ],
                'customDateRangeError' => $error,
            ]);

            return null;
        }

        // Check if we should process immediately or queue
        $processImmediately = (bool) $request->getBodyParam('processImmediately', false);

        // Combined mode: single export with all forms
        if ($exportMode === 'combined') {
            $export = $plugin->exports->createCombinedExport(
                $dataSource,
                array_map('intval', $entityIds),
                $format,
                [
                    'dateRange' => $dateRange,
                    'dateStart' => $dateStart,
                    'dateEnd' => $dateEnd,
                    'siteIds' => $siteIds,
                ]
            );

            if ($processImmediately) {
                $export = $plugin->exports->generateImmediateExport($export->id, $export->uid);
                if ($export === null) {
                    $this->setSessionError(ExportContinuation::failureMessage());
                    return $this->redirect('report-manager/exports');
                }

                if ($export->isCompleted()) {
                    $this->setSessionNotice(Craft::t('report-manager', 'Combined export generated successfully.'));
                } else {
                    $this->setSessionError(Craft::t('report-manager', 'Export generation failed: {error}', [
                        'error' => $export->errorMessage,
                    ]));
                }
            } else {
                $queued = $plugin->exports->queueExportGeneration($export, true);
                $message = Craft::t('report-manager', 'Queued exports: {queued}; failed exports: {failed}.', [
                    'queued' => $queued ? 1 : 0,
                    'failed' => $queued ? 0 : 1,
                ]);

                if ($queued) {
                    $this->setSessionNotice($message);
                } else {
                    $this->setSessionError($message);
                }
            }

            return $this->redirect('report-manager/exports/' . $export->id);
        }

        // Separate mode: one export per entity.
        $successCount = 0;
        $failCount = 0;

        foreach ($entityIds as $entityId) {
            $export = $plugin->exports->createExport(
                $dataSource,
                (int) $entityId,
                $format,
                [
                    'dateRange' => $dateRange,
                    'dateStart' => $dateStart,
                    'dateEnd' => $dateEnd,
                    'fieldHandles' => [],
                    'siteIds' => $siteIds,
                ]
            );

            if ($processImmediately) {
                $result = $plugin->exports->generateImmediateExport($export->id, $export->uid);

                if ($result?->isCompleted()) {
                    $successCount++;
                } else {
                    $failCount++;
                }
            } else {
                if ($plugin->exports->queueExportGeneration($export)) {
                    $successCount++;
                } else {
                    $failCount++;
                }
            }
        }

        if ($processImmediately) {
            if ($failCount === 0) {
                $this->setSessionNotice(Craft::t('report-manager', '{count} export(s) generated successfully.', [
                    'count' => $successCount,
                ]));
            } else {
                $this->setSessionError(Craft::t('report-manager', '{success} export(s) succeeded, {fail} failed.', [
                    'success' => $successCount,
                    'fail' => $failCount,
                ]));
            }
        } else {
            $message = Craft::t('report-manager', 'Queued exports: {queued}; failed exports: {failed}.', [
                'queued' => $successCount,
                'failed' => $failCount,
            ]);

            if ($failCount === 0) {
                $this->setSessionNotice($message);
            } else {
                $this->setSessionError($message);
            }
        }

        return $this->redirect('report-manager/exports');
    }

    /**
     * Set a control-panel error message.
     */
    protected function setSessionError(string $message): void
    {
        Craft::$app->getSession()->setError($message);
    }

    /**
     * Set a control-panel notice message.
     */
    protected function setSessionNotice(string $message): void
    {
        Craft::$app->getSession()->setNotice($message);
    }

    /**
     * Download export action
     *
     * @param int $id Export ID
     * @return Response
     */
    public function actionDownload(int $id): Response
    {
        $plugin = ReportManager::getInstance();

        $export = $plugin->exports->getExportById($id);

        if (!$export) {
            throw new NotFoundHttpException(Craft::t('report-manager', 'Export not found'));
        }

        $this->requireExportAccess($export, 'download', 'reportManager:downloadExports');

        if (!$export->isCompleted()) {
            throw new NotFoundHttpException(Craft::t('report-manager', 'Export is not ready for download'));
        }

        try {
            if (!$plugin->exports->fileExists($export)) {
                throw new NotFoundHttpException(Craft::t('report-manager', 'Export file not found'));
            }

            $contentType = match ($export->format) {
                'csv' => 'text/csv',
                'json' => 'application/json',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'zip' => 'application/zip',
                default => 'application/octet-stream',
            };

            if ($plugin->exports->isStoredOnVolume($export)) {
                $streamDetails = $plugin->exports->getFileStream($export);
                if ($streamDetails === null) {
                    throw new NotFoundHttpException(Craft::t('report-manager', 'Export file not found'));
                }

                try {
                    return Craft::$app->getResponse()->sendStreamAsFile(
                        $streamDetails['stream'],
                        $export->filename,
                        [
                            'mimeType' => $contentType,
                            'fileSize' => $streamDetails['size'],
                        ]
                    );
                } catch (\Throwable $exception) {
                    if (is_resource($streamDetails['stream'])) {
                        fclose($streamDetails['stream']);
                    }

                    throw $exception;
                }
            }

            return Craft::$app->getResponse()->sendFile(
                $export->filePath,
                $export->filename,
                ['mimeType' => $contentType]
            );
        } catch (ExportStorageUnavailableException $exception) {
            throw new ServiceUnavailableHttpException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Delete export action
     *
     * @return Response
     */
    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $exportId = Craft::$app->getRequest()->getRequiredBodyParam('id');

        $plugin = ReportManager::getInstance();

        if (!$plugin->exports->deleteExport($exportId)) {
            return $this->asJson([
                'success' => false,
                'error' => $plugin->exports->getLastStorageError()
                    ?? Craft::t('report-manager', 'Could not delete export.'),
            ]);
        }

        return $this->asJson(['success' => true]);
    }

    /**
     * Get export status (AJAX)
     *
     * @return Response
     */
    public function actionStatus(): Response
    {
        $this->requireAcceptsJson();

        $exportId = Craft::$app->getRequest()->getRequiredParam('id');

        $plugin = ReportManager::getInstance();
        $export = $plugin->exports->getExportById($exportId);

        if (!$export) {
            return $this->asJson([
                'success' => false,
                'error' => Craft::t('report-manager', 'Export not found'),
            ]);
        }

        $this->requireExportAccess($export, 'status', 'reportManager:manageExports');

        $storagePresentation = $plugin->exports->getFilePresentation($export);
        $storageError = $storagePresentation['error'];
        $fileAvailable = $storagePresentation['available'];

        return $this->asJson([
            'success' => true,
            'status' => $export->status,
            'progress' => $export->progress,
            'progressMessage' => $export->getMetadataArray()['progressMessage'] ?? null,
            'errorMessage' => $export->errorMessage ?? $storageError,
            'warnings' => $export->getWarningsArray(),
            'isCompleted' => $export->isCompleted(),
            'downloadUrl' => $export->isCompleted() && $fileAvailable
                ? $plugin->exports->getDownloadUrl($export)
                : null,
        ]);
    }

    /**
     * Bulk delete exports action
     *
     * @return Response
     */
    public function actionBulkDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $exportIds = Craft::$app->getRequest()->getRequiredBodyParam('exportIds');

        if (!is_array($exportIds) || empty($exportIds)) {
            return $this->asJson([
                'success' => false,
                'error' => Craft::t('report-manager', 'No exports selected.'),
            ]);
        }

        $plugin = ReportManager::getInstance();
        $deleted = 0;
        $failedIds = [];
        $errors = [];

        foreach ($exportIds as $exportId) {
            $exportId = (int) $exportId;
            if ($plugin->exports->deleteExport($exportId)) {
                $deleted++;
                continue;
            }

            $failedIds[] = $exportId;
            $errors[] = $plugin->exports->getLastStorageError()
                ?? Craft::t('report-manager', 'Could not delete export.');
        }

        return $this->asJson([
            'success' => $failedIds === [],
            'deleted' => $deleted,
            'failed' => count($failedIds),
            'failedIds' => $failedIds,
            'error' => $errors[0] ?? null,
        ]);
    }

    /**
     * Require access to a specific export operation.
     *
     * @param ExportRecord $export Export record
     * @param string $operation Provider operation, e.g. `status` or `download`
     * @param string $fallbackPermission Report Manager fallback permission
     * @throws ForbiddenHttpException
     */
    private function requireExportAccess(ExportRecord $export, string $operation, string $fallbackPermission): void
    {
        if ($this->canAccessExport($export, $operation, $fallbackPermission)) {
            return;
        }

        throw new ForbiddenHttpException(Craft::t('report-manager', 'User does not have permission to access this export.'));
    }

    /**
     * Check access to a specific export operation.
     *
     * @param ExportRecord $export Export record
     * @param string $operation Provider operation, e.g. `status` or `download`
     * @param string $fallbackPermission Report Manager fallback permission
     * @return bool
     */
    private function canAccessExport(ExportRecord $export, string $operation, string $fallbackPermission): bool
    {
        $user = Craft::$app->getUser();
        $providerPermission = $export->getProviderPermission($operation);

        if ($providerPermission !== null && $user->checkPermission($providerPermission)) {
            return true;
        }

        return $user->checkPermission($fallbackPermission);
    }
}
