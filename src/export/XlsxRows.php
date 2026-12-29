<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\export;

use lindemannrock\base\export\StreamingXlsxWriter;
use lindemannrock\reportmanager\storage\ExportStaging;

/**
 * One logical sheet. Measure once, replay the exact typed rows into Base.
 *
 * @internal
 * @since 5.6.7
 */
final class XlsxRows
{
    /** @var resource|null */
    private $stream;
    private string $path;
    private array $identity;
    private \HashContext $hash;
    private int $bytes = 0;
    private int $longest = 0;
    private int $count = 0;
    private array $widths;

    public function __construct(ExportStaging $stage, private readonly array $headers)
    {
        $this->path = $stage->directory . '/' . bin2hex(random_bytes(16)) . '.rows';
        $this->stream = fopen($this->path, 'x+b');
        if (!$this->stream || !chmod($this->path, 0600)) {
            throw new \RuntimeException('Cannot open private XLSX scratch.');
        }
        $this->identity = $this->identity();
        $this->hash = hash_init('sha256');
        $this->widths = array_fill(0, count($headers), 10);
        $this->measure($headers);
    }

    private function identity(): array
    {
        clearstatcache(true, $this->path);
        $stat = fstat($this->stream);
        $file = lstat($this->path);
        if (!$stat || !$file || $stat['dev'] !== $file['dev'] || $stat['ino'] !== $file['ino']
            || $stat['nlink'] !== 1 || ($stat['mode'] & 0177777) !== 0100600
            || $stat['uid'] !== fileowner(dirname($this->path)) || $stat['size'] !== $this->bytes
            || realpath($this->path) !== $this->path) {
            throw new \RuntimeException('Unsafe XLSX scratch.');
        }
        return [$stat['dev'], $stat['ino']];
    }

    private function measure(array $row): void
    {
        foreach ($row as $i => $value) {
            if ($this->widths[$i] < 60) {
                $text = is_float($value) ? sprintf('%.15H', $value) : (string)$value;
                $this->widths[$i] = max($this->widths[$i], min(60, mb_strlen($text, 'UTF-8') + 2));
            }
        }
    }

    public function append(array $row): void
    {
        $this->measure($row);
        // A one-element array tags a native double. Inputs are scalars only.
        // Keep precision independent of the worker's JSON settings.
        $cells = [];
        foreach ($row as $value) {
            $cells[] = is_float($value) ? [sprintf('%.*H', -1, $value)] : $value;
        }
        $line = json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $length = strlen($line);
        if (fwrite($this->stream, $line) !== $length) {
            throw new \RuntimeException('Incomplete XLSX scratch write.');
        }
        hash_update($this->hash, $line);
        $this->longest = max($this->longest, $length);
        $this->bytes += $length;
        $this->count++;
    }

    public function write(StreamingXlsxWriter $writer, string $name, int $expected): void
    {
        if ($this->count !== $expected || !fflush($this->stream) || $this->identity() !== $this->identity
            || !rewind($this->stream)) {
            throw new \RuntimeException('Incomplete XLSX scratch.');
        }
        $writer->beginSheet($name, $this->headers, $this->widths, filter: false, rollover: true);
        $hash = hash_init('sha256');
        for ($i = 0; $i < $expected; $i++) {
            $line = fgets($this->stream, $this->longest + 1);
            if ($line === false || !str_ends_with($line, "\n")) {
                throw new \RuntimeException('Incomplete XLSX scratch row.');
            }
            hash_update($hash, $line);
            $row = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
            foreach ($row as $j => $value) {
                if (is_array($value)) {
                    $row[$j] = (float)$value[0];
                }
            }
            $writer->row($row);
        }
        if (fgetc($this->stream) !== false || hash_final($hash) !== hash_final($this->hash)
            || $this->identity() !== $this->identity || !fclose($this->stream) || !unlink($this->path)) {
            throw new \RuntimeException('Cannot verify and retire XLSX scratch.');
        }
        $this->stream = null;
        $writer->endSheet();
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            try {
                fclose($this->stream);
            } catch (\Throwable) {
                // Preserve the generation error during abort.
            }
        }
    }
}
