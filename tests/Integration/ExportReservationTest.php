<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\tests\Integration;

use lindemannrock\reportmanager\jobs\GenerateExportJob;
use lindemannrock\reportmanager\tests\Stubs\LegacyEntryExportSource;
use lindemannrock\reportmanager\tests\Stubs\ResumableExportSource;
use lindemannrock\reportmanager\tests\Stubs\StubQueuedExportProvider;
use lindemannrock\reportmanager\tests\Support\ReservationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Generation after lease expiry on the Craft database queue.
 *
 * @since 5.6.5
 */
final class ExportReservationTest extends ReservationTestCase
{
    public function testInterruptedStepExhaustsOnceAndManualQueueRetryPreservesTerminalRecord(): void
    {
        $export = $this->exports->createExport(ResumableExportSource::handle(), 1, 'json');
        $id = $this->workerQueue->push(new GenerateExportJob(['exportId' => $export->id]));
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->reserve($id, 'selection-loss', 137);
            self::assertSame($attempt, (int)$this->jobs()->select('attempt')->scalar());
            $export->refresh();
            self::assertSame('processing', $export->status);
        }
        $this->reserve($id, 'selection-loss');
        self::assertSame(1, (int)$this->jobs()->select('fail')->scalar());
        $export->refresh();
        self::assertSame('failed', $export->status);
        self::assertSame('Could not generate export.', $export->errorMessage);
        self::assertFileDoesNotExist($export->filePath);
        $this->workerQueue->retry($id);
        self::assertSame(0, (int)$this->jobs()->select('attempt')->scalar());
        $this->reserve($id);
        self::assertSame("processing\nfailed\n", file_get_contents($this->dir . '/states'));
        self::assertSame(0, (int)$this->jobs()->count());
    }

    public function testStaleFourthReservationPreservesSuccessorAndAllOutputRows(): void
    {
        $export = $this->exports->createExport(ResumableExportSource::handle(), 1, 'json');
        $id = $this->workerQueue->push(new GenerateExportJob(['exportId' => $export->id]));
        for ($i = 0; $i < 3; $i++) {
            $this->reserve($id, 'before-release', 75);
        }
        $pending = $this->jobs()->where(['not', ['id' => $id]])->one();
        self::assertIsArray($pending);
        $this->reserve($id, 'before-release');
        self::assertSame($pending, $this->jobs()->where(['id' => $pending['id']])->one());
        $export->refresh();
        self::assertSame('processing', $export->status);
        for ($i = 0; $i < 50 && ($next = $this->jobs()->select('id')->where(['fail' => false])->scalar()); $i++) {
            $this->reserve((string)$next);
        }
        $export->refresh();
        self::assertSame('completed', $export->status);
        self::assertSame(205, (int)$export->recordCount);
        $rows = json_decode(file_get_contents($export->filePath), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(range(1, 205), array_map('intval', array_column($rows, 'ID')));
    }

    public static function singleJobSources(): iterable
    {
        yield 'provider' => [true];
        yield 'opt-out' => [false];
    }

    #[DataProvider('singleJobSources')]
    public function testAbandonedSingleJobFailsWithoutGeneratingAgain(bool $provider): void
    {
        $this->installStubProviderService();
        $export = $provider ? $this->exports->createQueuedExport(StubQueuedExportProvider::handle(), 'csv', [])
            : $this->exports->createExport(LegacyEntryExportSource::handle(), 1, 'csv');
        $id = $this->workerQueue->push(new GenerateExportJob(['exportId' => $export->id]));
        $this->reserve($id, $provider ? 'provider-loss' : 'processing-loss', 75);
        $export->refresh();
        self::assertSame('processing', $export->status);
        $this->reserve($id);
        $export->refresh();
        self::assertSame('failed', $export->status);
        self::assertSame(1, (int)$this->jobs()->select('fail')->scalar());
        self::assertFileDoesNotExist($export->filePath);
        if ($provider) {
            self::assertSame("provider\n", file_get_contents($this->dir . '/calls'));
        }
    }

    public function testLiveProviderKeepsOwnershipAndCompletedReplayPreservesOutput(): void
    {
        $this->installStubProviderService();
        $export = $this->exports->createQueuedExport(StubQueuedExportProvider::handle(), 'csv', []);
        $job = new GenerateExportJob(['exportId' => $export->id]);
        $id = $this->workerQueue->push($job);
        $first = $this->worker($id, 'live-provider');
        self::assertTrue($first->waitUntil(static fn($type, $data) => str_contains($data, 'holding')));
        $this->reserve($id);
        $export->refresh();
        self::assertSame('processing', $export->status);
        self::assertSame(0, (int)$this->jobs()->select('fail')->scalar());
        touch($this->dir . '/resume');
        self::assertSame(0, $first->wait());
        $export->refresh();
        self::assertSame('completed', $export->status);
        $contents = file_get_contents($export->filePath);
        self::assertStringContainsString('retained', $contents);
        $this->reserve($this->workerQueue->push($job));
        $export->refresh();
        self::assertSame('completed', $export->status);
        self::assertSame(1, (int)$export->recordCount);
        self::assertSame($contents, file_get_contents($export->filePath));
        self::assertSame("provider\n", file_get_contents($this->dir . '/calls'));
    }
}
