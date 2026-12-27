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
use lindemannrock\reportmanager\export\XlsxRows;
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
                $writer = new StreamedExportWriter('xlsx', $headers, $stage, ['sheetTitle' => 'Survey_日本 😀']);
                $input = $row;
                $literal = new class() implements \Stringable {
                    public int $calls = 0;

                    public function __toString(): string
                    {
                        $this->calls++;
                        return '=1+1';
                    }
                };
                $owned = $literal;
                $input[3] = &$owned;
                $writer->writeRows([$input]);
                $path = $writer->finish(1);
                self::assertSame($literal, $owned);
                self::assertSame(1, $literal->calls);
                self::assertSame([$headers, $row], iterator_to_array(WorkbookReader::rows($path, [2], count($row), ['Survey_日本 😀'])));
                self::assertSame($path, $writer->finish(1));
            });
        } finally {
            ini_set('precision', $previous);
        }
    }

    public static function referencedAnswers(): iterable
    {
        yield 'oversized' => [str_repeat('a', 32768), false, 2];
        yield 'numeric' => [123456.78, false, 0];
        yield 'two numeric fields' => [123456.78, true, 0];
        yield 'maximum integer' => [PHP_INT_MAX, true, 1];
        yield 'minimum integer' => [PHP_INT_MIN, true, 1];
        yield 'float precision' => [0.1 + 0.2, true, 1];
        yield 'literal reference' => ['[Details S1 R1 F2]', true, 1];
        yield 'escape overlap' => ['_x0041_x0042_', true, 2];
    }

    #[DataProvider('referencedAnswers')]
    public function testSharedSourceCellsRetainEveryValueAcrossBatches(string|int|float $answer, bool $repeat, int $parts): void
    {
        $owned = $answer;
        $fields = $repeat ? ['id', 'shared', 'primary'] : ['id', 'shared'];
        $headers = $repeat ? ['Identifier', 'Shared Value', 'Primary Value'] : ['Identifier', 'Shared Value'];
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx', ['fieldHandles' => $fields]);
        try {
            StubLargeExportDataSource::$referencedFields['shared'] = &$owned;
            if ($repeat) {
                StubLargeExportDataSource::$referencedFields['primary'] = &$owned;
            }
            $this->exports->generateImmediateExport($export->id, $export->uid);
            $export->refresh();
            self::assertTrue($export->isCompleted(), (string)$export->errorMessage);
            self::assertSame(1205, (int)$export->recordCount);
            self::assertSame([0, 1000], array_column(StubLargeExportDataSource::$exportRequests, 'offset'));
            $counts = [1206];
            $widths = [count($headers)];
            $titles = ['Primary Dataset'];
            $copies = count($headers) - 1;
            if ($parts) {
                $counts[] = 1 + 1205 * $copies * $parts;
                $widths[] = 8;
                $titles[] = 'Details';
            }
            $exact = match ($answer) {
                PHP_INT_MAX => '9223372036854775807',
                PHP_INT_MIN => '-9223372036854775808',
                0.1 + 0.2 => '0.30000000000000004',
                default => $answer,
            };
            $kind = is_string($answer) ? 'Text' : 'Exact number as text (sorts as text, excluded from SUM)';
            $joined = '';
            foreach (WorkbookReader::rows($export->filePath, $counts, $widths, $titles) as $index => $row) {
                if ($index === 0) {
                    self::assertSame($headers, $row);
                } elseif ($index <= 1205) {
                    $expected = [$index];
                    for ($field = 2; $field <= count($headers); $field++) {
                        $expected[] = is_string($answer) ? "[Details S1 R$index F$field]" : $exact;
                    }
                    if ($row !== $expected) {
                        self::fail("Wrong main values or types at record $index.");
                    }
                } elseif ($index === 1206) {
                    self::assertSame(['Source', 'Record', 'F#', 'Sheet#!A1', 'Type', 'i', 'n', 'Details'], $row);
                } else {
                    $offset = $index - 1207;
                    $cell = intdiv($offset, $parts);
                    $record = intdiv($cell, $copies) + 1;
                    $field = 2 + $cell % $copies;
                    $address = '1!' . chr(64 + $field) . ($record + 1);
                    $part = 1 + $offset % $parts;
                    if (array_slice($row, 0, 7) !== ['S1', "R$record", "F$field", $address, $kind, $part, $parts] || !is_string($row[7])) {
                        self::fail("Wrong Details identity or type at $address part $part.");
                    }
                    $joined .= $row[7];
                    if ($part === $parts) {
                        if ($joined !== $exact) {
                            self::fail("Wrong reconstructed answer at $address (" . strlen($joined) . ' bytes).');
                        }
                        $joined = '';
                    }
                }
            }
            self::assertTrue($owned === $answer, 'The producer-owned value changed.');
        } finally {
            StubLargeExportDataSource::reset();
            self::assertTrue($this->exports->deleteExport($export->id));
        }
    }

    public function testScratchEncodingLeavesReferencedFloatsUntouched(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        try {
            ExportStaging::run($export, static function(ExportStaging $stage): void {
                $rows = new XlsxRows($stage, ['First', 'Second']);
                $number = 123456.78;
                $row = [&$number, &$number];
                $rows->append($row);
                self::assertSame(123456.78, $number);
                self::assertSame([123456.78, 123456.78], $row);
            });
        } finally {
            self::assertTrue($this->exports->deleteExport($export->id));
        }
    }

    public function testUnrepresentableWorkbookCellsNeverReachPublication(): void
    {
        foreach ([INF, -INF, NAN, "a\0b", "\xFF", ['unsupported']] as $value) {
            StubLargeExportDataSource::$sharedValues = [1 => $value];
            $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
            $this->exports->generateImmediateExport($export->id, $export->uid);
            $export->refresh();
            self::assertTrue($export->isFailed());
            self::assertMatchesRegularExpression('/^XLSX sheet 1 cell B3 cannot preserve (text|value)\.$/', $export->errorMessage);
            self::assertFileDoesNotExist($export->filePath);
        }
    }

    public function testDetailsPreserveHeadersEscapesAndReservedReferences(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        ExportStaging::run($export, static function(ExportStaging $stage): void {
            $header = str_repeat('😀', 16384);
            $literal = '[Details 2 S1 R1 F1]';
            $text = "=1\r\n \t_x0041_X0042_x0043_😀" . str_repeat("\n", 507) . " \r";
            $writer = new StreamedExportWriter('xlsx', [$header, 'Answer'], $stage, ['sheetTitle' => 'dEtAiLs']);
            $writer->writeRows([[$text, $literal]]);
            $rows = iterator_to_array(WorkbookReader::rows($writer->finish(1), [2, 10], [2, 8], ['dEtAiLs', 'Details 2']));
            self::assertSame(['[Details 2 S0 R0 F1]', 'Answer'], array_shift($rows));
            self::assertSame([$literal, '[Details 2 S1 R1 F2]'], array_shift($rows));
            self::assertSame(['Source', 'Record', 'F#', 'Sheet#!A1', 'Type', 'i', 'n', 'Details'], array_shift($rows));
            foreach ([
                ['S0', 'R0', 'F1', '1!A1', 'Header', 3, $header],
                ['S1', 'R1', 'F1', '1!A2', 'Text', 5, $text],
                ['S1', 'R1', 'F2', '1!B2', 'Text', 1, $literal],
            ] as [$source, $record, $field, $address, $type, $count, $expected]) {
                $value = '';
                for ($part = 1; $part <= $count; $part++) {
                    $detail = array_shift($rows);
                    self::assertSame([$source, $record, $field, $address, $type, $part, $count], array_slice($detail, 0, 7));
                    self::assertIsString($detail[7]);
                    $value .= $detail[7];
                }
                self::assertSame($expected, $value);
            }
            self::assertSame([], $rows);
        });
    }

    public function testIncompatibleTitlesRetainOriginalText(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        foreach (['History', 'HISTORY', 'A/B', "'Name", "Name'", ' A ', '_x0041_', str_repeat('😀', 16), ''] as $title) {
            ExportStaging::run($export, static function(ExportStaging $stage) use ($title): void {
                $writer = new StreamedExportWriter('xlsx', ['ID'], $stage, ['sheetTitle' => $title]);
                $writer->writeRows([[$title]]);
                $rows = iterator_to_array(WorkbookReader::rows($writer->finish(1), [2, 2], [1, 8], ['Export', 'Details']));
                self::assertSame([['ID'], [$title]], array_slice($rows, 0, 2));
                self::assertSame(['S0', 'R0', 'F0', '1!', 'Title', 1, 1, $title], $rows[3]);
            });
        }
    }

    public function testExactNumberDisclosureAndAdaptiveWidths(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        ExportStaging::run($export, static function(ExportStaging $stage): void {
            $headers = ['Short', 'Longer header', 'Float', 'Large', 'Small', 'Identifier'];
            $writer = new StreamedExportWriter('xlsx', $headers, $stage, ['sheetTitle' => "O'Brien 😀"]);
            $values = [true, 1.25, 0.1 + 0.2, PHP_INT_MAX, 5e-324, (string)PHP_INT_MAX];
            $tail = [null, false, '001', '=1', -1, str_repeat('日', 65)];
            $writer->writeRows([$values, $tail]);
            $path = $writer->finish(2);
            $rows = iterator_to_array(WorkbookReader::rows($path, [3, 4], [6, 8], ["O'Brien 😀", 'Details']));
            $texts = ['0.30000000000000004', '9223372036854775807', '5.0E-324'];
            self::assertSame([$headers, [true, 1.25, ...$texts, (string)PHP_INT_MAX], $tail], array_slice($rows, 0, 3));
            foreach ($texts as $i => $text) {
                self::assertSame(['S1', 'R1', 'F' . ($i + 3), '1!' . chr(67 + $i) . '2',
                    'Exact number as text (sorts as text, excluded from SUM)', 1, 1, $text, ], $rows[4 + $i]);
            }
            $sheet = simplexml_load_file("zip://$path#xl/worksheets/sheet1.xml");
            $widths = [];
            foreach ($sheet->cols->col as $column) {
                $widths[] = (int)$column['width'];
            }
            self::assertSame([10, 15, 21, 21, 10, 60], $widths);
            self::assertSame('frozen', (string)$sheet->sheetViews->sheetView->pane['state']);
            self::assertSame('1', (string)$sheet->sheetData->row[0]->c[0]['s']);
            self::assertSame('0', (string)$sheet->sheetData->row[1]->c[0]['s']);
            self::assertStringContainsString('wrapText="1"', file_get_contents("zip://$path#xl/styles.xml"));
        });
        ExportStaging::run($export, static function(ExportStaging $stage): void {
            $writer = new StreamedExportWriter('xlsx', ['Total'], $stage, ['requireNumbers' => true]);
            try {
                $writer->writeRows([[PHP_INT_MAX]]);
                self::fail('Required arithmetic lost.');
            } catch (\RuntimeException $error) {
                self::assertSame('XLSX sheet 1 cell A2 cannot preserve value.', $error->getMessage());
            }
        });
    }

    public function testPrivateRowDamageStopsHandoff(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        foreach (['replace', 'short', 'append', 'details', 'mode', 'discard'] as $fault) {
            ExportStaging::run($export, static function(ExportStaging $stage) use ($fault): void {
                $writer = new StreamedExportWriter('xlsx', ['Value'], $stage);
                $main = glob($stage->directory . '/*.rows')[0];
                self::assertSame(0600, fileperms($main) & 0777);
                try {
                    OutputFault::$mode = $fault === 'discard' ? 'discard' : null;
                    $writer->writeRows([['one'], ["_x0041_x0042_"]]);
                    $detail = array_values(array_diff(glob($stage->directory . '/*.rows'), [$main]))[0];
                    self::assertSame(0600, fileperms($detail) & 0777);
                    match ($fault) {
                        'replace' => file_put_contents($main, str_replace('one', 'two', file_get_contents($main))),
                        'short' => file_put_contents($main, ''),
                        'append' => file_put_contents($main, "[]\n", FILE_APPEND),
                        'details' => file_put_contents($detail, str_replace('0042', '0043', file_get_contents($detail))),
                        'mode' => chmod($main, 0644),
                        default => null,
                    };
                    $writer->finish(2);
                    self::fail('Corrupted rows accepted.');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('scratch', $error->getMessage());
                    self::assertSame(0, filesize($stage->directory . '/output'));
                } finally {
                    OutputFault::$mode = null;
                }
            });
        }
    }

    public function testWorkbookRequiresExactCountAndPrivateReservation(): void
    {
        $export = $this->exports->createExport(StubLargeExportDataSource::handle(), 1, 'xlsx');
        foreach (['missing', 'mode', 'link'] as $case) {
            ExportStaging::run($export, static function(ExportStaging $stage) use ($case): void {
                try {
                    $title = $case;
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
                $writer->writeRows([[$i === 1048576 ? PHP_INT_MAX : $i]]);
            }
            $index = 0;
            foreach (WorkbookReader::rows($writer->finish(1048576), [1048576, 1, 2], [1, 1, 8], ['Sheet2', 'Sheet3', 'Details']) as $row) {
                $expected = match ($index) {
                    1048576 => [(string)PHP_INT_MAX],
                    1048577 => ['Source', 'Record', 'F#', 'Sheet#!A1', 'Type', 'i', 'n', 'Details'],
                    1048578 => ['S1', 'R1048576', 'F1', '2!A1', 'Exact number as text (sorts as text, excluded from SUM)', 1, 1, (string)PHP_INT_MAX],
                    default => [$index ?: 'ID'],
                };
                if ($row !== $expected) {
                    self::fail("Unexpected rollover value at $index.");
                }
                $index++;
            }
            self::assertSame(1048579, $index);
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
