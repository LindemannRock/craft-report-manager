<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\export;

use lindemannrock\base\export\StreamingXlsxWriter;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\reportmanager\storage\ExportStaging;

/**
 * Disk-backed writer for bounded standard exports.
 *
 * Rows are written as they are produced so CSV, JSON, and XLSX generation do
 * not retain the complete export in PHP memory.
 *
 * @internal
 * @since 5.5.2
 */
final class StreamedExportWriter
{
    /** @var resource|null */
    private $stream = null;

    /** @var resource|null */
    private $record = null;

    private int $expectedBytes = 0;
    private int $serializedRows = 0;

    private ?StreamingXlsxWriter $xlsxWriter = null;

    /** @var string[] */
    private array $headers;

    private array $reservation = [];

    private string $tempPath;

    private bool $firstJsonRow = true;

    private bool $finished = false;

    /**
     * @param string[] $headers Export column labels
     * @param array{delimiter?: string, enclosure?: string, includeBom?: bool, sheetTitle?: string} $options
     */
    public function __construct(
        private readonly string $format,
        array $headers,
        private readonly ExportStaging $stage,
        private readonly array $options = [],
    ) {
        $this->headers = array_values(array_map('strval', $headers));
        $this->tempPath = $stage->allocate();

        try {
            match ($this->format) {
                'csv' => $this->openCsv(),
                'json' => $this->openJson(),
                'xlsx' => $this->openXlsx(),
                default => throw new \InvalidArgumentException("Unsupported export format: {$this->format}"),
            };
        } catch (\Throwable $e) {
            $this->abort();
            throw $e;
        }
    }

    public function __destruct()
    {
        $this->abort();
    }

    /**
     * Append one bounded group of rows.
     *
     * @param array<int, array<int, mixed>> $rows
     */
    public function writeRows(array $rows): void
    {
        foreach ($rows as $row) {
            match ($this->format) {
                'csv' => $this->writeCsvRow($row),
                'json' => $this->writeJsonRow($row),
                'xlsx' => $this->writeXlsxRow($row),
                default => throw new \LogicException("Unsupported export format: {$this->format}"),
            };
            $this->serializedRows++;
        }
    }

    /**
     * Finalize the output and return its temporary path.
     */
    public function finish(int $expectedRows): string
    {
        if ($this->serializedRows !== $expectedRows) {
            throw new \RuntimeException('Export row count does not match the accepted rows.');
        }

        if ($this->finished) {
            return $this->tempPath;
        }

        match ($this->format) {
            'csv' => $this->closeStream(),
            'json' => $this->closeJson(),
            'xlsx' => $this->closeXlsx(),
            default => throw new \LogicException("Unsupported export format: {$this->format}"),
        };

        $this->stage->verify($this->tempPath);
        clearstatcache(true, $this->tempPath);
        if (filesize($this->tempPath) !== $this->expectedBytes) {
            throw new \RuntimeException('Temporary export file length does not match the serialized data.');
        }
        $this->finished = true;

        return $this->tempPath;
    }

    /**
     * Release handles before the attempt removes output and writer scratch.
     */
    public function abort(): void
    {
        if ($this->finished) {
            return;
        }

        if ($this->xlsxWriter !== null) {
            try {
                $this->xlsxWriter->abort();
            } catch (\Throwable) {
                // The original generation exception is more useful.
            }
            $this->xlsxWriter = null;
        }

        foreach ([$this->record, $this->stream] as $handle) {
            if (is_resource($handle)) {
                try {
                    fclose($handle);
                } catch (\Throwable) {
                    // Preserve the original failure and still release the other handle.
                }
            }
        }
        $this->record = $this->stream = null;
    }

    private function openCsv(): void
    {
        $this->stream = $this->openFileStream();
        // Never spill the encoder to disk. A short native write can look successful.
        $this->record = fopen('php://memory', 'w+b');
        if ($this->record === false) {
            throw new \RuntimeException('Unable to open the CSV record buffer.');
        }

        if ($this->options['includeBom'] ?? false) {
            $this->writeBytes("\xEF\xBB\xBF");
        }

        $this->writeCsvRow($this->headers);
    }

    private function openJson(): void
    {
        $this->stream = $this->openFileStream();
        $this->writeBytes('[');
    }

    private function openXlsx(): void
    {
        $this->reservation = $this->identity($this->tempPath, 0);
        $this->xlsxWriter = new StreamingXlsxWriter($this->stage->directory);
        $this->xlsxWriter->beginSheet(
            $this->sanitizeSheetTitle((string)($this->options['sheetTitle'] ?? 'Export')),
            $this->headers,
            filter: false,
            rollover: true,
        );
    }

    /** @return array{int, int} Device and inode inside this private attempt. */
    private function identity(string $path, int $bytes): array
    {
        clearstatcache(true);
        $stat = lstat($path);
        if (!$stat || dirname($path) !== $this->stage->directory || realpath($path) !== $path
            || ($stat['mode'] & 0177777) !== 0100600 || $stat['nlink'] !== 1 || !$stat['ino']
            || $stat['uid'] !== fileowner($this->stage->directory) || $stat['size'] !== $bytes) {
            throw new \RuntimeException('Unsafe XLSX file.');
        }
        return [$stat['dev'], $stat['ino']];
    }

    /** @return resource */
    private function openFileStream()
    {
        $stream = fopen($this->tempPath, 'wb');

        if ($stream === false) {
            throw new \RuntimeException('Unable to open the temporary export file.');
        }

        return $stream;
    }

    /** @param array<int, mixed> $row */
    private function writeCsvRow(array $row): void
    {
        $values = [];
        foreach ($row as $value) {
            if (is_float($value)) {
                if (!is_finite($value)) {
                    throw new \RuntimeException('Cannot export a nonfinite CSV number.');
                }
                // Guard authored strings only. A native negative exponent is numeric.
                $values[] = sprintf('%.*H', -1, $value);
            } else {
                $values[] = ExportHelper::isDangerousValue($value) ? "'" . $value : $value;
            }
        }

        $length = fputcsv($this->record, $values, $this->options['delimiter'] ?? ',', $this->options['enclosure'] ?? '"', '');
        if (!$length || !rewind($this->record)) {
            throw new \RuntimeException('Unable to encode a CSV export row.');
        }
        $bytes = stream_get_contents($this->record);
        if ($bytes === false || strlen($bytes) !== $length || !str_ends_with($bytes, "\n")
            || !ftruncate($this->record, 0) || !rewind($this->record)) {
            throw new \RuntimeException('Incomplete CSV export row.');
        }
        $this->writeBytes($bytes);
    }

    /** @param array<int, mixed> $row */
    private function writeJsonRow(array $row): void
    {
        $jsonRow = [];

        foreach ($this->headers as $index => $header) {
            $jsonRow[$header] = $row[$index] ?? null;
        }

        $encoded = $this->encodeJsonRow($jsonRow);
        if (!$this->firstJsonRow) {
            $this->writeBytes(',');
        }

        $this->writeBytes("\n    " . str_replace("\n", "\n    ", $encoded));
        $this->firstJsonRow = false;
    }

    private function encodeJsonRow(array $jsonRow): string
    {
        $previous = ini_get('serialize_precision');
        try {
            if ($previous !== '-1' && function_exists('ini_set')) {
                ini_set('serialize_precision', '-1');
            }
            // Shortest round-trip mode or at least 17 significant digits can
            // represent every finite double. Check restricted hosts before encoding.
            $precision = (int)ini_get('serialize_precision');
            if ($precision !== -1 && $precision < 17) {
                $this->checkJsonPrecision($jsonRow);
            }
            $encoded = json_encode(
                $jsonRow,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            );
            if ($encoded === false) {
                throw new \RuntimeException('Unable to encode an export row as JSON: ' . json_last_error_msg());
            }
        } finally {
            if (ini_get('serialize_precision') !== $previous) {
                ini_set('serialize_precision', $previous);
            }
        }
        if (ini_get('serialize_precision') !== $previous) {
            throw new \RuntimeException('Cannot restore export JSON precision.');
        }

        return $encoded;
    }

    private function checkJsonPrecision(mixed $value, int $depth = 0): void
    {
        if (is_object($value)) {
            // Only plain objects expose their JSON contents without executing
            // user code. Never invoke a serializer to predict a second call.
            if ($value::class !== \stdClass::class) {
                throw new \RuntimeException('Cannot verify export JSON object precision.');
            }
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            // Bound recursive inputs by the native encoder's depth limit.
            if ($depth >= 512) {
                throw new \RuntimeException('Maximum export JSON depth exceeded.');
            }
            foreach ($value as $item) {
                $this->checkJsonPrecision($item, $depth + 1);
            }
        } elseif (is_float($value) && (float)json_encode($value, JSON_THROW_ON_ERROR) !== $value) {
            throw new \RuntimeException('Cannot preserve export JSON precision.');
        }
    }

    /** @param array<int, mixed> $row */
    private function writeXlsxRow(array $row): void
    {
        if ($this->xlsxWriter === null) {
            throw new \RuntimeException('XLSX export writer is not open.');
        }

        $values = array_values($row);
        foreach ($values as $index => $value) {
            if ($value instanceof \Stringable) {
                $values[$index] = (string)$value;
            }
        }
        $this->xlsxWriter->row($values);
    }

    private function closeJson(): void
    {
        $this->writeBytes($this->firstJsonRow ? ']' : "\n]");
        $this->closeStream();
    }

    private function closeXlsx(): void
    {
        if ($this->xlsxWriter === null) {
            throw new \RuntimeException('XLSX export writer is not open.');
        }

        $this->xlsxWriter->endSheet();
        $result = $this->xlsxWriter->finish();
        $this->xlsxWriter = null;
        // Only the first physical sheet has a header.
        $remaining = $this->serializedRows + 1;
        foreach ($result['sheets'] as $sheet) {
            if ($remaining <= 0 || $sheet['rows'] !== min(1048576, $remaining)
                || $sheet['columns'] !== count($this->headers)) {
                throw new \RuntimeException('Unexpected XLSX dimensions.');
            }
            $remaining -= $sheet['rows'];
        }
        $path = $result['path'];
        $this->expectedBytes = $result['bytes'];
        // Adopt only the verified file over our original empty reservation.
        $identity = $this->identity($path, $this->expectedBytes);
        $this->stage->verify($this->tempPath);
        if ($remaining !== 0 || $this->expectedBytes <= 0
            || $this->reservation !== $this->identity($this->tempPath, 0)
            || !rename($path, $this->tempPath)
            || $identity !== $this->identity($this->tempPath, $this->expectedBytes)
            || hash_file('sha256', $this->tempPath) !== $result['sha256']) {
            throw new \RuntimeException('Cannot adopt verified XLSX output.');
        }
    }

    private function closeStream(): void
    {
        if (is_resource($this->record) && !fclose($this->record)) {
            throw new \RuntimeException('Unable to close the CSV record buffer.');
        }
        $this->record = null;
        if (!is_resource($this->stream) || !fflush($this->stream)) {
            throw new \RuntimeException('Unable to flush the temporary export file.');
        }
        if (!fclose($this->stream)) {
            throw new \RuntimeException('Unable to close the temporary export file.');
        }
        $this->stream = null;
    }

    private function writeBytes(string $bytes): void
    {
        if (!is_resource($this->stream)) {
            throw new \RuntimeException('Export stream is not open.');
        }
        $length = strlen($bytes);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($this->stream, substr($bytes, $offset, 65536));
            if ($written === false || $written <= 0) {
                throw new \RuntimeException('Unable to write to the temporary export file.');
            }
            $offset += $written;
        }
        $this->expectedBytes += $length;
    }

    private function sanitizeSheetTitle(string $title): string
    {
        $title = preg_replace('/[\\\\\/\*\?\[\]\:]/', '_', $title) ?: 'Export';
        $title = trim($title) !== '' ? trim($title) : 'Export';

        return mb_substr($title, 0, 31);
    }
}
