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
use lindemannrock\reportmanager\records\ExportRecord;
use lindemannrock\reportmanager\tests\Stubs\StubQueuedExportProvider as Provider;
use lindemannrock\reportmanager\tests\Support\ExportStepQueue;
use lindemannrock\reportmanager\tests\TestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * @since 5.7.0
 */
final class ProviderPayloadPrecisionTest extends TestCase
{
    public static function formats(): iterable
    {
        foreach (['csv', 'json', 'xlsx', 'zip'] as $format) {
            yield $format => [$format, '5'];
        }
        yield 'default' => ['json', '-1'];
        yield 'existing' => ['json', '5', true];
    }

    #[DataProvider('formats')]
    public function testNormalizedInputsReachIndependentWorker(string $format, string $precision, bool $existing = false): void
    {
        $this->settings()->exportPath = $this->createTrackedTempDirectory('report-provider-');
        $this->settings()->exportVolumeUid = '';
        $saved = Craft::$app->getQueue();
        $queue = new ExportStepQueue();
        $previous = ini_get('serialize_precision');
        $payload = ['values' => [123456.78, ['00123', '1e6', '123456.7800', 1.23456789123456, 42, false, null]]];
        $provider = $this->installStubProviderService();
        try {
            Craft::$app->set('queue', $queue);
            ini_set('serialize_precision', $precision);
            $export = $this->exports->createQueuedExport(Provider::handle(), $format, $payload, ['metadata' => ['label' => '001']]);
            self::assertSame($precision, ini_get('serialize_precision'));
            $expected = $provider->normalizePayload($payload);
            if ($existing) {
                $export->payload = '{"values":[1.2346e+5]}';
                $export->save(false, ['payload']);
                $expected = ['values' => [123460.0]];
            }
            $fresh = ExportRecord::findOne($export->id);
            self::assertTrue($fresh->isPending());
            self::assertSame('001', $fresh->getMetadataArray()['label']);
            self::assertTrue($this->exports->queueExportGeneration($fresh));
            $worker = new Process([PHP_BINARY, '-d', 'precision=14', '-d', 'serialize_precision=-1', dirname(__DIR__) . '/Fixtures/Project/provider-worker.php']);
            $worker->setInput(array_shift($queue->messages));
            $calls = json_decode($worker->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $export->refresh();
            self::assertTrue($export->isCompleted(), (string)$export->errorMessage);
            self::assertSame($fresh->payload, $export->payload);
            if (in_array($format, ['csv', 'json'], true)) {
                self::assertSame(['Check amount'], $export->getWarningsArray());
            }
            self::assertSame([$expected, [$expected], $expected['values'][0]], [
                $fresh->getPayloadArray(), $calls, $this->amount($export),
            ]);
        } finally {
            ini_set('serialize_precision', $previous);
            Craft::$app->set('queue', $saved);
            if (isset($export)) {
                $this->exports->deleteExport($export->id);
            }
        }
    }

    public function testNestedPayloadEncodingRestoresBothSettings(): void
    {
        $precision = ini_get('precision');
        $serialization = ini_get('serialize_precision');
        try {
            ini_set('precision', '6');
            ini_set('serialize_precision', '5');
            $nested = new class() implements \JsonSerializable {
                public function jsonSerialize(): array
                {
                    $inner = new ExportRecord();
                    $inner->setPayloadArray([123456.78]);
                    return $inner->getPayloadArray();
                }
            };
            $outer = new ExportRecord();
            $outer->setPayloadArray([$nested, 1.23456789123456]);
            self::assertSame([[123456.78], 1.23456789123456], $outer->getPayloadArray());
            self::assertSame(['6', '5'], [ini_get('precision'), ini_get('serialize_precision')]);
            $outer->setMetadataArray([123456.78]);
            $outer->setWarningsArray(['123456.7800']);
            self::assertSame(\craft\helpers\Json::encode([123456.78]), $outer->metadata);
            self::assertSame(['123456.7800'], $outer->getWarningsArray());
        } finally {
            ini_set('precision', $precision);
            ini_set('serialize_precision', $serialization);
        }
    }

    public function testUnsafePayloadFailsBeforeAdmission(): void
    {
        $this->installStubProviderService();
        $previous = ini_get('serialize_precision');
        $before = ExportRecord::find()->where(['providerHandle' => Provider::handle()])->count();
        try {
            ini_set('serialize_precision', '5');
            $this->exports->createQueuedExport(Provider::handle(), 'json', ['values' => [INF]]);
            self::fail('Non-finite input must fail.');
        } catch (\yii\base\InvalidArgumentException) {
            self::assertSame('5', ini_get('serialize_precision'));
            self::assertSame($before, ExportRecord::find()->where(['providerHandle' => Provider::handle()])->count());
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    private function amount(ExportRecord $export): float
    {
        $path = $export->filePath;
        if ($export->format === 'zip') {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path));
            try {
                return (float)$zip->getFromName('amount.txt');
            } finally {
                $zip->close();
            }
        }
        if ($export->format === 'xlsx') {
            $book = IOFactory::load($path);
            try {
                return (float)$book->getActiveSheet()->getCell('A2')->getValue();
            } finally {
                $book->disconnectWorksheets();
            }
        }
        if ($export->format === 'csv') {
            return (float)str_getcsv(file($path)[1], ',', '"', '')[0];
        }
        return (float)json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)[0]['Amount'];
    }
}
