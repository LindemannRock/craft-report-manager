<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\tests\Support;

use craft\fs\Local;

/**
 * Real filesystem operations with controlled publication and cleanup failures.
 *
 * @since 5.6.1
 */
class ExportFaultFilesystem extends Local
{
    public bool $failPublication = false;
    public ?string $outcome = null;
    public int $attempts = 0;
    public bool $failCleanup = false;

    public function writeFileFromStream(string $path, $stream, array $config = []): void
    {
        $this->attempts++;
        if ($this->outcome === 'absent') {
            throw new \RuntimeException('No acknowledgement.');
        }
        if (in_array($this->outcome, ['short', 'different'], true)) {
            $bytes = stream_get_contents($stream);
            file_put_contents($this->getRootPath() . '/' . $path, $this->outcome === 'short'
                ? substr($bytes, 0, 3) : substr($bytes, 0, -1) . '!');
            if ($this->outcome === 'short') {
                return;
            }
        } else {
            parent::writeFileFromStream($path, $stream, $config);
        }
        if ($this->failPublication || $this->outcome !== null) {
            throw new \RuntimeException('Controlled publication failure.');
        }
    }

    public function deleteDirectory(string $path): void
    {
        if ($this->failCleanup) {
            throw new \RuntimeException('Controlled cleanup failure.');
        }
        parent::deleteDirectory($path);
    }
}
