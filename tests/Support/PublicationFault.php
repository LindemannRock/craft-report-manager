<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\storage;

/**
 * Process-local faults at the publication boundary.
 *
 * @since 5.6.7
 */
final class PublicationFault
{
    public static ?string $mode = null;
    public static ?\Closure $beforeRename = null;
}

/** @param resource $stream */
function fwrite($stream, string $bytes): int|false
{
    if (PublicationFault::$mode === 'interrupt') {
        \fwrite($stream, $bytes, 4096);
        posix_kill(posix_getpid(), SIGKILL);
    }

    if (PublicationFault::$mode === 'quota') {
        $limits = posix_getrlimit();
        $soft = $limits['soft filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limits['soft filesize'];
        $hard = $limits['hard filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limits['hard filesize'];
        $handler = pcntl_signal_get_handler(SIGXFSZ);
        try {
            if (!pcntl_signal(SIGXFSZ, SIG_IGN) || !posix_setrlimit(POSIX_RLIMIT_FSIZE, 4096, $hard)) {
                throw new \LogicException('Failed to constrain file size.');
            }
            return @\fwrite($stream, $bytes);
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard);
            pcntl_signal(SIGXFSZ, $handler);
        }
    }

    return match (PublicationFault::$mode) {
        'stall' => 0,
        'error' => false,
        'short' => \fwrite($stream, $bytes, 31),
        default => \fwrite($stream, $bytes),
    };
}

/** @param resource $stream */
function fread($stream, int $length): string|false
{
    return PublicationFault::$mode === 'eof' ? '' : \fread($stream, $length);
}

/** @param resource $stream */
function fflush($stream): bool
{
    return \fflush($stream) && PublicationFault::$mode !== 'flush';
}

/** @param resource $stream */
function fclose($stream): bool
{
    return \fclose($stream) && PublicationFault::$mode !== 'close';
}

function rename(string $from, string $to): bool
{
    if (PublicationFault::$beforeRename !== null) {
        (PublicationFault::$beforeRename)($from, $to);
    }
    return PublicationFault::$mode !== 'rename' && \rename($from, $to);
}
