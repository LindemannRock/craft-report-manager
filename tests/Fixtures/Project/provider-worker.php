<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

use lindemannrock\reportmanager\export\QueuedExportContext;
use lindemannrock\reportmanager\export\QueuedExportResult;
use lindemannrock\reportmanager\ReportManager;
use lindemannrock\reportmanager\services\QueuedExportProvidersService;
use lindemannrock\reportmanager\tests\Stubs\StubQueuedExportProvider as Provider;
use lindemannrock\reportmanager\tests\Support\ExportStepQueue;

require $_SERVER['REPORT_MANAGER_FIXTURE_SOURCE_VENDOR_ROOT'] . '/autoload.php';
require dirname(__DIR__, 2) . '/bootstrap.php';

$providers = new QueuedExportProvidersService();
$providers->on(QueuedExportProvidersService::EVENT_REGISTER_QUEUED_EXPORT_PROVIDERS, static function($event): void {
    $event->register(Provider::handle(), Provider::displayName(), Provider::class);
});
ReportManager::getInstance()->set('queuedExportProviders', $providers);
Provider::$resultFactory = static function(array $payload, QueuedExportContext $context): QueuedExportResult {
    $amount = $payload['values'][0];
    return match ($context->getFormat()) {
        'zip' => QueuedExportResult::files([['filename' => 'amount.txt', 'contents' => json_encode($amount, JSON_THROW_ON_ERROR)]]),
        'xlsx' => QueuedExportResult::workbook([['name' => 'Amounts', 'headers' => ['Amount'], 'rows' => [[$amount]]]]),
        default => QueuedExportResult::table(['Amount'], [[$amount]], warnings: ['Check amount']),
    };
};
$queue = new ExportStepQueue();
Craft::$app->set('queue', $queue);
$queue->runReserved(stream_get_contents(STDIN), 1);
echo json_encode(Provider::$generateCalls, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
