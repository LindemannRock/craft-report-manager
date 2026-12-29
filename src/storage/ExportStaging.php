<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\storage;

use Craft;
use lindemannrock\reportmanager\records\ExportRecord;

/**
 * Disposable local scratch. Only the export lock owner may reclaim earlier attempts.
 *
 * @internal
 * @since 5.6.7
 */
final class ExportStaging
{
    private function __construct(
        private readonly string $parent,
        public readonly string $directory,
    ) {
    }

    /** Scope cleanup to this allocation, including partially initialized writers. */
    public static function run(ExportRecord $export, callable $operation): mixed
    {
        $parent = self::parentPath($export);
        $root = dirname($parent);
        if (!is_writable($root) || !(fileperms($root) & 0222)) {
            throw new \RuntimeException('Export staging root is not writable.');
        }
        $nonce = bin2hex(random_bytes(16));
        $directory = $parent . '/' . self::attemptName($export, $nonce);
        if (!is_dir($parent) && !@mkdir($parent, 0700) && !is_dir($parent)) {
            throw new \RuntimeException('Unable to create private export staging.');
        }
        self::checkDirectory($parent);
        $created = false;
        $failure = null;
        try {
            $created = @mkdir($directory, 0700);
            if (!$created) {
                throw new \RuntimeException('Unable to create a private export attempt.');
            }
            self::checkDirectory($directory);

            return $operation(new self($parent, $directory));
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            try {
                self::checkDirectory($parent);
                if ($created) {
                    self::removeAttempt($directory);
                }
                if (self::entries($parent) === []) {
                    self::removeDirectory($parent);
                }
            } catch (\Throwable $cleanup) {
                self::warn($export);
                if ($failure === null) {
                    throw $cleanup;
                }
            }
        }
    }

    /** Exclusive creation never falls back to PHP's system temporary directory. */
    public function allocate(): string
    {
        self::checkDirectory($this->directory);
        $path = $this->directory . '/output';
        $stream = @fopen($path, 'xb');
        if ($stream === false || !fclose($stream) || !@chmod($path, 0600)) {
            throw new \RuntimeException('Unable to create a temporary export file.');
        }
        $this->verify($path);

        return $path;
    }

    public function verify(string $path): void
    {
        self::checkDirectory($this->parent);
        self::checkDirectory($this->directory);
        if ($path !== $this->directory . '/output' || realpath($path) !== $path || !is_file($path)
            || (fileperms($path) & 0777) !== 0600 || stat($path)['nlink'] !== 1) {
            throw new \RuntimeException('Unsafe temporary export file.');
        }
    }

    /** Caller holds the lifecycle lock and has reloaded this row from primary. */
    public static function recover(ExportRecord $export): void
    {
        $parent = self::parentPath($export);
        if (!file_exists($parent) && !is_link($parent)) {
            return;
        }
        self::checkDirectory($parent);
        foreach (self::entries($parent) as $name) {
            $nonce = substr($name, 0, 32);
            if (!preg_match('/^[a-f0-9]{32}$/D', $nonce) || !hash_equals(self::attemptName($export, $nonce), $name)) {
                throw new \RuntimeException('Unrecognized export staging contents.');
            }
            self::removeAttempt($parent . '/' . $name);
        }
        self::removeDirectory($parent);
    }

    /** Best effort for failed and terminal rows. Explicit deletion still requires cleanup. */
    public static function tryRecover(ExportRecord $export): void
    {
        try {
            self::recover($export);
        } catch (\Throwable) {
            self::warn($export);
        }
    }

    private static function warn(ExportRecord $export): void
    {
        try {
            Craft::warning("Unable to clean local staging for export #{$export->id} ($export->uid).", 'report-manager');
        } catch (\Throwable) {
            // Preserve the original failure even when logging is unavailable.
        }
    }

    private static function parentPath(ExportRecord $export): string
    {
        if (!$export->id || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', (string)$export->uid)) {
            throw new \RuntimeException('Export staging requires a persisted identity.');
        }
        clearstatcache(true);
        $root = Craft::$app->getPath()->getTempPath();
        $web = Craft::getAlias('@webroot', false);
        $public = $web ? realpath($web) : false;
        if (($public && str_starts_with($root . '/', $public . '/'))
            || $root === '' || $root === '/' || realpath($root) !== $root || !is_dir($root)
            || !is_readable($root) || !is_executable($root) || (fileperms($root) & 0002)) {
            throw new \RuntimeException('Unsafe export staging root.');
        }

        return $root . '/report-manager-work-' . $export->uid;
    }

    private static function attemptName(ExportRecord $export, string $nonce): string
    {
        $identity = "report-manager-staging:$export->id:$export->uid:$nonce";

        return $nonce . '-' . hash('sha256', Craft::$app->getSecurity()->hashData($identity));
    }

    private static function checkDirectory(string $path): void
    {
        clearstatcache(true);
        if (realpath($path) !== $path || !is_dir($path) || (fileperms($path) & 0777) !== 0700) {
            throw new \RuntimeException('Unsafe private export staging directory.');
        }
    }

    private static function entries(string $path): array
    {
        $entries = @scandir($path);
        if ($entries === false) {
            throw new \RuntimeException('Unable to inspect export staging.');
        }

        return array_diff($entries, ['.', '..']);
    }

    private static function removeAttempt(string $directory): void
    {
        self::checkDirectory($directory);
        self::removeTree($directory);
    }

    private static function removeTree(string $path): void
    {
        foreach (self::entries($path) as $name) {
            $child = $path . '/' . $name;
            if (is_link($child) || realpath($child) !== $child) {
                throw new \RuntimeException('Unsafe export staging entry.');
            }
            if (is_dir($child)) {
                self::removeTree($child);
            } elseif (!is_file($child) || !@unlink($child)) {
                throw new \RuntimeException('Unable to remove export staging file.');
            }
        }
        self::removeDirectory($path);
    }

    private static function removeDirectory(string $path): void
    {
        if (!@rmdir($path)) {
            throw new \RuntimeException('Unable to remove export staging directory.');
        }
    }
}
