<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\storage;

use Craft;
use craft\fs\Local;
use craft\helpers\FileHelper;
use lindemannrock\reportmanager\export\ExportContinuation;
use lindemannrock\reportmanager\records\ExportRecord;

/**
 * Publication under the export lifecycle lock. An intent survives worker loss
 * even when the adapter or database never acknowledged the operation.
 *
 * @internal
 * @since 5.7.0
 */
final class ExportPublication
{
    private const INTENT = '_reportManagerPublication';
    private const CHUNK = 65536;
    private const COMPARISON_NANOSECONDS = 30_000_000_000;
    private readonly string $path;
    private readonly bool $localVolume;

    private function __construct(
        private readonly ExportRecord $export,
        private readonly ExportStorage $storage,
    ) {
        $this->path = $export->filePath;
        $this->localVolume = $storage->backingFilesystem instanceof Local
            && $storage->backingFilesystem::class === Local::class;
    }

    /** @return array{path: string, size: int} */
    public static function publish(ExportRecord $export, ExportStorage $storage, string $source, bool $file): array
    {
        $publisher = new self($export, $storage);
        $input = null;
        try {
            if ($file) {
                clearstatcache(true, $source);
                $size = filesize($source);
                $input = fopen($source, 'rb');
                self::check($size !== false && $input !== false && fstat($input)['size'] === $size);
            } else {
                $size = strlen($source);
                if ($publisher->localVolume) {
                    // Local::write uses an unchecked temporary file.
                    $input = fopen('php://memory', 'w+b');
                    self::check($input !== false);
                    self::transfer($input, null, $source, $size);
                    self::check(rewind($input));
                }
            }
            $replay = $publisher->reserve();
            if ($storage->isVolume() && !$publisher->localVolume) {
                $publisher->remote($input, $source, $size, $replay);
            } else {
                $publisher->local($input, $source, $size, $replay);
            }
        } finally {
            if (is_resource($input)) {
                self::check(fclose($input));
            }
        }

        return ['path' => $publisher->path, 'size' => $size];
    }

    /**
     * createQueuedExport owns the provider descriptor, while the caller can
     * supply arbitrary sibling keys, including the spelling of INTENT.
     */
    private static function intent(ExportRecord $row, array $metadata): ?string
    {
        $scope = $row->isProviderExport() ? ($metadata['provider'] ?? []) : $metadata;
        if (!array_key_exists(self::INTENT, $scope)) {
            return null;
        }
        self::check(is_string($scope[self::INTENT]));

        return $scope[self::INTENT];
    }

    /** Drop the intent only in the terminal update. */
    public static function finish(ExportRecord $row): void
    {
        $metadata = $row->getMetadataArray();
        if ($row->isProviderExport()) {
            unset($metadata['provider'][self::INTENT]);
        } else {
            unset($metadata[self::INTENT]);
        }
        $row->setMetadataArray($metadata);
    }

    private function signature(): string
    {
        $row = $this->export;
        $backend = $this->localVolume ? 'craft-local' : $this->storage->type;
        $subpath = $this->storage->volume?->getSubpath();
        $identity = "publication:$backend:$subpath:$row->id:$row->uid:$row->storageType:$row->storageVolumeUid:$this->path";

        return hash('sha256', Craft::$app->getSecurity()->hashData($identity));
    }

    private function part(): string
    {
        return dirname($this->path) . '/.rm-' . $this->signature() . '.part';
    }

    /** Only the first attempt may treat an absent volume key as new. */
    private function reserve(): bool
    {
        $row = $this->export;
        $metadata = $row->getMetadataArray();
        $signature = $this->signature();
        $intent = self::intent($row, $metadata);
        $replay = $intent !== null;
        $state = $row->isProviderExport() ? null : ($metadata[ExportContinuation::STATE_KEY] ?? null);
        if ($this->localVolume) {
            self::check(!$this->storage->backingFilesystem->hasUrls);
        }
        $owner = [
            'id' => $row->id, 'uid' => $row->uid, 'status' => ExportRecord::STATUS_PROCESSING,
            'filePath' => $this->path, 'storageType' => $row->storageType,
            'storageVolumeUid' => $row->storageVolumeUid, 'metadata' => $row->metadata,
        ];
        if ($replay) {
            self::check($intent === $signature && ($state['phase'] ?? null) === 'assembly');
            self::check(Craft::$app->getDb()->usePrimary(fn() => ExportRecord::find()->where($owner)->exists()));
        } else {
            clearstatcache(true);
            if ($this->storage->isVolume()) {
                // A pre-upgrade assembly may already have sent an invisible upload.
                self::check($this->localVolume || $state === null || ($state['publicationVersion'] ?? null) === 1);
                self::check(str_contains(basename($this->path), '-' . $row->uid));
                $fs = $this->storage->filesystem();
                self::check(!$fs->fileExists($this->path) && (!$this->localVolume || !$fs->fileExists($this->part())));
            } else {
                self::check(!file_exists($this->path) && !is_link($this->path)
                    && !file_exists($this->part()) && !is_link($this->part()));
            }
            // Atomically claim the exact processing checkpoint before touching storage.
            // A lost response stops this attempt. A retry reloads the intent on primary.
            if ($row->isProviderExport()) {
                $metadata['provider'][self::INTENT] = $signature;
            } else {
                $metadata[self::INTENT] = $signature;
            }
            $row->setMetadataArray($metadata);
            self::check(ExportRecord::updateAll(['metadata' => $row->metadata], $owner) === 1);
            $row->setOldAttribute('metadata', $row->metadata);
        }

        return $replay;
    }

    /** Called with a primary row under the same lock as publication. */
    public static function recover(ExportRecord $row): void
    {
        $intent = self::intent($row, $row->getMetadataArray());
        if ($intent === null) {
            return;
        }
        $storage = ExportStorage::forRecord($row);
        $publisher = new self($row, $storage);
        if ($storage->isUnavailable() || $storage->isUnresolved()) {
            throw $storage->unavailableException();
        }
        self::check($publisher->signature() === $intent);
        if (!$storage->isVolume() || $publisher->localVolume) {
            $publisher->removePart();
        }
    }

    private function removePart(): void
    {
        $part = $this->part();
        clearstatcache(true);
        if ($this->localVolume) {
            $fs = $this->storage->filesystem();
            if ($fs->fileExists($part)) {
                $fs->deleteFile($part);
                clearstatcache(true);
                self::check(!$fs->fileExists($part));
            }
        } elseif (file_exists($part) || is_link($part)) {
            self::check(!is_link($part) && is_file($part) && stat($part)['nlink'] === 1 && unlink($part));
        }
    }

    /** @param resource|null $input */
    private function local($input, string $source, int $size, bool $replay): void
    {
        $part = $this->part();
        $fs = $this->localVolume ? $this->storage->filesystem() : null;
        if ($fs === null) {
            FileHelper::createDirectory(dirname($part));
        } else {
            self::check(!$fs->fileExists($part));
        }
        $owned = false;
        try {
            $mask = umask(0077);
            try {
                if ($fs !== null) {
                    $owned = true;
                    $fs->writeFileFromStream($part, $input, [Local::CONFIG_VISIBILITY => Local::VISIBILITY_HIDDEN]);
                    self::check(is_resource($input) && ftell($input) === $size);
                } else {
                    $out = fopen($part, 'xb');
                    self::check($out !== false);
                    $owned = true;
                    try {
                        self::transfer($out, $input, $source, $size);
                    } finally {
                        self::check(fclose($out));
                    }
                }
            } finally {
                umask($mask);
            }
            if ($input !== null) {
                self::check(fclose($input));
            }
            $identity = $this->localIdentity($part, $size);
            if ($fs !== null) {
                self::check($replay || !$fs->fileExists($this->path));
                $fs->renameFile($part, $this->path);
                clearstatcache(true);
                self::check(!$fs->fileExists($part));
            } else {
                self::check(!is_link($this->path) && ($replay || !file_exists($this->path)));
                self::check(rename($part, $this->path));
            }
            $owned = false;
            self::check($this->localIdentity($this->path, $size) === $identity);
        } finally {
            if ($owned) {
                $this->removePart();
            }
        }
    }

    /** Verify the closed file and distinguish a same-sized old target. */
    private function localIdentity(string $path, int $size): array
    {
        clearstatcache(true);
        if ($this->localVolume) {
            $fs = $this->storage->filesystem();
            self::check($fs->getFileSize($path) === $size);
            $handle = $fs->getFileStream($path);
            try {
                $stat = fstat($handle);
            } finally {
                self::check(fclose($handle));
            }
        } else {
            $stat = lstat($path);
        }
        self::check($stat !== false && $stat['size'] === $size && $stat['nlink'] === 1
            && ($stat['mode'] & 0170777) === 0100600 && $stat['ino'] !== 0);

        return [$stat['dev'], $stat['ino']];
    }

    /** @param resource|null $input */
    private function remote($input, string $source, int $size, bool $replay): void
    {
        $fs = $this->storage->filesystem();
        if ($replay) {
            $this->verifySize($size);
            $deadline = hrtime(true) + self::COMPARISON_NANOSECONDS;
            $existing = $fs->getFileStream($this->path);
            try {
                for ($offset = 0; $offset < $size; $offset += strlen($bytes)) {
                    self::check(hrtime(true) < $deadline);
                    $bytes = fread($existing, min(self::CHUNK, $size - $offset));
                    self::check($bytes !== false && $bytes !== '');
                    self::check($bytes === ($input === null
                        ? substr($source, $offset, strlen($bytes))
                        : fread($input, strlen($bytes))));
                }
                self::check(fread($existing, 1) === '' && feof($existing));
            } finally {
                self::check(fclose($existing));
            }
        } elseif ($input === null) {
            $fs->write($this->path, $source);
        } else {
            $fs->writeFileFromStream($this->path, $input);
            self::check(is_resource($input) && ftell($input) === $size);
        }
        $this->verifySize($size);
    }

    public static function verifyDestination(ExportRecord $row): void
    {
        $publisher = new self($row, ExportStorage::forRecord($row));
        $intent = self::intent($row, $row->getMetadataArray());
        if ($publisher->storage->isUnavailable() || $publisher->storage->isUnresolved()) {
            throw $publisher->storage->unavailableException();
        }
        self::check($intent === null || $publisher->signature() === $intent);
        self::check(!$publisher->localVolume || !$publisher->storage->backingFilesystem->hasUrls);
        $publisher->verifySize($row->fileSize);
    }

    private function verifySize(int $size): void
    {
        if ($this->storage->type === ExportStorage::TYPE_LOCAL || $this->localVolume) {
            $this->localIdentity($this->path, $size);
            return;
        }
        $fs = $this->storage->filesystem();
        foreach ([0, 50000, 150000] as $delay) {
            usleep($delay);
            if ($fs->fileExists($this->path) && $fs->getFileSize($this->path) === $size) {
                return;
            }
        }
        throw $this->storage->unavailableException();
    }

    /**
     * @param resource $out
     * @param resource|null $input
     */
    private static function transfer($out, $input, string $source, int $size): void
    {
        $offset = 0;
        while ($offset < $size) {
            $length = min(self::CHUNK, $size - $offset);
            $bytes = $input === null ? substr($source, $offset, $length) : fread($input, $length);
            self::check($bytes !== false && $bytes !== '');
            while ($bytes !== '') {
                $count = fwrite($out, $bytes);
                self::check($count !== false && $count > 0);
                $offset += $count;
                $bytes = substr($bytes, $count);
            }
        }
        self::check(fflush($out) && ftell($out) === $size);
    }

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new \RuntimeException(ExportContinuation::failureMessage());
        }
    }
}
