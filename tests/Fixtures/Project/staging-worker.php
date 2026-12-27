<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

// Process-local fault boundaries inside actual writers. Never installed in the PHPUnit process.
namespace lindemannrock\base\export {
    function fwrite($stream, string $bytes): int|false
    {
        $event = $_SERVER['argv'][3];
        if ($event === 'init') {
            throw new \RuntimeException('Interrupted XLSX initialization');
        }
        if ($event === 'quota') {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            if (!posix_setrlimit(POSIX_RLIMIT_FSIZE, 0, POSIX_RLIMIT_INFINITY)) {
                throw new \RuntimeException('Cannot install process file limit.');
            }
            try {
                return @\fwrite($stream, $bytes);
            } finally {
                posix_setrlimit(POSIX_RLIMIT_FSIZE, POSIX_RLIMIT_INFINITY, POSIX_RLIMIT_INFINITY);
            }
        }
        if ($event === 'short' && str_ends_with($bytes, '</worksheet>')) {
            return \fwrite($stream, $bytes, strlen($bytes) - 1);
        }
        $result = \fwrite($stream, $bytes);
        if ($event === 'close' && str_ends_with($bytes, '</worksheet>')) {
            posix_kill(posix_getpid(), SIGKILL);
        }
        return $result;
    }
}

namespace ZipStream {
    function fwrite($stream, string $bytes, ?int $length = null): int|false
    {
        $result = \fwrite($stream, $bytes, $length);
        if ($_SERVER['argv'][3] === 'provider') {
            posix_kill(posix_getpid(), SIGKILL);
        }
        return $result;
    }
}

namespace {
    use craft\helpers\App;
    use lindemannrock\reportmanager\events\RegisterDataSourcesEvent;
    use lindemannrock\reportmanager\export\QueuedExportResult;
    use lindemannrock\reportmanager\jobs\GenerateExportJob;
    use lindemannrock\reportmanager\records\ExportRecord;
    use lindemannrock\reportmanager\ReportManager;
    use lindemannrock\reportmanager\services\DataSourcesService;
    use lindemannrock\reportmanager\services\QueuedExportProvidersService;
    use lindemannrock\reportmanager\tests\Stubs\ResumableExportSource;
    use lindemannrock\reportmanager\tests\Stubs\StubLargeExportDataSource;
    use lindemannrock\reportmanager\tests\Stubs\StubQueuedExportProvider;
    use lindemannrock\reportmanager\tests\Support\ExportStepQueue;
    use lindemannrock\reportmanager\tests\Support\TestProjectBoundary;
    use yii\base\Event;

    [, $id, $runtime, $event] = $argv;
    require $_SERVER['REPORT_MANAGER_FIXTURE_SOURCE_VENDOR_ROOT'] . '/autoload.php';
    $boundary = TestProjectBoundary::resolve();
    if ($event === 'ephemeral') {
        $_SERVER['CRAFT_EPHEMERAL'] = 'true';
        $_ENV['CRAFT_EPHEMERAL'] = 'true';
    }
    if (in_array($event, ['web', 'download', 'delete'], true)) {
        $_SERVER['HTTP_HOST'] = 'report-primary.example.test';
        $_SERVER['SCRIPT_FILENAME'] = $boundary->projectRoot . '/web/index.php';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['REQUEST_URI'] = '/admin/actions/report-manager/exports/quick-export';
        $_SERVER['REQUEST_METHOD'] = $event === 'download' ? 'GET' : 'POST';
        $_SERVER['HTTP_ACCEPT'] = $event === 'delete' ? 'application/json' : 'text/html';
        require $boundary->projectRoot . '/bootstrap.php';
        require $boundary->vendorRoot . '/craftcms/cms/bootstrap/web.php';
    } else {
        require dirname(__DIR__, 2) . '/bootstrap.php';
    }

    if ($event === 'ephemeral' && !App::isEphemeral()) {
        throw new RuntimeException('Ephemeral test configuration unavailable.');
    }
    Craft::$app->setRuntimePath($runtime);
    Craft::$app->set('mutex', App::dbMutexConfig());
    $plugin = ReportManager::getInstance();
    $plugin->getSettings()->csvIncludeBom = false;
    $sources = new DataSourcesService();
    $sources->on(DataSourcesService::EVENT_REGISTER_DATA_SOURCES, static function(RegisterDataSourcesEvent $event): void {
        foreach ([StubLargeExportDataSource::class, ResumableExportSource::class] as $class) {
            $event->register($class::handle(), $class::displayName(), $class);
        }
    });
    $plugin->set('dataSources', $sources);
    $providers = new QueuedExportProvidersService();
    $providers->on(QueuedExportProvidersService::EVENT_REGISTER_QUEUED_EXPORT_PROVIDERS, static function($event): void {
        $event->providers[StubQueuedExportProvider::handle()] = ['handle' => StubQueuedExportProvider::handle(), 'name' => 'Fixture', 'class' => StubQueuedExportProvider::class];
    });
    $plugin->set('queuedExportProviders', $providers);
    StubQueuedExportProvider::$resultFactory = static function() use ($runtime): QueuedExportResult {
        file_put_contents(dirname($runtime) . '/calls', '1', FILE_APPEND);
        return QueuedExportResult::workbook([['name' => 'Report', 'headers' => ['Value'], 'rows' => [['Private']]]]);
    };
    $queue = new ExportStepQueue();
    Craft::$app->set('queue', $queue);
    if (in_array($event, ['web', 'download', 'delete'], true)) {
        $plugin->getSettings()->exportPath = dirname($runtime);
        $plugin->getSettings()->exportVolumeUid = '';
        Craft::$app->getUser()->setIdentity(\craft\elements\User::find()->admin()->one());
        $controller = new \lindemannrock\reportmanager\controllers\ExportsController('exports', $plugin);
        if ($event === 'download') {
            $controller->actionDownload((int)$id)->send();
            return;
        }
        if ($event === 'delete') {
            Craft::$app->getRequest()->setBodyParams(['id' => (int)$id]);
            if (!$controller->actionDelete()->data['success']) {
                throw new RuntimeException('Web deletion failed.');
            }
            return;
        }
        Craft::$app->getRequest()->setBodyParams([
            'dataSource' => StubLargeExportDataSource::handle(), 'entityIds' => [2],
            'format' => 'csv', 'dateRange' => 'all', 'exportMode' => 'separate',
        ]);
        $controller->actionQuickExport();
        $job = $queue->serializer->unserialize($queue->messages[0]);
        if (!$job instanceof GenerateExportJob) {
            throw new RuntimeException('Web request failed to queue generation.');
        }
        file_put_contents(dirname($runtime) . '/created', (string)$job->exportId);
        return;
    }
    $export = ExportRecord::findOne((int)$id);
    if ($event === 'publication') {
        \lindemannrock\reportmanager\storage\PublicationFault::$mode = 'interrupt';
    }
    if ($event === 'immediate' || $event === 'rows') {
        Event::on(ExportRecord::class, ExportRecord::EVENT_AFTER_UPDATE, static function($event): void {
            if ($event->sender->progress > 1 && $event->sender->isProcessing()) {
                posix_kill(posix_getpid(), SIGKILL);
            }
        });
    }
    if ($event === 'immediate') {
        $plugin->exports->generateImmediateExport($export->id, $export->uid);
    } elseif ($event === 'assembly') {
        $plugin->exports->continueQueuedExport($export->id, (int)$argv[4], $queue, static function(int $progress): void {
            if ($progress >= 96) {
                posix_kill(posix_getpid(), SIGKILL);
            }
        });
    } else {
        $job = new GenerateExportJob(['exportId' => $export->id, 'sequence' => (int)$argv[4]]);
        $queue->runReserved($queue->serializer->serialize($job), $event === 'exhausted' ? 4 : 1);
    }
}
