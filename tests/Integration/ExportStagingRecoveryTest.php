<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\tests\Integration;

use Craft;
use craft\helpers\App;
use craft\helpers\FileHelper;
use lindemannrock\reportmanager\events\RegisterDataSourcesEvent;
use lindemannrock\reportmanager\export\ExportContinuation;
use lindemannrock\reportmanager\export\StreamedExportWriter;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\services\DataSourcesService;
use lindemannrock\reportmanager\storage\ExportStaging;
use lindemannrock\reportmanager\tests\Stubs\ResumableExportSource;
use lindemannrock\reportmanager\tests\Stubs\StubLargeExportDataSource as Source;
use lindemannrock\reportmanager\tests\Stubs\StubQueuedExportProvider;
use lindemannrock\reportmanager\tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Real process death with common database, mutex and durable export storage.
 *
 * @since 5.7.0
 */
final class ExportStagingRecoveryTest extends TestCase
{
    private string $directory;
    private string $runtime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runtime = Craft::$app->getRuntimePath();
        $this->directory = $this->createTrackedTempDirectory('report-staging-');
        foreach (['a', 'b', 'c'] as $node) {
            FileHelper::createDirectory("$this->directory/$node/temp", 0700);
        }
        Craft::$app->setRuntimePath("$this->directory/a");
        Craft::$app->set('mutex', App::dbMutexConfig());
        $this->settings()->exportVolumeUid = '';
        $this->settings()->exportPath = $this->directory;
        $this->settings()->csvIncludeBom = false;
        $this->settings()->csvDelimiter = ',';
        $this->settings()->csvEnclosure = '"';
        $sources = new DataSourcesService();
        $sources->on(DataSourcesService::EVENT_REGISTER_DATA_SOURCES, static function(RegisterDataSourcesEvent $event): void {
            foreach ([Source::class, ResumableExportSource::class] as $class) {
                $event->register($class::handle(), $class::displayName(), $class);
            }
        });
        $this->swapPluginComponent('report-manager', 'dataSources', $sources);
    }

    protected function tearDown(): void
    {
        if (isset($this->runtime)) {
            Craft::$app->setRuntimePath($this->runtime);
        }
        Source::reset();
        parent::tearDown();
    }

    public static function interruptions(): iterable
    {
        yield ['immediate', 'json'];
        yield ['rows', 'csv'];
        yield ['rows', 'xlsx'];
        yield ['close', 'xlsx'];
        yield ['provider', 'xlsx'];
    }

    #[DataProvider('interruptions')]
    public function testInterruptedSingleAttemptIsReclaimedWithoutReplayingGeneration(string $event, string $format): void
    {
        $this->installStubProviderService();
        $export = match ($event) {
            'provider' => $this->exports->createQueuedExport(StubQueuedExportProvider::handle(), $format),
            'immediate' => $this->exports->createCombinedExport(Source::handle(), [1, 2], $format),
            default => $this->exports->createExport(Source::handle(), 1, $format),
        };
        $stage = $this->stage($export);
        $this->worker($export, 'a', $event, 137);
        self::assertTrue(ExportRecord::findOne($export->id)->isProcessing());
        self::assertDirectoryExists($stage);
        self::assertSame(0700, fileperms($stage) & 0777);
        $attempts = glob($stage . '/*');
        self::assertCount(1, $attempts);
        self::assertSame(0700, fileperms($attempts[0]) & 0777);
        self::assertNotEmpty(glob($attempts[0] . '/*'));
        $this->settings()->autoCleanupExports = false;
        self::assertSame(0, $this->exports->cleanupOldExports());
        self::assertDirectoryExists($stage);
        if ($event !== 'immediate') {
            $this->worker($export, 'a', 'retry');
            self::assertTrue(ExportRecord::findOne($export->id)->isFailed());
            self::assertDirectoryDoesNotExist($stage);
        }
        if ($event === 'provider') {
            self::assertSame('1', file_get_contents("$this->directory/calls"));
        }
        self::assertFileDoesNotExist($export->filePath);
        self::assertTrue($this->exports->deleteExport($export->id));
        self::assertDirectoryDoesNotExist($stage);
    }

    public static function providerMetadataKeys(): iterable
    {
        yield ['reference'];
        yield ['_reportManagerPublication'];
    }

    #[DataProvider('providerMetadataKeys')]
    public function testInterruptedProviderPublicationRequiresOriginalOwnership(string $key): void
    {
        $this->installStubProviderService();
        $export = $this->exports->createQueuedExport(StubQueuedExportProvider::handle(), 'xlsx', options: [
            'metadata' => [$key => 'ref1'],
        ]);
        $this->worker($export, 'a', 'publication', 137);
        self::assertTrue($export->refresh());
        self::assertTrue($export->isProcessing());
        self::assertSame('ref1', $export->getMetadataArray()[$key]);
        $parts = glob("$this->directory/.rm-*.part");
        self::assertCount(1, $parts);
        $bytes = file_get_contents($parts[0]);
        self::assertNotSame('', $bytes);
        $config = Craft::$app->getConfig()->getGeneral();
        $original = $config->securityKey;
        try {
            $config->securityKey = bin2hex(random_bytes(32));
            self::assertFalse($this->exports->deleteExport($export->id));
            self::assertTrue($export->refresh());
            self::assertSame('ref1', $export->getMetadataArray()[$key]);
            self::assertSame($bytes, file_get_contents($parts[0]));
        } finally {
            $config->securityKey = $original;
        }

        $this->worker($export, 'a', 'retry');
        self::assertTrue($export->refresh());
        self::assertTrue($export->isFailed());
        self::assertSame('ref1', $export->getMetadataArray()[$key]);
        self::assertSame('1', file_get_contents("$this->directory/calls"));
        self::assertFileDoesNotExist($parts[0]);
        self::assertFileDoesNotExist($export->filePath);
        self::assertTrue($this->exports->deleteExport($export->id));
    }

    public function testWorkerDeathDuringTransferReclaimsOnlyItsPrivatePart(): void
    {
        $export = $this->exports->createExport(Source::handle(), 1, 'json');
        $peer = "$this->directory/.rm-unrelated.part";
        file_put_contents($peer, 'peer');
        $this->worker($export, 'a', 'publication', 137);
        $parts = array_values(array_diff(glob("$this->directory/.rm-*.part"), [$peer]));
        self::assertCount(1, $parts);
        self::assertSame(0600, fileperms($parts[0]) & 0777);
        self::assertSame(4096, filesize($parts[0]));
        self::assertFileDoesNotExist($export->filePath);
        $this->worker($export, 'a', 'retry');
        self::assertTrue(ExportRecord::findOne($export->id)->isFailed());
        self::assertFileDoesNotExist($parts[0]);
        self::assertSame('peer', file_get_contents($peer));
        self::assertTrue($this->exports->deleteExport($export->id));
    }

    public function testWriterStartupFailureLeavesNoScratch(): void
    {
        $export = $this->exports->createExport(Source::handle(), 1, 'xlsx');
        $this->worker($export, 'a', 'init');
        self::assertSame('Interrupted XLSX initialization', ExportRecord::findOne($export->id)->errorMessage);
        self::assertSame([], glob("$this->directory/a/temp/*"));
        self::assertDirectoryDoesNotExist($this->stage($export));
        self::assertFileDoesNotExist($export->filePath);
    }

    public static function roots(): iterable
    {
        yield ['persistent'];
        yield ['detached'];
        yield ['ephemeral'];
        yield ['exhausted'];
    }

    #[DataProvider('roots')]
    public function testAssemblyReplaysEncryptedPartsAcrossWorkers(string $storage): void
    {
        $export = $this->exports->createExport(ResumableExportSource::handle(), 1, 'csv');
        $stage = $this->stage($export);
        $work = dirname($export->filePath) . '/work-' . $export->uid;
        for ($step = 0; $step < 10; $step++) {
            $this->worker($export, 'a', 'step');
            $export->refresh();
            $state = $export->getMetadataArray()[ExportContinuation::STATE_KEY];
            if ($state['phase'] === 'assembly') {
                break;
            }
        }
        self::assertSame('assembly', $state['phase']);
        $parts = glob($work . '/output-*');
        self::assertNotEmpty($parts);
        $hashes = array_map('sha1_file', $parts);
        self::assertStringNotContainsString('English', file_get_contents($parts[0]));
        $this->worker($export, 'a', 'assembly', 137);
        self::assertDirectoryExists($stage);
        self::assertSame($hashes, array_map('sha1_file', $parts));
        $export->refresh();
        self::assertSame($state, $export->getMetadataArray()[ExportContinuation::STATE_KEY]);
        if ($storage === 'exhausted') {
            $this->worker($export, 'a', 'exhausted');
            self::assertTrue(ExportRecord::findOne($export->id)->isFailed());
            self::assertSame($hashes, array_map('sha1_file', $parts));
            self::assertDirectoryDoesNotExist($stage);
            self::assertTrue($this->exports->deleteExport($export->id));
            self::assertDirectoryDoesNotExist($work);
            return;
        }
        if ($storage === 'ephemeral') {
            FileHelper::removeDirectory("$this->directory/a");
        }
        $retry = $storage === 'persistent' ? 'a' : 'b';
        $this->worker($export, $retry, $storage === 'ephemeral' ? 'ephemeral' : 'step');
        $export->refresh();
        self::assertSame('cleanup', $export->getMetadataArray()[ExportContinuation::STATE_KEY]['phase']);
        $this->worker($export, $retry, $storage === 'ephemeral' ? 'ephemeral' : 'step');
        $export->refresh();
        self::assertTrue($export->isCompleted());
        self::assertDirectoryDoesNotExist($work);
        self::assertDirectoryDoesNotExist($this->stage($export, 'b'));
        self::assertSame($storage === 'detached', is_dir($stage));
        if ($storage === 'detached') {
            $this->worker($export, 'a', 'retry');
            self::assertDirectoryDoesNotExist($stage);
            self::assertTrue(ExportRecord::findOne($export->id)->isCompleted());
        }
        $expected = "ID,Value\n1,'=1+1\n";
        for ($id = 2; $id <= 205; $id++) {
            $expected .= "$id,\"العربية English 1\"\n";
        }
        self::assertSame($expected, $this->exports->getFileContent($export));
        self::assertTrue($this->exports->deleteExport($export->id));
        self::assertFileDoesNotExist($export->filePath);
        self::assertDirectoryDoesNotExist($stage);
    }

    public function testWebCreationQueueGenerationAndSeparateDownloadUseCapturedStorage(): void
    {
        $this->worker(null, 'a', 'web');
        $export = ExportRecord::findOne((int)file_get_contents("$this->directory/created"));
        self::assertTrue($export->isPending());
        $this->worker($export, 'b', 'step');
        $export->refresh();
        self::assertTrue($export->isCompleted(), (string)$export->errorMessage);
        self::assertSame(75, $export->recordCount);
        self::assertDirectoryDoesNotExist($this->stage($export, 'b'));
        $this->worker($export, 'c', 'download');
        $bytes = file_get_contents("$this->directory/download");
        self::assertSame(file_get_contents($export->filePath), $bytes);
        self::assertSame(range(1, 75), array_map('intval', array_slice(explode("\n", trim($bytes)), 1)));
        $this->worker($export, 'c', 'delete');
        self::assertFileDoesNotExist($export->filePath);
        self::assertNull(ExportRecord::findOne($export->id));
    }

    public function testStaleDeliveryCannotReclaimAnActiveAttempt(): void
    {
        $export = $this->exports->createExport(Source::handle(), 1, 'csv');
        $stage = $this->stage($export);
        $observed = false;
        $probe = function($event) use ($export, $stage, &$observed): void {
            if ($observed || $event->sender->progress <= 1 || !$event->sender->isProcessing()) {
                return;
            }
            $observed = true;
            $output = glob($stage . '/*/output')[0];
            $before = file_get_contents($output);
            $this->worker($export, 'a', 'retry');
            self::assertTrue(ExportRecord::findOne($export->id)->isProcessing());
            self::assertSame($before, file_get_contents($output));
        };
        \yii\base\Event::on(ExportRecord::class, ExportRecord::EVENT_AFTER_UPDATE, $probe);
        try {
            $result = $this->exports->generateImmediateExport($export->id, $export->uid);
            self::assertTrue($observed);
            self::assertTrue($result->isCompleted(), (string)$result->errorMessage);
            self::assertSame(1205, $result->recordCount);
            self::assertDirectoryDoesNotExist($stage);
            self::assertTrue($this->exports->deleteExport($export->id));
        } finally {
            \yii\base\Event::off(ExportRecord::class, ExportRecord::EVENT_AFTER_UPDATE, $probe);
        }
    }

    public function testDeniedCleanupAndLinksPreserveDeletionIdentityAndPeer(): void
    {
        $export = $this->exports->createExport(Source::handle(), 1, 'csv');
        $this->worker($export, 'a', 'rows', 137);
        $stage = $this->stage($export);
        $attempt = glob($stage . '/*')[0];
        $peer = $this->exports->createExport(Source::handle(), 1, 'json');
        $this->worker($peer, 'a', 'rows', 137);
        $peerOutput = glob($this->stage($peer) . '/*/output')[0];
        $before = file_get_contents($peerOutput);
        self::assertNotEmpty($before);
        self::assertSame(0600, fileperms($peerOutput) & 0777);
        chmod($attempt, 0500);
        try {
            self::assertFalse($this->exports->deleteExport($export->id));
            self::assertSame($export->uid, ExportRecord::findOne($export->id)->uid);
        } finally {
            chmod($attempt, 0700);
        }
        symlink($this->stage($peer), "$attempt/link");
        try {
            self::assertFalse($this->exports->deleteExport($export->id));
            self::assertSame($before, file_get_contents($peerOutput));
        } finally {
            unlink("$attempt/link");
        }
        $foreign = $stage . '/' . str_repeat('a', 32) . '-' . str_repeat('b', 64);
        mkdir($foreign, 0700);
        try {
            self::assertFalse($this->exports->deleteExport($export->id));
            self::assertDirectoryExists($foreign);
        } finally {
            rmdir($foreign);
        }
        self::assertTrue($this->exports->deleteExport($export->id));
        self::assertDirectoryDoesNotExist($stage);
        self::assertSame($before, file_get_contents($peerOutput));
        self::assertTrue($this->exports->deleteExport($peer->id));
    }

    public function testProviderReplacementOnAnotherNodeFailsOnceAndRetentionReclaimsOriginal(): void
    {
        $this->installStubProviderService();
        $export = $this->exports->createQueuedExport(StubQueuedExportProvider::handle(), 'xlsx');
        $this->worker($export, 'a', 'provider', 137);
        $this->worker($export, 'b', 'retry');
        self::assertTrue(ExportRecord::findOne($export->id)->isFailed());
        self::assertSame('1', file_get_contents("$this->directory/calls"));
        self::assertDirectoryExists($this->stage($export));
        Craft::$app->getDb()->createCommand()->update(ExportRecord::tableName(), [
            'dateCreated' => '2000-01-01 00:00:00',
        ], ['id' => $export->id])->execute();
        $this->settings()->autoCleanupExports = true;
        $this->settings()->exportRetention = 1;
        self::assertSame(1, $this->exports->cleanupOldExports());
        self::assertDirectoryDoesNotExist($this->stage($export));
        self::assertNull(ExportRecord::findOne($export->id));
    }

    public function testUnsafeRootsNeverFallBackToSystemTemp(): void
    {
        $root = "$this->directory/a/temp";
        $webroot = Craft::getAlias('@webroot');
        foreach (['link', 'public', 'denied', 'web'] as $mode) {
            $export = $this->exports->createExport(Source::handle(), 1, 'csv');
            if ($mode === 'web') {
                Craft::setAlias('@webroot', "$this->directory/a");
            } elseif ($mode === 'link') {
                rmdir($root);
                symlink("$this->directory/b/temp", $root);
            } else {
                chmod($root, $mode === 'public' ? 0777 : 0500);
            }
            try {
                $result = $this->exports->generateImmediateExport($export->id, $export->uid);
                self::assertTrue($result->isFailed());
                self::assertFileDoesNotExist($export->filePath);
                self::assertSame([], glob("$root/*"));
            } finally {
                Craft::setAlias('@webroot', $webroot);
                if (is_link($root)) {
                    unlink($root);
                    mkdir($root, 0700);
                }
                chmod($root, 0700);
            }
            self::assertTrue($this->exports->deleteExport($export->id));
        }
    }

    public function testCleanupDenialKeepsTheOriginalFailureAndCanBeRetried(): void
    {
        $export = $this->exports->createExport(Source::handle(), 1, 'csv');
        $directory = null;
        try {
            ExportContinuation::locked($export->id, static function() use ($export, &$directory): void {
                ExportStaging::run($export, static function(ExportStaging $stage) use (&$directory): void {
                    $stage->allocate();
                    $directory = $stage->directory;
                    chmod($directory, 0500);
                    throw new \RuntimeException('Original operation failed');
                });
            });
            self::fail('Missing operation failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('Original operation failed', $error->getMessage());
            self::assertFileExists($directory . '/output');
        } finally {
            if ($directory !== null) {
                chmod($directory, 0700);
            }
        }
        self::assertTrue($this->exports->deleteExport($export->id));
        self::assertDirectoryDoesNotExist($this->stage($export));
    }

    public function testOverlappingAttemptsAndRepeatedAbortPreserveActiveOutput(): void
    {
        $export = $this->exports->createExport(Source::handle(), 1, 'csv');
        ExportContinuation::locked($export->id, function() use ($export): void {
            ExportStaging::run($export, function(ExportStaging $outer) use ($export): void {
                $writer = new StreamedExportWriter('csv', ['A'], $outer);
                $path = $writer->finish(0);
                ExportStaging::run($export, static function(ExportStaging $inner) use ($outer): void {
                    self::assertNotSame($outer->directory, $inner->directory);
                    $other = new StreamedExportWriter('json', ['B'], $inner);
                    $other->abort();
                    $other->abort();
                });
                self::assertSame("A\n", file_get_contents($path));
            });
        });
        self::assertDirectoryDoesNotExist($this->stage($export));
    }

    public static function worksheetFailures(): iterable
    {
        yield ['quota'];
        yield ['short'];
    }

    #[DataProvider('worksheetFailures')]
    public function testWorksheetFailureAllowsCleanRetry(string $event): void
    {
        $export = $this->exports->createExport(Source::handle(), 1, 'xlsx');
        $this->worker($export, 'a', $event);
        self::assertTrue(ExportRecord::findOne($export->id)->isFailed());
        self::assertFileDoesNotExist($export->filePath);
        self::assertDirectoryDoesNotExist($this->stage($export));
        $retry = $this->exports->createExport(Source::handle(), 1, 'xlsx');
        $this->worker($retry, 'a', 'step');
        self::assertTrue(ExportRecord::findOne($retry->id)->isCompleted());
        self::assertTrue($this->exports->deleteExport($retry->id));
    }

    private function stage(ExportRecord $export, string $node = 'a'): string
    {
        return "$this->directory/$node/temp/report-manager-work-$export->uid";
    }

    private function worker(?ExportRecord $export, string $node, string $event, int $expected = 0): void
    {
        $log = "$this->directory/worker.log";
        $stdout = $event === 'download' ? "$this->directory/download" : $log;
        $process = proc_open([
            PHP_BINARY, dirname(__DIR__) . '/Fixtures/Project/staging-worker.php',
            (string)$export?->id, "$this->directory/$node", $event,
            (string)($export?->getMetadataArray()[ExportContinuation::STATE_KEY]['next'] ?? 0),
        ], [1 => ['file', $stdout, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($process);
        try {
            $deadline = microtime(true) + 30;
            do {
                usleep(10000);
                $status = proc_get_status($process);
            } while ($status['running'] && microtime(true) < $deadline);
            self::assertFalse($status['running']);
            $exit = $status['signaled'] && $status['termsig'] === SIGKILL ? 137 : $status['exitcode'];
            clearstatcache();
            self::assertSame($expected, $exit, file_get_contents($log));
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }
    }
}
