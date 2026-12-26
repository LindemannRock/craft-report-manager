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
use craft\base\FsInterface;
use craft\fs\Local;
use craft\services\Volumes;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\reportmanager\controllers\ExportsController;
use lindemannrock\reportmanager\export\QueuedExportResult;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\ReportManager;
use lindemannrock\reportmanager\tests\Stubs\StubExportVolume;
use lindemannrock\reportmanager\tests\Stubs\StubQueuedExportProvider;
use lindemannrock\reportmanager\tests\Support\ExportStepQueue;
use lindemannrock\reportmanager\tests\TestCase;
use yii\web\NotFoundHttpException;

/**
 * @since 5.7.0
 */
final class ExportPublicationTest extends TestCase
{
    private Volumes $original;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = Craft::$app->getVolumes();
        $this->installStubProviderService();
        $this->settings()->exportVolumeUid = '';
        $this->settings()->exportPath = $this->root = $this->createTrackedTempDirectory('report-publication-');
    }

    protected function tearDown(): void
    {
        Craft::$app->set('volumes', $this->original);
        parent::tearDown();
    }

    private function volume(FsInterface $fs): void
    {
        $store = new StubExportVolume($fs, [
            'uid' => '__rm_test_publication', 'handle' => '__rm_test_publication',
            'name' => 'Publication', 'subpath' => 'nested',
        ]);
        $volumes = $this->createMock(Volumes::class);
        $volumes->method('getVolumeByUid')->with($store->uid)->willReturn($store);
        Craft::$app->set('volumes', $volumes);
        $this->settings()->exportVolumeUid = $store->uid;
    }

    private function provider(): ExportRecord
    {
        return $this->exports->createQueuedExport(StubQueuedExportProvider::handle(), 'json');
    }

    public static function providerReferences(): iterable
    {
        foreach (['reference', '_reportManagerPublication'] as $key) {
            foreach (['pending', 'completed', 'failed'] as $status) {
                yield "$key $status" => [$key, 'ref1', $status];
            }
        }
        yield 'digest-shaped reference' => ['_reportManagerPublication', str_repeat('a', 64), 'completed'];
        yield 'structured reference' => ['_reportManagerPublication', ['reference' => 'ref1'], 'completed'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerReferences')]
    public function testProviderReferenceSurvivesPublicationAndDeletion(string $key, string|array $value, string $status): void
    {
        $this->volume(new Local(['path' => $this->root]));
        $export = $this->exports->createQueuedExport(StubQueuedExportProvider::handle(), 'json', options: [
            'metadata' => [$key => $value],
        ]);
        $metadata = $export->getMetadataArray();
        self::assertSame($value, $metadata[$key]);
        $path = "$this->root/nested/$export->filePath";
        if ($status !== 'pending') {
            $original = Craft::$app->getQueue();
            $queue = new ExportStepQueue();
            try {
                Craft::$app->set('queue', $queue);
                if ($status === 'failed') {
                    StubQueuedExportProvider::$nextResult = new \RuntimeException('Provider stopped.');
                }
                self::assertTrue($this->exports->queueExportGeneration($export));
                self::assertTrue($queue->runReserved(array_shift($queue->messages), 1));
            } finally {
                Craft::$app->set('queue', $original);
            }
        }

        self::assertTrue($export->refresh());
        self::assertSame($status, $export->status);
        self::assertSame($metadata, $export->getMetadataArray());
        if ($export->isCompleted()) {
            $rows = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([['col1' => 'a', 'col2' => 1], ['col1' => 'b', 'col2' => 2]], $rows);
            self::assertSame(filesize($path), $export->fileSize);
        } else {
            self::assertNull($this->exports->getDownloadUrl($export));
            self::assertFileDoesNotExist($path);
        }

        self::assertTrue($this->exports->deleteExport($export->id));
        self::assertNull(ExportRecord::findOne($export->id));
        self::assertFileDoesNotExist($path);
    }

    public function testFileLimitWithholdsTruncatedVolumeDownloadAndHealthyJobRecovers(): void
    {
        $this->volume(new Local(['path' => $this->root]));
        $value = str_repeat('x', 65536);
        StubQueuedExportProvider::$nextResult = QueuedExportResult::table(['value'], [[$value]]);
        $source = ExportHelper::jsonContent([['value' => $value]]);
        $original = Craft::$app->getQueue();
        $request = Craft::$app->getRequest();
        $response = Craft::$app->getResponse();
        $queue = new ExportStepQueue();
        try {
            Craft::$app->set('queue', $queue);
            Craft::$app->set('request', new Request(['enableCookieValidation' => false, 'enableCsrfValidation' => false]));
            $admin = $this->createTestUser('__rm_test_publication_admin', ['admin' => true]);
            $admin->admin = true;
            self::assertTrue(Craft::$app->getElements()->saveElement($admin, false));
            $this->actingAs($admin);
            foreach ([true, false] as $limited) {
                $export = $this->provider();
                self::assertTrue($this->exports->queueExportGeneration($export));
                $message = array_shift($queue->messages);
                $limits = posix_getrlimit();
                $soft = $limits['soft filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limits['soft filesize'];
                $hard = $limits['hard filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limits['hard filesize'];
                $handler = pcntl_signal_get_handler(SIGXFSZ);
                try {
                    if ($limited) {
                        self::assertTrue(pcntl_signal(SIGXFSZ, SIG_IGN));
                        self::assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, 4096, $hard));
                    }
                    $ran = @$queue->runReserved($message, 1);
                } finally {
                    posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard);
                    pcntl_signal(SIGXFSZ, $handler);
                }
                self::assertTrue($ran);
                self::assertTrue($export->refresh());
                $file = "$this->root/nested/$export->filePath";
                $download = new Response();
                Craft::$app->set('response', $download);
                $controller = new ExportsController('exports', ReportManager::$plugin);
                Craft::$app->getRequest()->getHeaders()->set('Accept', 'application/json');
                Craft::$app->getRequest()->setQueryParams(['id' => $export->id]);
                $status = $controller->actionStatus()->data;
                self::assertSame(!$limited, $status['isCompleted']);
                self::assertSame($limited, $status['downloadUrl'] === null);
                $level = ob_get_level();
                ob_start();
                try {
                    $controller->actionDownload((int)$export->id);
                    self::assertTrue(rewind($download->stream[0]));
                    $body = stream_get_contents($download->stream[0]);
                    self::assertFalse($limited);
                    self::assertSame($source, $body);
                    self::assertSame($source, file_get_contents($file));
                    self::assertSame(strlen($source), $export->fileSize);
                    self::assertSame(0600, fileperms($file) & 0777);
                } catch (NotFoundHttpException $error) {
                    self::assertTrue($limited, (string)$export->errorMessage);
                    self::assertSame(404, $error->statusCode);
                    self::assertTrue($export->isFailed());
                    self::assertNull($this->exports->getDownloadUrl($export));
                    self::assertFileDoesNotExist($file);
                    self::assertSame([], glob(dirname($file) . '/.*.part'));
                } finally {
                    if (ob_get_level() > $level) {
                        ob_end_clean();
                    }
                    if (is_array($download->stream) && is_resource($download->stream[0])) {
                        fclose($download->stream[0]);
                    }
                }
                self::assertTrue($this->exports->deleteExport((int)$export->id));
            }
        } finally {
            Craft::$app->set('request', $request);
            Craft::$app->set('response', $response);
            Craft::$app->set('queue', $original);
        }
    }

    public static function visibility(): iterable
    {
        yield ['delayed', 4, 1];
        yield ['invisible', 4, 0];
        yield ['short', 4, 3];
        yield ['unknown', 2, 1];
        yield ['throw', 1, 0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('visibility')]
    public function testGenericVolumeRequiresAcknowledgementAndBoundedVisibility(string $mode, int $probes, int $sizes): void
    {
        $fs = $this->createMock(FsInterface::class);
        $calls = 0;
        $object = null;
        $fs->expects(self::exactly($probes))->method('fileExists')->willReturnCallback(
            static function() use (&$calls, $mode): bool {
                $calls++;
                return match ($mode) {
                    'invisible' => false,
                    'delayed' => $calls === 4,
                    default => $calls > 1,
                };
            }
        );
        $fs->expects(self::once())->method('write')->willReturnCallback(
            static function(string $path, string $bytes) use (&$object, $mode): void {
                $object = $mode === 'short' ? substr($bytes, 0, 3) : $bytes;
                if ($mode === 'throw') {
                    throw new \RuntimeException('Lost write response.');
                }
            }
        );
        $fs->expects(self::exactly($sizes))->method('getFileSize')->willReturnCallback(
            static function() use (&$object, $mode): int {
                if ($mode === 'unknown') {
                    throw new \RuntimeException('No size available.');
                }
                return strlen($object);
            }
        );
        $fs->expects(self::never())->method('deleteFile');
        $fs->expects(self::never())->method('renameFile');
        $this->volume($fs);
        $export = $this->provider();
        $path = $export->filePath;
        $expected = ExportHelper::jsonContent([['col1' => 'a', 'col2' => 1], ['col1' => 'b', 'col2' => 2]]);
        self::assertSame($mode === 'delayed', $this->exports->generateQueuedExport($export));
        self::assertTrue($export->refresh());
        self::assertSame($path, $export->filePath);
        self::assertSame($mode === 'short' ? substr($expected, 0, 3) : $expected, $object);
        self::assertSame($mode === 'delayed', $export->isCompleted());
        if ($mode !== 'delayed') {
            self::assertNull($this->exports->getDownloadUrl($export));
        }
    }

    public function testPublicLocalVolumeIsRefusedBeforeTransfer(): void
    {
        $this->volume(new Local(['path' => $this->root, 'hasUrls' => true]));
        $export = $this->provider();
        self::assertFalse($this->exports->generateQueuedExport($export));
        self::assertDirectoryDoesNotExist("$this->root/nested");
    }

    public function testCompletionAcknowledgementLossDoesNotUndoCommittedProviderResult(): void
    {
        $export = $this->provider();
        $lost = false;
        $export->on(ExportRecord::EVENT_AFTER_UPDATE, static function($event) use (&$lost): void {
            if ($event->sender->isCompleted()) {
                $lost = true;
                throw new \RuntimeException('Acknowledgement lost.');
            }
        });
        self::assertTrue($this->exports->generateQueuedExport($export));
        self::assertTrue($lost);
        self::assertTrue($export->refresh());
        self::assertTrue($export->isCompleted());
        self::assertSame(filesize($export->filePath), $export->fileSize);
        self::assertCount(1, StubQueuedExportProvider::$generateCalls);
    }

    public function testCompletedHistoryCannotBeRepublished(): void
    {
        $export = $this->provider();
        self::assertTrue($this->exports->generateQueuedExport($export));
        $bytes = file_get_contents($export->filePath);
        StubQueuedExportProvider::$nextResult = QueuedExportResult::table(['other'], [['changed']]);
        self::assertFalse($this->exports->generateQueuedExport($export));
        self::assertTrue($export->refresh());
        self::assertTrue($export->isCompleted());
        self::assertSame($bytes, file_get_contents($export->filePath));
        self::assertCount(1, StubQueuedExportProvider::$generateCalls);
    }

    public function testRejectedProviderCompletionKeepsExactDeletionIdentity(): void
    {
        $export = $this->provider();
        $export->on(ExportRecord::EVENT_BEFORE_UPDATE, static function($event): void {
            $event->isValid = !$event->sender->isCompleted();
        });
        self::assertFalse($this->exports->generateQueuedExport($export));
        self::assertTrue($export->refresh());
        self::assertTrue($export->isFailed());
        self::assertLessThan(100, $export->progress);
        self::assertNull($this->exports->getDownloadUrl($export));
        self::assertFileExists($export->filePath);
        self::assertTrue($this->exports->deleteExport($export->id));
        self::assertFileDoesNotExist($export->filePath);
    }
}
