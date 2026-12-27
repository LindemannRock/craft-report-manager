<?php
/**
 * LindemannRock Report Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\tests\Integration;

use craft\queue\QueueInterface;
use lindemannrock\reportmanager\events\RegisterDataSourcesEvent;
use lindemannrock\reportmanager\export\OutputFault;
use lindemannrock\reportmanager\export\StreamedExportWriter;
use lindemannrock\reportmanager\jobs\GenerateExportJob;
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\services\DataSourcesService;
use lindemannrock\reportmanager\storage\ExportStaging;
use lindemannrock\reportmanager\tests\Stubs\StubLargeExportDataSource;
use lindemannrock\reportmanager\tests\Support\WorkbookReader;
use lindemannrock\reportmanager\tests\TestCase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Standard export generation across bounded source reads and disk-backed output.
 *
 * @since 5.5.2
 */
final class LargeExportGenerationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StubLargeExportDataSource::reset();

        $this->settings()->exportVolumeUid = '';
        $this->settings()->exportPath = $this->createTrackedTempDirectory('report-large-export-');

        $service = new DataSourcesService();
        $service->on(
            DataSourcesService::EVENT_REGISTER_DATA_SOURCES,
            static function(RegisterDataSourcesEvent $event): void {
                $event->register(
                    StubLargeExportDataSource::handle(),
                    StubLargeExportDataSource::displayName(),
                    StubLargeExportDataSource::class,
                );
            },
        );
        $this->swapPluginComponent('report-manager', 'dataSources', $service);

        // Simulate an upgraded 5.5.1 installation retaining the old default.
        $this->settings()->maxExportBatchSize = 10000;
        $this->settings()->csvDelimiter = ',';
        $this->settings()->csvEnclosure = '"';
        $this->settings()->csvIncludeBom = false;
    }

    /** @return iterable<string, array{string}> */
    public static function formatProvider(): iterable
    {
        yield 'CSV' => ['csv'];
        yield 'JSON' => ['json'];
        yield 'XLSX' => ['xlsx'];
    }

    /** @return iterable<string, array{int, int, list<int>}> */
    public static function supportedWindowSizeProvider(): iterable
    {
        yield 'minimum' => [100, 13, range(0, 1200, 100)];
        yield 'maximum' => [1000, 2, [0, 1000]];
    }

    #[DataProvider('formatProvider')]
    public function testStandardExportUsesBoundedReadsAndProducesEveryRow(string $format): void
    {
        $export = $this->exports->createExport(
            StubLargeExportDataSource::handle(),
            StubLargeExportDataSource::PRIMARY_ENTITY_ID,
            $format,
            ['fieldHandles' => ['id', 'shared']],
        );

        self::assertTrue($this->exports->generateExport($export));

        $fresh = ExportRecord::findOne($export->id);
        self::assertNotNull($fresh);
        self::assertSame(ExportRecord::STATUS_COMPLETED, $fresh->status);
        self::assertSame(1205, $fresh->recordCount);
        self::assertTrue($this->exports->fileExists($fresh));
        self::assertSame(
            [
                ['entityId' => 1, 'fieldHandles' => ['id', 'shared'], 'limit' => 1000, 'offset' => 0],
                ['entityId' => 1, 'fieldHandles' => ['id', 'shared'], 'limit' => 1000, 'offset' => 1000],
            ],
            StubLargeExportDataSource::$exportRequests,
        );

        $this->assertGeneratedFile($fresh, $format, 1205);
    }

    public function testCombinedExportStreamsEachEntityAndAlignsSelectedColumns(): void
    {
        $export = $this->exports->createCombinedExport(
            StubLargeExportDataSource::handle(),
            [StubLargeExportDataSource::PRIMARY_ENTITY_ID, StubLargeExportDataSource::SECONDARY_ENTITY_ID],
            'csv',
            ['fieldHandles' => ['id', 'shared']],
        );

        self::assertSame(['id', 'shared'], $export->getFieldHandlesUsedArray());
        $progressUpdates = [];
        self::assertTrue($this->exports->generateCombinedExport(
            $export,
            static function(int $progress) use (&$progressUpdates): void {
                $progressUpdates[] = $progress;
            },
        ));

        $fresh = ExportRecord::findOne($export->id);
        self::assertNotNull($fresh);
        self::assertSame(1280, $fresh->recordCount);
        self::assertSame(100, $fresh->progress);
        self::assertContains(99, $progressUpdates);
        self::assertNotEmpty(array_filter(
            $progressUpdates,
            static fn(int $progress): bool => $progress > 1 && $progress < 99,
        ));
        self::assertSame([1, 1, 2], array_column(StubLargeExportDataSource::$exportRequests, 'entityId'));
        self::assertSame([0, 1000, 0], array_column(StubLargeExportDataSource::$exportRequests, 'offset'));
        self::assertSame([1000, 1000, 1000], array_column(StubLargeExportDataSource::$exportRequests, 'limit'));

        $stream = $this->openExportStream($fresh);
        self::assertIsResource($stream);
        $header = fgetcsv($stream, escape: '');
        self::assertSame(['Dataset Name', 'Identifier', 'Shared Value'], $header);

        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        self::assertCount(1280, $rows);
        self::assertSame('Primary Dataset', $rows[0][0]);
        self::assertSame('Secondary Dataset', $rows[1205][0]);
        self::assertSame("'=SUM(1,1)", $rows[0][2]);
    }

    #[DataProvider('supportedWindowSizeProvider')]
    public function testConfiguredWindowIsHonored(int $batchSize, int $requestCount, array $offsets): void
    {
        $this->settings()->maxExportBatchSize = $batchSize;
        $export = $this->exports->createExport(
            StubLargeExportDataSource::handle(),
            StubLargeExportDataSource::PRIMARY_ENTITY_ID,
            'json',
            ['fieldHandles' => ['id']],
        );

        self::assertTrue($this->exports->generateExport($export));

        $fresh = ExportRecord::findOne($export->id);
        self::assertNotNull($fresh);
        self::assertSame(1205, $fresh->recordCount);
        self::assertCount($requestCount, StubLargeExportDataSource::$exportRequests);
        self::assertSame(
            $offsets,
            array_column(StubLargeExportDataSource::$exportRequests, 'offset'),
        );
        self::assertSame(
            array_fill(0, $requestCount, $batchSize),
            array_column(StubLargeExportDataSource::$exportRequests, 'limit'),
        );
    }

    public static function outputFailures(): iterable
    {
        yield 'final field' => ['tail', true, false];
        yield 'header' => ['zero', false, false];
        yield 'BOM' => ['false', true, true];
        yield 'lost bytes' => ['discard', false, true];
        yield 'flush' => ['flush', true, false];
        yield 'primary failure' => ['double', false, false];
        yield 'close' => ['close', false, true];
    }

    #[DataProvider('outputFailures')]
    public function testIncompleteFileNeverReachesStorage(string $fault, bool $queued, bool $combined): void
    {
        $this->settings()->csvIncludeBom = $fault === 'false';
        $export = $combined
            ? $this->exports->createCombinedExport(StubLargeExportDataSource::handle(), [1, 2], 'csv')
            : $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'csv');
        try {
            if ($fault === 'tail') {
                StubLargeExportDataSource::$sharedValues = [1204 => str_repeat('X', 8192)];
            }
            OutputFault::$mode = $fault;
            if ($queued) {
                (new GenerateExportJob(['exportId' => $export->id, 'combined' => $combined]))->execute($this->createMock(QueueInterface::class));
            } else {
                $this->exports->generateImmediateExport($export->id, $export->uid);
            }
        } finally {
            OutputFault::$mode = null;
            StubLargeExportDataSource::$sharedValues = [];
        }
        $export->refresh();
        self::assertTrue($export->isFailed());
        if ($fault === 'double') {
            self::assertSame('Primary flush failure.', $export->errorMessage);
        }
        self::assertLessThan(100, $export->progress);
        self::assertFalse($this->exports->fileExists($export));
        self::assertFileDoesNotExist($export->filePath);
        self::assertDirectoryDoesNotExist(\Craft::$app->getPath()->getTempPath() . '/report-manager-work-' . $export->uid);
        self::assertTrue($this->exports->deleteExport($export->id));
    }

    public function testShortWritesPreserveNativeRecordsAndJsonLayout(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'csv');
        $wide = str_repeat("é;\\'\n", 400000) . 'final';
        $csv = "\xEF\xBB\xBF\x27\x27\x27=X';B;B\n";
        $expected = $csv . "'" . str_replace("'", "''", $wide) . "';;end\\\n";
        $json = "[\n    {\n        \"A\": \"é�\\/\"\n    }\n]";
        try {
            OutputFault::$mode = 'short';
            foreach ([
                ['csv', ['=X', 'B', 'B'], [], $csv],
                ['csv', ['=X', 'B', 'B'], [[$wide, '', 'end\\']], $expected],
                ['json', ['A'], [], '[]'],
                ['json', ['A'], [["é\xFF/"]], $json],
            ] as [$format, $headers, $rows, $bytes]) {
                ExportStaging::run($export, static function(ExportStaging $stage) use ($format, $headers, $rows, $bytes): void {
                    $writer = new StreamedExportWriter($format, $headers, $stage, [
                        'includeBom' => true, 'delimiter' => ';', 'enclosure' => "'",
                    ]);
                    $writer->writeRows($rows);
                    $path = $writer->finish(count($rows));
                    self::assertSame(hash('sha256', $bytes), hash_file('sha256', $path));
                    if ($format === 'csv' && $rows) {
                        $stream = fopen($path, 'rb');
                        try {
                            fgets($stream);
                            self::assertSame($rows[0], fgetcsv($stream, null, ';', "'", ''));
                        } finally {
                            fclose($stream);
                        }
                    }
                });
            }
        } finally {
            OutputFault::$mode = null;
        }
    }

    public function testWorkbookPreservesTypedCellsAndLiteralText(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        $previous = ini_get('precision');
        try {
            ini_set('precision', '5');
            ExportStaging::run($export, static function(ExportStaging $stage): void {
                $row = ["\r\n\r اليابان 😀", '_x0041_', '_x005F_', '=1+1', '+971500000000', '001', '1e6',
                    '12345678901234567890', true, false, null, '', 123456.78, 1.23456789123456, 0, -1.25e-80,
                    str_repeat('😀', 16383) . 'a', str_repeat("\n", 253), ];
                $headers = array_map('strval', array_keys($row));
                $headers[0] = "=Header\r_x0041_";
                $writer = new StreamedExportWriter('xlsx', $headers, $stage, ['sheetTitle' => 'Survey/日本 😀']);
                $input = $row;
                $input[3] = new class() implements \Stringable {
                    public function __toString(): string
                    {
                        return '=1+1';
                    }
                };
                $writer->writeRows([$input]);
                $path = $writer->finish(1);
                self::assertSame([$headers, $row], iterator_to_array(WorkbookReader::rows($path, [2], count($row), ['Survey_日本 😀'])));
                self::assertSame($path, $writer->finish(1));
            });
        } finally {
            ini_set('precision', $previous);
        }
    }

    public function testUnrepresentableWorkbookCellsNeverReachPublication(): void
    {
        foreach ([PHP_INT_MAX, 0.1 + 0.2, 5e-324, INF, str_repeat('😀', 16384), str_repeat("\n", 254), '_x0041_x0042_'] as $value) {
            StubLargeExportDataSource::$sharedValues = [1 => $value];
            $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
            $this->exports->generateImmediateExport($export->id, $export->uid);
            $export->refresh();
            self::assertTrue($export->isFailed());
            self::assertMatchesRegularExpression('/^XLSX sheet 1 cell B3 cannot preserve (text|value)\.$/', $export->errorMessage);
            self::assertFileDoesNotExist($export->filePath);
        }
    }

    public function testWorkbookRequiresExactCountAndPrivateReservation(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        foreach (['missing', 'mode', 'link', 'History', '_x0041_', 'oversize'] as $case) {
            ExportStaging::run($export, static function(ExportStaging $stage) use ($case): void {
                try {
                    $title = $case === 'oversize' ? str_repeat('😀', 16) : $case;
                    $writer = new StreamedExportWriter('xlsx', ['ID'], $stage, ['sheetTitle' => $title]);
                    if ($case === 'mode') {
                        self::assertTrue(chmod($stage->directory . '/output', 0644));
                    } elseif ($case === 'link') {
                        self::assertTrue(link($stage->directory . '/output', $stage->directory . '/alias'));
                    }
                    $writer->finish($case === 'missing' ? 1 : 0);
                    self::fail('Unexpected workbook handoff.');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString(match ($case) {
                        'missing' => 'row count',
                        'link', 'mode' => 'Unsafe',
                        default => 'sheet 1 name',
                    }, $error->getMessage());
                }
            });
        }
    }

    public function testWorkbookCoversLastColumnAndRolloverWithoutRepeatingHeader(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        ExportStaging::run($export, static function(ExportStaging $stage): void {
            $row = range(1, 16384);
            $headers = array_map('strval', $row);
            $writer = new StreamedExportWriter('xlsx', $headers, $stage);
            $writer->writeRows([$row]);
            self::assertSame([$headers, $row], iterator_to_array(WorkbookReader::rows($writer->finish(1), [2], 16384)));
        });
        ExportStaging::run($export, static function(ExportStaging $stage): void {
            $writer = new StreamedExportWriter('xlsx', ['ID'], $stage, ['sheetTitle' => 'Sheet2']);
            for ($i = 1; $i <= 1048576; $i++) {
                $writer->writeRows([[$i]]);
            }
            $index = 0;
            foreach (WorkbookReader::rows($writer->finish(1048576), [1048576, 1], 1, ['Sheet2', 'Sheet3']) as $row) {
                if ($row !== [$index ?: 'ID']) {
                    self::fail("Unexpected rollover value at $index.");
                }
                $index++;
            }
            self::assertSame(1048577, $index);
        });
    }

    public function testMissingAcceptedRowPreventsHandoff(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'csv');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('row count');
        ExportStaging::run($export, static function(ExportStaging $stage): void {
            $writer = new StreamedExportWriter('csv', ['A'], $stage);
            try {
                $writer->writeRows([[1]]);
                $writer->finish(2);
            } finally {
                $writer->abort();
                $writer->abort();
            }
        });
    }

    public static function numericOutputs(): iterable
    {
        foreach (['csv', 'json'] as $format) {
            yield "$format immediate" => [$format, false, '14', '5'];
            yield "$format queued" => [$format, true, '5', '3'];
        }
    }

    #[DataProvider('numericOutputs')]
    public function testNativeNumbersSurviveStandardOutput(string $format, bool $queued, string $precision, string $serialization): void
    {
        $values = [1234567890123.45, 123456.78, 0.1 + 0.2, 1.0, -4.0, 0.0, -1.25e-80, 1.23e+100,
            PHP_FLOAT_MAX, PHP_FLOAT_MIN, 5e-324, 9007199254740991.0, PHP_INT_MAX, '001.00', '+1e5', '=2', ];
        $before = [ini_get('precision'), ini_get('serialize_precision'), setlocale(LC_NUMERIC, '0')];
        try {
            StubLargeExportDataSource::$sharedValues = $values;
            ini_set('precision', $precision);
            ini_set('serialize_precision', $serialization);
            setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'fr_FR.UTF-8', 'C');
            $export = $queued
                ? $this->exports->createCombinedExport(StubLargeExportDataSource::handle(), [1, 2], $format)
                : $this->exports->createExport(StubLargeExportDataSource::handle(), 1, $format);
            if ($queued) {
                (new GenerateExportJob(['exportId' => $export->id, 'combined' => true]))->execute($this->createMock(QueueInterface::class));
            } else {
                $this->exports->generateImmediateExport($export->id, $export->uid);
            }
            $export->refresh();
            self::assertTrue($export->isCompleted(), (string)$export->errorMessage);
            self::assertSame([$precision, $serialization], [ini_get('precision'), ini_get('serialize_precision')]);
            if ($format === 'json') {
                $actual = array_column(json_decode($this->exportContents($export), true, flags: JSON_THROW_ON_ERROR), 'Shared Value');
            } else {
                $actual = [];
                $stream = $this->openExportStream($export);
                try {
                    fgetcsv($stream, escape: '');
                    while (($row = fgetcsv($stream, escape: '')) !== false) {
                        $actual[] = $row[1 + (int)$queued];
                    }
                } finally {
                    fclose($stream);
                }
            }
            foreach ($queued ? [0, 1205] : [0] as $offset) {
                foreach ($values as $index => $value) {
                    $cell = $actual[$index + $offset];
                    if (is_float($value)) {
                        self::assertTrue($format === 'csv' ? is_numeric($cell) : !is_string($cell));
                        self::assertSame($value, (float)$cell);
                    } else {
                        self::assertSame($format === 'json' ? $value : match ($value) {
                            '+1e5', '=2' => "'" . $value,
                            default => (string)$value,
                        }, $cell);
                    }
                }
            }
        } finally {
            StubLargeExportDataSource::$sharedValues = [];
            ini_set('precision', $before[0]);
            ini_set('serialize_precision', $before[1]);
            setlocale(LC_NUMERIC, $before[2]);
        }
    }

    public static function objectCells(): iterable
    {
        yield 'decoded object' => ['plain', false];
        yield 'nested arrays and objects' => ['nested', false];
        yield 'array' => ['array', false];
        yield 'exact nested object' => ['exact', true];
        yield 'custom serialization' => ['callback', false];
    }

    #[DataProvider('objectCells')]
    public function testRestrictedJsonObjectPrecisionAndFreshRetry(string $shape, bool $safe): void
    {
        $previous = ini_get('serialize_precision');
        $callback = new class() implements \JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): mixed
            {
                $this->calls++;
                return (object)['amount' => 123456.78];
            }
        };
        $value = json_decode('{"amount":123456.78}', flags: JSON_THROW_ON_ERROR);
        $cell = match ($shape) {
            'nested' => [(object)['items' => [$value]]],
            'array' => (array)$value,
            'exact' => (object)['items' => [(object)['amount' => 12.5, 'id' => '001.00', 'text' => "é\xff"]]],
            'callback' => $callback,
            default => $value,
        };

        try {
            ini_set('serialize_precision', '5');
            StubLargeExportDataSource::$sharedValues = [$cell];
            foreach ([true, false] as $locked) {
                OutputFault::$mode = $locked ? 'locked' : null;
                $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'json');
                $this->exports->generateImmediateExport($export->id, $export->uid);
                $export->refresh();
                self::assertSame('5', ini_get('serialize_precision'));
                self::assertDirectoryDoesNotExist(\Craft::$app->getPath()->getTempPath() . '/report-manager-work-' . $export->uid);
                if ($locked && !$safe) {
                    self::assertTrue($export->isFailed());
                    self::assertFalse($this->exports->fileExists($export));
                    self::assertFileDoesNotExist($export->filePath);
                    self::assertSame(0, $callback->calls);
                } else {
                    self::assertTrue($export->isCompleted(), (string)$export->errorMessage);
                    $rows = json_decode($this->exportContents($export), flags: JSON_THROW_ON_ERROR);
                    $result = $rows[0]->{'Shared Value'};
                    if ($shape === 'exact') {
                        self::assertSame(['amount' => 12.5, 'id' => '001.00', 'text' => 'é�'], (array)$result->items[0]);
                    } else {
                        self::assertSame(123456.78, $shape === 'nested' ? $result[0]->items[0]->amount : $result->amount);
                    }
                    self::assertSame($shape === 'callback' ? 1 : 0, $callback->calls);
                }
                self::assertTrue($this->exports->deleteExport($export->id));
            }
        } finally {
            OutputFault::$mode = null;
            StubLargeExportDataSource::$sharedValues = [];
            ini_set('serialize_precision', $previous);
        }
    }

    public function testNonfiniteNumbersPreventCompletionAndRestoreSettings(): void
    {
        $previous = ini_get('serialize_precision');
        try {
            ini_set('serialize_precision', '5');
            foreach (['json', 'csv'] as $format) {
                foreach ([INF, -INF, NAN] as $value) {
                    StubLargeExportDataSource::$sharedValues = [1204 => $value];
                    $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, $format);
                    $this->exports->generateImmediateExport($export->id, $export->uid);
                    $export->refresh();
                    self::assertSame('5', ini_get('serialize_precision'));
                    self::assertTrue($export->isFailed());
                    self::assertFileDoesNotExist($export->filePath);
                }
            }
        } finally {
            StubLargeExportDataSource::$sharedValues = [];
            ini_set('serialize_precision', $previous);
        }
    }

    public function testQueueJobPublishesProgressWhileBatchesAreGenerated(): void
    {
        $this->settings()->maxExportBatchSize = 500;
        $export = $this->exports->createExport(
            StubLargeExportDataSource::handle(),
            StubLargeExportDataSource::PRIMARY_ENTITY_ID,
            'csv',
            ['fieldHandles' => ['id']],
        );
        $progressUpdates = [];
        $progressLabels = [];
        $queue = $this->createMock(QueueInterface::class);
        $queue->method('setProgress')
            ->willReturnCallback(static function(int $progress, ?string $label = null) use (
                &$progressUpdates,
                &$progressLabels,
            ): void {
                $progressUpdates[] = $progress;
                $progressLabels[] = $label;
            });

        $job = new GenerateExportJob(['exportId' => (int)$export->id]);
        $job->execute($queue);

        self::assertSame(10, $progressUpdates[0]);
        self::assertSame(100, $progressUpdates[array_key_last($progressUpdates)]);
        self::assertNotEmpty(array_filter(
            $progressUpdates,
            static fn(int $progress): bool => $progress > 10 && $progress < 100,
        ));
        self::assertContains('Processing', $progressLabels);
        self::assertSame($progressUpdates, array_values(array_unique($progressUpdates)));
    }

    private function assertGeneratedFile(ExportRecord $export, string $format, int $expectedRows): void
    {
        if ($format === 'csv') {
            $stream = $this->openExportStream($export);
            self::assertIsResource($stream);
            $rows = [];
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                $rows[] = $row;
            }
            fclose($stream);

            self::assertCount($expectedRows + 1, $rows);
            self::assertSame(['Identifier', 'Shared Value'], $rows[0]);
            self::assertSame("'=SUM(1,1)", $rows[1][1]);
            return;
        }

        if ($format === 'json') {
            $rows = json_decode($this->exportContents($export), true, flags: JSON_THROW_ON_ERROR);
            self::assertCount($expectedRows, $rows);
            self::assertSame(['Identifier', 'Shared Value'], array_keys($rows[0]));
            self::assertSame('=SUM(1,1)', $rows[0]['Shared Value']);
            return;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'report-manager-test-xlsx-');
        self::assertIsString($tempPath);
        file_put_contents($tempPath, $this->exportContents($export));
        $spreadsheet = IOFactory::load($tempPath);
        try {
            $sheet = $spreadsheet->getActiveSheet();
            self::assertSame($expectedRows + 1, $sheet->getHighestDataRow());
            self::assertSame('Shared Value', $sheet->getCell('B1')->getFormattedValue());
            self::assertSame('=SUM(1,1)', $sheet->getCell('B2')->getFormattedValue());
            self::assertSame(DataType::TYPE_INLINE, $sheet->getCell('B2')->getDataType());
        } finally {
            $spreadsheet->disconnectWorksheets();
            @unlink($tempPath);
        }
    }

    /** @return resource */
    private function openExportStream(ExportRecord $export)
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $this->exportContents($export));
        rewind($stream);

        return $stream;
    }

    private function exportContents(ExportRecord $export): string
    {
        $contents = $this->exports->getFileContent($export);
        self::assertNotNull($contents);

        return $contents;
    }
}
