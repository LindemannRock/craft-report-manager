<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\tests\Support;

use Craft;
use craft\db\Query;
use craft\queue\Queue;
use lindemannrock\reportmanager\tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * Shares an owned database queue between independently bootstrapped workers.
 *
 * @since 5.6.5
 */
abstract class ReservationTestCase extends TestCase
{
    protected Queue $workerQueue;
    protected string $dir;
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->createTrackedTempDirectory('report-reservations-');
        $this->settings()->exportPath = $this->dir;
        $this->settings()->exportVolumeUid = '';
        $table = 'rm_reservations_' . bin2hex(random_bytes(8));
        Craft::$app->getDb()->createCommand("CREATE TABLE $table LIKE {{%queue}}")->execute();
        $this->workerQueue = new Queue(['tableName' => $table, 'channel' => 'owned']);
        Craft::$app->set('queue', $this->workerQueue);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->processes as $process) {
                $process->stop(0);
            }
            Craft::$app->getDb()->createCommand()->dropTable($this->workerQueue->tableName)->execute();
        } finally {
            parent::tearDown();
        }
    }

    protected function jobs(): Query
    {
        return (new Query())->from($this->workerQueue->tableName);
    }

    protected function worker(string $id, string $mode = 'run'): Process
    {
        $row = $this->jobs()->where(['id' => $id])->one();
        self::assertIsArray($row);
        $clock = max(time(), (int)$row['timePushed'] + (int)$row['delay'], (int)$row['timeUpdated'] + (int)$row['ttr'] + 2);
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Project/reservation-worker.php',
            $this->workerQueue->tableName, $id, (string)$clock, $mode, $this->dir, ]);
        $this->processes[] = $process;
        $process->start();
        return $process;
    }

    protected function reserve(string $id, string $mode = 'run', int $expected = 0): void
    {
        $worker = $this->worker($id, $mode);
        try {
            $status = $worker->wait();
        } catch (\Symfony\Component\Process\Exception\ProcessSignaledException $error) {
            $status = 128 + $worker->getTermSignal();
        }
        self::assertSame($expected, $status, $worker->getOutput() . $worker->getErrorOutput());
    }
}
