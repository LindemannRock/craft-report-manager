<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

use craft\helpers\DateTimeHelper;
use craft\queue\Queue;
use lindemannrock\reportmanager\events\RegisterDataSourcesEvent;
use lindemannrock\reportmanager\export\QueuedExportResult;
use lindemannrock\reportmanager\jobs\GenerateExportJob;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\records\ReportRecord;
use lindemannrock\reportmanager\ReportManager;
use lindemannrock\reportmanager\services\DataSourcesService;
use lindemannrock\reportmanager\services\QueuedExportProvidersService;
use lindemannrock\reportmanager\tests\Stubs\LegacyEntryExportSource;
use lindemannrock\reportmanager\tests\Stubs\ResumableExportSource;
use lindemannrock\reportmanager\tests\Stubs\StubQueuedExportProvider;
use lindemannrock\reportmanager\tests\Support\ControlledExportContinuation;
use lindemannrock\reportmanager\tests\Support\ControlledExportService;
use lindemannrock\reportmanager\tests\Support\TestProjectBoundary;
use yii\base\Event;
use yii\db\Connection;

[, $table, $id, $clock, $mode, $dir] = $argv;
require $_SERVER['REPORT_MANAGER_FIXTURE_SOURCE_VENDOR_ROOT'] . '/autoload.php';
TestProjectBoundary::resolve();
require dirname(__DIR__, 2) . '/bootstrap.php';

$plugin = ReportManager::getInstance();
$plugin->getSettings()->exportPath = $dir;
$plugin->getSettings()->exportVolumeUid = '';
$plugin->getSettings()->enableScheduledReports = true;
$sources = new DataSourcesService();
$sources->on(DataSourcesService::EVENT_REGISTER_DATA_SOURCES, static function(RegisterDataSourcesEvent $event): void {
    foreach ([ResumableExportSource::class, LegacyEntryExportSource::class] as $source) {
        $event->register($source::handle(), $source::displayName(), $source);
    }
});
$plugin->set('dataSources', $sources);
$plugin->set('exports', new ControlledExportService());
$providers = new QueuedExportProvidersService();
$providers->on(QueuedExportProvidersService::EVENT_REGISTER_QUEUED_EXPORT_PROVIDERS, static function($event): void {
    $event->providers[StubQueuedExportProvider::handle()] = ['handle' => StubQueuedExportProvider::handle(), 'name' => 'Fixture', 'class' => StubQueuedExportProvider::class];
});
$plugin->set('queuedExportProviders', $providers);
$queue = new Queue(['tableName' => $table, 'channel' => 'owned']);
if ($mode === 'proxy-loss' || $mode === 'proxy') {
    $proxy = new \lindemannrock\reportmanager\tests\Support\ExportStepQueue();
    $proxy->on(Queue::EVENT_AFTER_PUSH, static function($event) use ($dir, $mode): void {
        file_put_contents($dir . '/notification', $event->job->jobId);
        if ($mode === 'proxy-loss') {
            exit(75);
        }
    });
    $queue->proxyQueue = $proxy;
}
Craft::$app->set('queue', $queue);
DateTimeHelper::pause(new DateTime('@' . $clock));

$hold = static function() use ($dir): void {
    echo "holding\n";
    flush();
    $timeout = microtime(true) + 30;
    while (!is_file($dir . '/resume')) {
        if (microtime(true) > $timeout) {
            throw new RuntimeException('Timed out waiting for reservation test.');
        }
        usleep(10000);
    }
};
StubQueuedExportProvider::$resultFactory = static function() use ($dir, $mode, $hold): QueuedExportResult {
    file_put_contents($dir . '/calls', "provider\n", FILE_APPEND);
    if ($mode === 'provider-loss') {
        exit(75);
    }
    if ($mode === 'live-provider') {
        $hold();
    }
    return QueuedExportResult::table(['value'], [['retained']]);
};
Event::on(ExportRecord::class, ExportRecord::EVENT_AFTER_UPDATE, static function($event) use ($mode, $dir, $hold): void {
    if (array_key_exists('status', $event->changedAttributes)) {
        file_put_contents($dir . '/states', $event->sender->status . "\n", FILE_APPEND);
        if ($mode === 'hold-processing' && $event->sender->isProcessing()) {
            $hold();
        }
        if ($mode === 'processing-loss' && $event->sender->isProcessing()) {
            exit(75);
        }
    }
});
if ($mode === 'selection-loss') {
    ControlledExportContinuation::$interruptAt = 'selection';
    ControlledExportContinuation::$terminateProcess = true;
}
if ($mode === 'observe') {
    $queue->on(Queue::EVENT_BEFORE_EXEC, static function(): void {
        echo "reserved\n";
        flush();
    });
}
$queue->on(Queue::EVENT_AFTER_EXEC, static function() use ($mode): void {
    if ($mode === 'before-release') {
        exit(75);
    }
});
$queue->on(Queue::EVENT_AFTER_PUSH, static function($event) use ($mode, $hold): void {
    if ($event->job instanceof GenerateExportJob) {
        if ($mode === 'uncommitted-child') {
            exit(75);
        }
        if ($mode === 'live-schedule') {
            $hold();
        }
    }
});
Craft::$app->getDb()->on(Connection::EVENT_COMMIT_TRANSACTION, static function() use ($mode): void {
    if ($mode === 'committed-child' && ReportRecord::find()->where(['like', 'occurrenceCheckpoint', '"queued":1'])->exists()) {
        exit(75);
    }
});
exit($queue->executeJob($id) ? 0 : 2);
