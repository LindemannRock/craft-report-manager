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
use craft\db\Connection;
use craft\helpers\App;
use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\reportmanager\controllers\ExportsController;
use lindemannrock\reportmanager\events\RegisterDataSourcesEvent;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\ReportManager;
use lindemannrock\reportmanager\services\DataSourcesService;
use lindemannrock\reportmanager\storage\PublicationFault;
use lindemannrock\reportmanager\tests\Stubs\StubLargeExportDataSource as Source;
use lindemannrock\reportmanager\tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use yii\base\Event;
use yii\mutex\Mutex;

/**
 * @since 5.6.7
 */
final class ImmediateExportDeletionTest extends TestCase
{
    private Connection $peer;
    private Mutex $peerMutex;
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Source::reset();
        $sources = new DataSourcesService();
        $sources->on(DataSourcesService::EVENT_REGISTER_DATA_SOURCES, static function(RegisterDataSourcesEvent $event): void {
            $event->register(Source::handle(), Source::displayName(), Source::class);
        });
        $this->swapPluginComponent('report-manager', 'dataSources', $sources);
        $this->settings()->exportVolumeUid = '';
        $this->settings()->exportPath = $this->directory = $this->createTrackedTempDirectory('report-immediate-');
        $this->settings()->maxExportBatchSize = 1000;
        $this->peer = clone Craft::$app->getDb();
        $this->peer->open();
        self::assertNotSame(Craft::$app->getDb()->pdo, $this->peer->pdo);
        $config = App::dbMutexConfig();
        $config['autoRelease'] = false;
        Craft::$app->set('mutex', Craft::createObject(['db' => Craft::$app->getDb()] + $config));
        $this->peerMutex = Craft::createObject(['db' => $this->peer] + $config);
    }

    protected function tearDown(): void
    {
        try {
            Source::reset();
            if (isset($this->peer)) {
                $this->peer->close();
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function operations(): iterable
    {
        foreach (['separate', 'combined'] as $mode) {
            foreach (['single', 'bulk', 'retention'] as $operation) {
                yield "$mode $operation" => [$mode, $operation];
            }
        }
    }

    #[DataProvider('operations')]
    public function testDeletionWaitsForGenerationAndCanRetry(string $mode, string $operation): void
    {
        $this->settings()->autoCleanupExports = true;
        $this->settings()->exportRetention = 1;
        $attempt = null;
        $id = null;
        $heldAtCompletion = null;
        $observe = function($event) use (&$attempt, &$id, &$heldAtCompletion, $operation): void {
            $row = $event->sender;
            if ($row->isCompleted()) {
                $name = 'report-manager-export-' . $row->id;
                $heldAtCompletion = !$this->peerMutex->acquire($name);
                if (!$heldAtCompletion) {
                    $this->peerMutex->release($name);
                }
            }
            if ($id !== null || !$row->isProcessing() || $row->progress <= 1) {
                return;
            }
            $id = (int)$row->id;
            if ($operation === 'retention') {
                // Advance only this fixture past the configured retention interval.
                Db::update(ExportRecord::tableName(), ['dateCreated' => Db::prepareDateForDb(new \DateTime('-2 days'))], ['id' => $id]);
            }
            $attempt = [count(Source::$exportRequests), $this->deleteFromPeer($operation, $id)];
        };
        $heldAtPromotion = null;
        PublicationFault::$beforeRename = function(string $part, string $target) use (&$id, &$heldAtPromotion): void {
            $name = 'report-manager-export-' . $id;
            $heldAtPromotion = !$this->peerMutex->acquire($name);
            if (!$heldAtPromotion) {
                $this->peerMutex->release($name);
            }
            self::assertFileDoesNotExist($target);
            self::assertSame(dirname($part), dirname($target));
            self::assertSame(0600, fileperms($part) & 0777);
        };
        try {
            $result = $this->submit($mode, ExportRecord::EVENT_AFTER_UPDATE, $observe);
        } finally {
            PublicationFault::$beforeRename = null;
        }
        self::assertTrue($heldAtPromotion);
        self::assertSame([1, false], $attempt);
        self::assertTrue($heldAtCompletion);
        self::assertNotNull($result->notice);
        $row = ExportRecord::findOne($id);
        self::assertNotNull($row);
        self::assertTrue($row->isCompleted());
        self::assertSame($mode === 'combined' ? 1280 : 1205, (int)$row->recordCount);
        self::assertFileExists($row->filePath);
        self::assertTrue($this->deleteFromPeer($operation, $id));
        self::assertNull(ExportRecord::findOne($id));
        self::assertFileDoesNotExist($row->filePath);
    }

    private function deleteFromPeer(string $operation, int $id): bool
    {
        $db = Craft::$app->getDb();
        $mutex = Craft::$app->getMutex();
        try {
            Craft::$app->set('db', $this->peer);
            Craft::$app->set('mutex', $this->peerMutex);
            if ($operation === 'retention') {
                return $this->exports->cleanupOldExports() === 1;
            }
            return $this->post(['id' => $id, 'exportIds' => [$id]], static function() use ($operation): bool {
                $controller = new ExportsController('exports', ReportManager::$plugin);
                $data = ($operation === 'single' ? $controller->actionDelete() : $controller->actionBulkDelete())->data;
                if ($operation === 'bulk' && $data['deleted'] !== (int)$data['success']) {
                    throw new \RuntimeException('Incorrect bulk deletion count.');
                }
                return $data['success'];
            });
        } finally {
            Craft::$app->set('db', $db);
            Craft::$app->set('mutex', $mutex);
        }
    }

    public static function modes(): iterable
    {
        yield ['combined'];
        yield ['separate'];
    }

    #[DataProvider('modes')]
    public function testDeletionBeforeAcquisitionPreventsPublication(string $mode): void
    {
        $deleted = false;
        $result = $this->submit($mode, ExportRecord::EVENT_AFTER_INSERT, function($event) use (&$deleted): void {
            $deleted = $this->deleteFromPeer('single', (int)$event->sender->id);
        });
        self::assertTrue($deleted);
        self::assertSame([], glob($this->directory . '/*'));
        self::assertSame([], Source::$exportRequests);
        self::assertNull($result->notice);
        self::assertNotEmpty($result->error);
        self::assertSame('report-manager/exports', $result->target);
    }

    public function testBusyFirstExportDoesNotPreventSecondExport(): void
    {
        $first = null;
        try {
            $result = $this->submit('separate', ExportRecord::EVENT_AFTER_INSERT, function($event) use (&$first): void {
                if ($first === null) {
                    $first = $event->sender;
                    self::assertTrue($this->peerMutex->acquire('report-manager-export-' . $first->id));
                }
            }, [1, 2]);
            self::assertSame('1 export(s) succeeded, 1 failed.', $result->error);
            self::assertNull($result->notice);
            self::assertSame([2], array_column(Source::$exportRequests, 'entityId'));
            self::assertTrue(ExportRecord::findOne($first->id)->isPending());
            self::assertFileDoesNotExist($first->filePath);
        } finally {
            if ($first !== null) {
                $this->peerMutex->release('report-manager-export-' . $first->id);
            }
        }
    }

    public function testOnlyMatchingPendingIdentityCanStartAndReadsUsePrimary(): void
    {
        $first = $this->exports->createExport(Source::handle(), 1, 'csv');
        $second = $this->exports->createCombinedExport(Source::handle(), [1, 2], 'csv');
        self::assertNull($this->exports->generateImmediateExport($first->id, $second->uid));
        self::assertNull($this->exports->generateImmediateExport($second->id, $first->uid));
        self::assertSame([], Source::$exportRequests);

        $reads = [];
        $observe = static function($event) use (&$reads, $first): void {
            if ($event->sender->uid === $first->uid) {
                $reads[] = [$event->sender->status, Craft::$app->getDb()->getEnableReplicas()];
            }
        };
        Event::on(ExportRecord::class, ExportRecord::EVENT_AFTER_FIND, $observe);
        try {
            $result = $this->exports->generateImmediateExport($first->id, $first->uid);
            self::assertTrue($result?->isCompleted());
            $requests = Source::$exportRequests;
            self::assertNull($this->exports->generateImmediateExport($first->id, $first->uid));
            self::assertSame($requests, Source::$exportRequests);
            self::assertTrue($this->deleteFromPeer('single', (int)$first->id));
        } finally {
            Event::off(ExportRecord::class, ExportRecord::EVENT_AFTER_FIND, $observe);
        }
        self::assertSame([
            ['pending', false],
            ['completed', false],
            ['completed', false],
            ['completed', false],
        ], $reads);
        self::assertFileDoesNotExist($first->filePath);
        self::assertTrue($this->deleteFromPeer('single', (int)$second->id));
    }

    public function testUnconfirmedTerminalStateReturnsToListAndReleasesLock(): void
    {
        foreach ([false, true] as $throw) {
            $result = $this->submit('combined', ExportRecord::EVENT_BEFORE_UPDATE, static function($event) use ($throw): void {
                if ($event->sender->isCompleted() || $event->sender->isFailed()) {
                    if ($throw) {
                        throw new \RuntimeException('Terminal persistence interrupted');
                    }
                    $event->isValid = false;
                }
            });
            self::assertNull($result->notice);
            self::assertNotEmpty($result->error);
            self::assertSame('report-manager/exports', $result->target);
            $row = ExportRecord::findOne(['dataSource' => Source::handle()]);
            self::assertNotNull($row);
            self::assertTrue($row->isProcessing());
            self::assertFileExists($row->filePath);
            self::assertTrue($this->deleteFromPeer('single', (int)$row->id));
            self::assertFileDoesNotExist($row->filePath);
        }
    }

    public static function failures(): iterable
    {
        foreach (['combined', 'separate'] as $mode) {
            foreach (['insert', 'processing', 'path', 'progress', 'completed', 'exception'] as $stage) {
                yield "$mode $stage" => [$mode, $stage];
            }
        }
    }

    #[DataProvider('failures')]
    public function testFailedPersistenceNeverReportsSuccess(string $mode, string $stage): void
    {
        $blocked = false;
        $processing = 0;
        $eventName = $stage === 'insert' ? ExportRecord::EVENT_BEFORE_INSERT : ExportRecord::EVENT_BEFORE_UPDATE;
        $result = $this->submit($mode, $eventName, static function($event) use ($stage, &$blocked, &$processing): void {
            $row = $event->sender;
            if ($row->isProcessing()) {
                $processing++;
            }
            if ($blocked || !match ($stage) {
                'insert' => true,
                'processing' => $processing === 1,
                'path' => $processing === 2,
                'progress' => $row->progress > 1,
                default => $row->isCompleted(),
            }) {
                return;
            }
            $blocked = true;
            if ($stage === 'exception') {
                throw new \RuntimeException('Completion interrupted');
            }
            $event->isValid = false;
        });
        self::assertTrue($blocked);
        self::assertNull($result->notice);
        self::assertNotEmpty($result->error);
        $row = ExportRecord::findOne(['dataSource' => Source::handle()]);
        if ($stage === 'insert') {
            self::assertNull($row);
            self::assertSame('report-manager/exports', $result->target);
        } else {
            self::assertNotNull($row);
            self::assertFalse($row->isCompleted());
            self::assertTrue($this->deleteFromPeer('single', (int)$row->id));
        }
        self::assertSame([], glob($this->directory . '/*'));
        if (in_array($stage, ['insert', 'processing', 'path'], true)) {
            self::assertSame([], Source::$exportRequests);
        }
    }

    private function submit(string $mode, string $event, callable $handler, ?array $ids = null): ImmediateExportsController
    {
        Event::on(ExportRecord::class, $event, $handler);
        try {
            return $this->post([
                'dataSource' => Source::handle(),
                'entityIds' => $ids ?? ($mode === 'combined' ? [1, 2] : [1]),
                'format' => 'csv',
                'dateRange' => 'all',
                'exportMode' => $mode,
                'processImmediately' => true,
            ], static function(): ImmediateExportsController {
                $controller = new ImmediateExportsController('exports', ReportManager::$plugin);
                $controller->actionQuickExport();
                return $controller;
            });
        } finally {
            Event::off(ExportRecord::class, $event, $handler);
        }
    }

    private function post(array $params, callable $action): mixed
    {
        $request = Craft::$app->getRequest();
        $response = Craft::$app->getResponse();
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        try {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $post = new Request();
            $post->setBodyParams($params);
            $post->getHeaders()->set('Accept', 'application/json');
            Craft::$app->set('request', $post);
            Craft::$app->set('response', new Response());
            return $action();
        } finally {
            Craft::$app->set('request', $request);
            Craft::$app->set('response', $response);
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
    }
}

/**
 * @since 5.6.7
 */
final class ImmediateExportsController extends ExportsController
{
    public ?string $notice = null;
    public ?string $error = null;
    public ?string $target = null;

    protected function setSessionNotice(string $message): void
    {
        $this->notice = $message;
    }

    protected function setSessionError(string $message): void
    {
        $this->error = $message;
    }

    public function redirect($url, $statusCode = 302): Response
    {
        $this->target = $url;
        return new Response();
    }
}
