<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\tests\Integration;

use craft\queue\Queue;
use lindemannrock\reportmanager\jobs\GenerateExportJob;
use lindemannrock\reportmanager\jobs\ProcessScheduledReportJob;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\records\ReportRecord;
use lindemannrock\reportmanager\tests\Stubs\LegacyEntryExportSource;
use lindemannrock\reportmanager\tests\Stubs\ResumableExportSource;
use lindemannrock\reportmanager\tests\Support\ExportStepQueue;
use lindemannrock\reportmanager\tests\Support\ReservationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Transaction and replay boundaries of a scheduled report.
 *
 * @since 5.6.5
 */
final class ScheduledOccurrenceTest extends ReservationTestCase
{
    public static function modes(): iterable
    {
        yield 'combined' => ['combined', 1];
        yield 'separate' => ['separate', 2];
    }

    #[DataProvider('modes')]
    public function testScheduledExportsDoNotInheritTheQueueRunnerIdentity(string $mode, int $count): void
    {
        [$report] = $this->schedule($mode);
        $user = $this->createTestUser(self::MARKER . 'queue_runner');
        $this->actingAs($user);

        self::assertSame([$count, 0], $this->reports->finishScheduledOccurrence((int)$report->id, null));
        $exports = ExportRecord::findAll(['reportId' => $report->id]);
        self::assertCount($count, $exports);
        foreach ($exports as $export) {
            self::assertSame(ExportRecord::TRIGGER_SCHEDULED, $export->triggeredBy);
            self::assertNull($export->triggeredByUserId);
        }

        $manual = $report->isCombined()
            ? $this->exports->createCombinedExport($report->dataSource, [1, 2], 'json')
            : $this->exports->createExport($report->dataSource, 1, 'json');
        self::assertTrue($manual->refresh());
        self::assertSame($user->id, $manual->triggeredByUserId);
    }

    #[DataProvider('modes')]
    public function testRolledBackAdmissionAndCommittedAdmissionReplay(string $mode, int $count): void
    {
        [$report, $id] = $this->schedule($mode);
        $this->reserve($id, 'uncommitted-child', 75);
        self::assertSame(0, (int)ExportRecord::find()->where(['reportId' => $report->id])->count());
        self::assertSame(0, $this->children());
        self::assertTrue($report->refresh());
        self::assertSame(0, json_decode($report->occurrenceCheckpoint, true)['queued']);
        $due = $report->nextScheduledAt;
        $this->reserve($id, 'committed-child', 75);
        self::assertTrue($report->refresh());
        self::assertSame(1, json_decode($report->occurrenceCheckpoint, true)['queued']);
        self::assertSame($due, $report->nextScheduledAt);
        self::assertSame(1, $this->children());
        $first = ExportRecord::findOne(['reportId' => $report->id]);
        $this->reserve($id);
        self::assertTrue($report->refresh());
        self::assertNull($report->occurrenceCheckpoint);
        self::assertGreaterThan($due, $report->nextScheduledAt);
        self::assertSame($count, $this->children());
        self::assertSame($count, (int)ExportRecord::find()->where(['reportId' => $report->id])->count());
        self::assertTrue($first->refresh());
        self::assertSame($mode === 'combined', $first->isCombinedExport());
        $this->drainChildren();
        foreach (ExportRecord::findAll(['reportId' => $report->id]) as $export) {
            self::assertSame('completed', $export->status);
            $expected = $mode === 'combined' ? 410 : 205;
            self::assertSame($expected, (int)$export->recordCount);
            self::assertCount($expected, json_decode(file_get_contents($export->filePath), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function testEditsAndHistoryDeletionPreserveRemainingFrozenTargetAndNewDueTime(): void
    {
        [$report, $id] = $this->schedule('separate');
        $this->reserve($id, 'committed-child', 75);
        $first = ExportRecord::findOne(['reportId' => $report->id]);
        self::assertSame(1, (int)$first->entityId);
        self::assertTrue($this->exports->deleteExport((int)$first->id));
        $this->settings()->enableScheduledReports = true;
        $report->refresh();
        $report->exportFormat = 'csv';
        $report->exportMode = 'combined';
        $report->schedule = 'weekly';
        $report->setEntityIdsArray([1]);
        self::assertTrue($this->reports->saveReport($report));
        $report->refresh();
        $newDue = $report->nextScheduledAt;
        $this->reserve($id);
        self::assertTrue($report->refresh());
        self::assertSame($newDue, $report->nextScheduledAt);
        self::assertNull($report->occurrenceCheckpoint);
        $remaining = ExportRecord::find()->where(['reportId' => $report->id])->all();
        self::assertCount(1, $remaining);
        self::assertInstanceOf(ExportRecord::class, $remaining[0]);
        self::assertSame(2, (int)$remaining[0]->entityId);
        self::assertSame('json', $remaining[0]->format);
        self::assertSame(2, $this->children());
    }

    public function testConcurrentReservationsCannotAdmitTheSameChild(): void
    {
        [$report, $id] = $this->schedule('separate');
        $first = $this->worker($id, 'live-schedule');
        self::assertTrue($first->waitUntil(static fn($type, $data) => str_contains($data, 'holding')));
        $second = $this->worker($id, 'observe');
        self::assertTrue($second->waitUntil(static fn($type, $data) => str_contains($data, 'reserved')));
        touch($this->dir . '/resume');
        self::assertSame(0, $first->wait(), $first->getErrorOutput());
        self::assertSame(0, $second->wait(), $second->getErrorOutput());
        self::assertSame(2, $this->children());
        $entities = ExportRecord::find()->select('entityId')->where(['reportId' => $report->id])->orderBy('entityId')->column();
        self::assertSame([1, 2], array_map('intval', $entities));
        self::assertTrue($report->refresh());
        self::assertNull($report->occurrenceCheckpoint);
    }

    public static function notificationTiming(): iterable
    {
        yield 'delivered' => [true];
        yield 'in flight' => [false];
    }

    #[DataProvider('notificationTiming')]
    public function testExternalNotificationCanArriveBeforeProducerAcknowledgesAdmission(bool $delivered): void
    {
        [$report, $id] = $this->schedule('combined');
        $this->reserve($id, 'proxy-loss', 75);
        $child = (string)file_get_contents($this->dir . '/notification');
        self::assertSame(1, $this->children());
        self::assertTrue($report->refresh());
        $prepared = json_decode($report->occurrenceCheckpoint, true, flags: JSON_THROW_ON_ERROR)['preparedId'];
        self::assertSame($prepared, (int)ExportRecord::findOne(['reportId' => $report->id])->id);
        // Deliver the captured Craft proxy notification before the producer recovers.
        if ($delivered) {
            $this->reserve($child);
        }
        $beforeReplay = $this->children();
        $this->reserve($id, 'proxy');
        self::assertSame(1, (int)ExportRecord::find()->where(['reportId' => $report->id])->count());
        self::assertSame($beforeReplay + ($delivered ? 0 : 1), $this->children());
        $this->drainChildren();
        $export = ExportRecord::findOne($prepared);
        self::assertSame('completed', $export->status);
        self::assertSame(410, (int)$export->recordCount);
        self::assertTrue($report->refresh());
        self::assertNull($report->occurrenceCheckpoint);
    }

    public static function proxyFailureTiming(): iterable
    {
        yield 'child completed before acknowledgement' => ['completed', [1, 0]];
        yield 'child still running at acknowledgement' => ['processing', [1, 0]];
        yield 'proxy rejected before delivery' => ['pending', [0, 1]];
    }

    #[DataProvider('proxyFailureTiming')]
    public function testProxyPushFailureCountsClaimedExports(string $stateAtThrow, array $expectedCounts): void
    {
        [$report] = $this->schedule('separate');
        $report->dataSource = LegacyEntryExportSource::handle();
        $report->setEntityIdsArray([1]);
        self::assertTrue($report->save(false));
        $proxy = new ExportStepQueue();
        $this->workerQueue->proxyQueue = $proxy;
        $liveWorker = null;
        $before = null;
        $digest = null;
        $eventName = $stateAtThrow === 'pending' ? Queue::EVENT_BEFORE_PUSH : Queue::EVENT_AFTER_PUSH;
        $proxy->on($eventName, function($event) use ($stateAtThrow, $report, &$liveWorker, &$before, &$digest): void {
            $childId = (string)$event->job->jobId;
            if ($stateAtThrow === 'completed') {
                $this->reserve($childId);
            } elseif ($stateAtThrow === 'processing') {
                $liveWorker = $this->worker($childId, 'hold-processing');
                $liveWorker->waitUntil(static fn($type, $data) => str_contains($data, 'holding'));
            }
            $before = ExportRecord::findOne(['reportId' => $report->id]);
            if ($before->isCompleted()) {
                $digest = hash_file('sha256', $before->filePath);
            }
            throw new \RuntimeException('Proxy push failed.');
        });

        try {
            $counts = $this->reports->finishScheduledOccurrence((int)$report->id, null);
            self::assertInstanceOf(ExportRecord::class, $before);
            self::assertSame($stateAtThrow, $before->status);
            $export = ExportRecord::findOne($before->id);
            $expectedStatus = $stateAtThrow === 'pending' ? 'failed' : $stateAtThrow;
            self::assertSame([$expectedStatus, $expectedCounts], [$export->status, $counts]);
            self::assertTrue($report->refresh());
            self::assertNull($report->occurrenceCheckpoint);
            self::assertSame(1, (int)ExportRecord::find()->where(['reportId' => $report->id])->count());
            if ($stateAtThrow === 'pending') {
                self::assertNull($export->startedAt);
                self::assertStringContainsString('could not be queued', $export->errorMessage);
                $this->drainChildren();
                self::assertTrue($export->refresh());
                self::assertSame('failed', $export->status);
                self::assertFileDoesNotExist($export->filePath);
                return;
            }
            self::assertNull($export->errorMessage);
            self::assertSame($before->startedAt, $export->startedAt);
            self::assertSame($before->completedAt, $export->completedAt);
            if ($liveWorker !== null) {
                touch($this->dir . '/resume');
                self::assertSame(0, $liveWorker->wait(), $liveWorker->getErrorOutput());
            }
            $export->refresh();
            self::assertSame('completed', $export->status);
            self::assertNull($export->errorMessage);
            self::assertFileExists($export->filePath);
            self::assertCount((int)$export->recordCount, json_decode(file_get_contents($export->filePath), true, flags: JSON_THROW_ON_ERROR));
            if ($digest !== null) {
                self::assertSame($digest, hash_file('sha256', $export->filePath));
            }
        } finally {
            if ($liveWorker !== null && $liveWorker->isRunning()) {
                touch($this->dir . '/resume');
                $liveWorker->wait();
            }
        }
    }

    private function drainChildren(): void
    {
        for ($step = 0; $step < 64; $step++) {
            $id = $this->jobs()->select('id')->where(['like', 'job', GenerateExportJob::class])->orderBy('id')->scalar();
            if ($id === false) {
                return;
            }
            $this->reserve((string)$id);
        }
        self::fail('Scheduled exports did not finish.');
    }

    private function children(): int
    {
        return (int)$this->jobs()->where(['like', 'job', GenerateExportJob::class])->count();
    }

    private function schedule(string $mode): array
    {
        $due = new \DateTime('-1 day');
        $report = new ReportRecord([
            'name' => 'Scheduled fixture', 'handle' => self::MARKER . 'scheduled',
            'enabled' => true, 'enableSchedule' => true, 'schedule' => 'daily',
            'nextScheduledAt' => $due, 'dataSource' => ResumableExportSource::handle(),
            'exportMode' => $mode, 'exportFormat' => 'json', 'dateRange' => 'all',
        ]);
        $report->setEntityIdsArray([1, 2]);
        self::assertTrue($report->save(false));
        $id = $this->workerQueue->push(new ProcessScheduledReportJob(['reportId' => $report->id, 'due' => $due->getTimestamp()]));
        return [$report, $id];
    }
}
