<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\export;

use Craft;
use lindemannrock\base\export\ExcelNumber;
use lindemannrock\base\export\StreamingXlsxWriter;
use lindemannrock\reportmanager\storage\ExportStaging;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Standard reports contain values, never formulas or required calculations.
 *
 * @internal
 * @since 5.7.0
 */
final class XlsxProjection
{
    private const ROWS = 1048576;
    private const OVERLAP = '_[xX][0-9a-fA-F]{4}_[xX][0-9a-fA-F]{4}_';
    private const NUMBER = 'Exact number as text (sorts as text, excluded from SUM)';
    private XlsxRows $main;
    private ?XlsxRows $details = null;
    private int $detailCount = 0;
    private int $columns;
    private string $detailName;

    public function __construct(
        private readonly ExportStaging $stage,
        array $headers,
        private string $title,
        private readonly bool $requireNumbers = false,
    ) {
        $this->columns = count($headers);
        if (!$this->columns || $this->columns > 16384) {
            throw new \RuntimeException('Invalid XLSX header dimensions.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', $title) !== 0) {
            throw new \RuntimeException('Cannot preserve XLSX sheet 1 title.');
        }
        $key = mb_convert_case($title, MB_CASE_FOLD, 'UTF-8');
        $this->detailName = $key === 'details' ? 'Details 2' : 'Details';
        if ($key === '' || $key === 'history' || trim($title, " '") !== $title
            || strpbrk($title, '\\/?*[]:') !== false
            || preg_match('/[\x00-\x1F\x{FFFE}\x{FFFF}]|_[xX][0-9a-fA-F]{4}_/u', $title) !== 0
            || strlen(mb_convert_encoding($title, 'UTF-16LE', 'UTF-8')) > 62) {
            $this->title = 'Export';
            $this->detail('Title', 0, 0, 0, $title);
        }
        $this->main = new XlsxRows($stage, $this->project($headers, 0, 0));
    }

    public function append(array $row, int $source, int $record): void
    {
        if (count($row) !== $this->columns) {
            throw new \RuntimeException('Unexpected XLSX row width.');
        }
        $this->main->append($this->project(array_values($row), $source, $record));
    }

    private function project(array $row, int $source, int $record): array
    {
        // PHP array copies retain references. Replace only local values so a
        // producer can share a cell across columns, records and batches.
        $cells = [];
        foreach ($row as $i => $value) {
            if ($value instanceof \Stringable) {
                $value = (string)$value;
            }
            if (is_string($value)) {
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', $value) !== 0) {
                    $this->reject($record, $i, 'text');
                }
                if (substr_count($value, "\n") > 253 || preg_match('/' . self::OVERLAP . '/', $value) !== 0
                    || strlen($value) > 98301
                    || (strlen($value) > 32767 && strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) > 65534)
                    || preg_match('/^\[Details(?: 2)? S\d+ R\d+ F\d+\]$/D', $value)) {
                    $this->detail($record ? 'Text' : 'Header', $source, $record, $i + 1, $value);
                    $value = "[$this->detailName S$source R$record F" . ($i + 1) . ']';
                }
            } elseif (is_int($value) || is_float($value)) {
                if (ExcelNumber::token($value) === null) {
                    if ($this->requireNumbers || !is_finite($value)) {
                        $this->reject($record, $i, 'value');
                    }
                    $value = is_int($value) ? (string)$value : sprintf('%.*H', -1, $value);
                    $this->detail(self::NUMBER, $source, $record, $i + 1, $value);
                }
            } elseif (!is_bool($value) && $value !== null) {
                $this->reject($record, $i, 'value');
            }
            $cells[] = $value;
        }
        return $cells;
    }

    private function reject(int $record, int $index, string $kind): never
    {
        $sheet = intdiv($record, self::ROWS) + 1;
        $cell = Coordinate::stringFromColumnIndex($index + 1) . ($record % self::ROWS + 1);
        throw new \RuntimeException("XLSX sheet $sheet cell $cell cannot preserve $kind.");
    }

    private function detail(string $type, int $source, int $record, int $field, string $value): void
    {
        $this->details ??= new XlsxRows($this->stage, [
            Craft::t('report-manager', 'Source'), Craft::t('report-manager', 'Record'), 'F#', 'Sheet#!A1',
            Craft::t('report-manager', 'Type'), 'i', 'n', Craft::t('report-manager', 'Details'),
        ]);
        $cell = $field ? Coordinate::stringFromColumnIndex($field) . ($record % self::ROWS + 1) : '';
        $address = (intdiv($record, self::ROWS) + 1) . '!' . $cell;
        $total = iterator_count($this->chunks($value));
        $part = 0;
        $digest = hash_init('sha256');
        foreach ($this->chunks($value) as $chunk) {
            hash_update($digest, $chunk);
            $this->details->append(["S$source", "R$record", "F$field", $address, $type, ++$part, $total, $chunk]);
            $this->detailCount++;
        }
        if (!$total || $part !== $total || hash_final($digest) !== hash('sha256', $value)) {
            throw new \RuntimeException("Incomplete XLSX details at $address.");
        }
    }

    /** A UTF-8 byte ceiling also bounds UTF-16 units. Never split a code point. */
    private function chunks(string $value): \Generator
    {
        $offset = 0;
        do {
            $block = mb_strcut($value, $offset, 32767, 'UTF-8');
            $offset += strlen($block);
            $start = $lines = 0;
            // Look ahead without consuming the next shared underscore in a chain.
            if (preg_match_all('/\n|(?=' . self::OVERLAP . ')/', $block, $matches, PREG_OFFSET_CAPTURE) === false) {
                throw new \RuntimeException('Cannot split XLSX text.');
            }
            foreach ($matches[0] as [$token, $position]) {
                if ($token === "\n" && ++$lines <= 253) {
                    continue;
                }
                $end = $token === "\n" ? $position : $position + 1;
                yield substr($block, $start, $end - $start);
                $start = $end;
                $lines = (int)($token === "\n");
            }
            yield substr($block, $start);
        } while ($offset < strlen($value));
    }

    public function finish(int $records): array
    {
        $writer = new StreamingXlsxWriter($this->stage->directory);
        try {
            $this->main->write($writer, $this->title, $records);
            $this->details?->write($writer, $this->detailName, $this->detailCount);
            $result = $writer->finish();
        } catch (\Throwable $error) {
            try {
                $writer->abort();
            } catch (\Throwable) {
                // Preserve the original error. ExportStaging owns remaining files.
            }
            throw $error;
        }
        $sheets = $result['sheets'];
        $this->checkSheets($sheets, $this->title, $records + 1, $this->columns);
        if ($this->details !== null) {
            $this->checkSheets($sheets, $this->detailName, $this->detailCount + 1, 8);
        }
        if ($sheets !== []) {
            throw new \RuntimeException('Unexpected XLSX worksheet.');
        }
        return $result;
    }

    private function checkSheets(array &$sheets, string $name, int $rows, int $columns): void
    {
        while ($rows > 0) {
            $sheet = array_shift($sheets);
            if (!$sheet || ($name !== '' && $sheet['name'] !== $name)
                || $sheet['rows'] !== min(self::ROWS, $rows) || $sheet['columns'] !== $columns) {
                throw new \RuntimeException('Unexpected XLSX dimensions.');
            }
            $rows -= $sheet['rows'];
            $name = '';
        }
    }
}
