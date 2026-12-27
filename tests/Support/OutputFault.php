<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\export;

/**
 * Inject faults only at the standard writer's file boundary.
 *
 * @since 5.7.0
 */
final class OutputFault
{
    public static ?string $mode = null;
}

/** @param resource $stream */
function fwrite($stream, string $bytes): int|false
{
    if (OutputFault::$mode === 'tail') {
        if (str_starts_with($bytes, '1205,')) {
            OutputFault::$mode = 'zero';
            return \fwrite($stream, $bytes, 4096);
        }
    }

    return match (OutputFault::$mode) {
        'short' => \fwrite($stream, substr($bytes, 0, max(1, intdiv(strlen($bytes), 2)))),
        'zero' => 0,
        'false' => false,
        'discard' => strlen($bytes),
        default => \fwrite($stream, $bytes),
    };
}

/** @param resource $stream */
function fflush($stream): bool
{
    if (OutputFault::$mode === 'double') {
        throw new \RuntimeException('Primary flush failure.');
    }

    return \fflush($stream) && OutputFault::$mode !== 'flush';
}

/** @param resource $stream */
function fclose($stream): bool
{
    $uri = stream_get_meta_data($stream)['uri'];
    $file = $uri !== 'php://memory' && !str_ends_with($uri, '.rows');
    $closed = \fclose($stream);
    if ($file && OutputFault::$mode === 'double') {
        throw new \RuntimeException('Secondary close failure.');
    }

    return $closed && (!$file || OutputFault::$mode !== 'close');
}

function ini_set(string $option, string $value): string|false
{
    if ($option === 'serialize_precision' && OutputFault::$mode === 'locked') {
        return false;
    }

    return \ini_set($option, $value);
}

function rename(string $from, string $to): bool
{
    return OutputFault::$mode !== 'close' && \rename($from, $to);
}
