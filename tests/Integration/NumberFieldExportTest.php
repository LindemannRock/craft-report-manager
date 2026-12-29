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
use lindemannrock\reportmanager\datasources\EntriesDataSource;
use lindemannrock\reportmanager\services\DataSourcesService;
use lindemannrock\reportmanager\tests\Support\ExportStepQueue;
use lindemannrock\reportmanager\tests\TestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @since 5.6.7
 */
final class NumberFieldExportTest extends TestCase
{
    public static function sources(): iterable
    {
        foreach (['entries', 'categories', 'formie'] as $source) {
            foreach (['14', '5'] as $precision) {
                yield "$source-$precision" => [$source, $precision];
            }
        }
    }

    #[DataProvider('sources')]
    public function testSavedDecimalsSurviveProjectionAndDelivery(string $handle, string $precision): void
    {
        $this->settings()->exportPath = $this->createTrackedTempDirectory('report-number-');
        $this->settings()->exportVolumeUid = '';
        $this->settings()->csvIncludeBom = false;
        $this->settings()->csvDelimiter = ',';
        $source = (new DataSourcesService())->getDataSource($handle);
        $id = (int)$source->getAvailableEntities()[0]['id'];
        $fields = $handle === 'formie' ? ['amount'] : ['largeAmount', 'smallAmount'];
        $expected = $handle === 'formie' ? ['123456.78'] : ['1234567890123.45', '123456.78'];
        $options = ['fieldHandles' => $fields, 'dateRange' => 'all', 'siteIds' => [Craft::$app->getSites()->getPrimarySite()->id]];
        $saved = Craft::$app->getQueue();
        $queue = new ExportStepQueue();
        $previous = ini_get('precision');
        try {
            Craft::$app->set('queue', $queue);
            ini_set('precision', $precision);
            $record = $source->getRecords($id, $options)[0];
            foreach ($fields as $index => $field) {
                self::assertSame($handle === 'formie' ? $expected[$index] : (float)$expected[$index], $record->getFieldValue($field));
            }
            $mapped = $source->exportToArray($id, $fields, $options)['rows'][0];
            $values = ['mapped' => $mapped];
            foreach (['csv', 'json', 'xlsx'] as $format) {
                foreach ([false, true] as $combined) {
                    foreach ([false, true] as $queued) {
                        $export = $combined
                            ? $this->exports->createCombinedExport($handle, [$id], $format, $options)
                            : $this->exports->createExport($handle, $id, $format, $options);
                        try {
                            if ($queued) {
                                self::assertTrue($this->exports->queueExportGeneration($export, $combined));
                                while ($queue->messages) {
                                    self::assertTrue($queue->runReserved(array_shift($queue->messages), 1));
                                }
                            } else {
                                $this->exports->generateImmediateExport($export->id, $export->uid);
                            }
                            $export->refresh();
                            self::assertTrue($export->isCompleted(), (string)$export->errorMessage);
                            $row = $this->firstRow($format, $export->filePath);
                            self::assertCount(count($expected) + (int)$combined, $row);
                            $values[$format . '-' . (int)$combined . '-' . (int)$queued] = array_slice($row, (int)$combined);
                        } finally {
                            $this->exports->deleteExport($export->id);
                        }
                    }
                }
            }
            self::assertSame(array_fill_keys(array_keys($values), $expected), $values);
        } finally {
            ini_set('precision', $previous);
            Craft::$app->set('queue', $saved);
        }
    }

    public function testRecursiveProjectionPreservesSuppliedTextAndDates(): void
    {
        $format = new \ReflectionMethod(EntriesDataSource::class, 'formatExportValue');
        self::assertSame('1234567890123.45, 001.00, , 2026-01-02 03:04:05', $format->invoke(new EntriesDataSource(), [
            [1234567890123.45, '001.00'], null, new \DateTimeImmutable('2026-01-02 03:04:05'),
        ]));
    }

    private function firstRow(string $format, string $path): array
    {
        if ($format === 'json') {
            return array_values(json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)[0]);
        }
        if ($format === 'csv') {
            return str_getcsv(file($path, FILE_IGNORE_NEW_LINES)[1], ',', '"', '');
        }
        $book = IOFactory::load($path);
        try {
            return $book->getActiveSheet()->toArray(null, false, false)[1];
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
