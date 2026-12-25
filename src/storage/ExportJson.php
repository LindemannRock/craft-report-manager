<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\storage;

use craft\helpers\Json;

/**
 * Round-trip JSON for durable export inputs.
 *
 * @internal
 * @since 5.7.0
 */
final class ExportJson
{
    public static function encode(array $value, bool $provider = false): string
    {
        // PHP has no per-call precision option. Limit the override to encoding,
        // before encryption, storage, queue callbacks or output formatting.
        $previous = ini_get('serialize_precision');
        try {
            if ($previous !== '-1' && function_exists('ini_set')) {
                ini_set('serialize_precision', '-1');
            }

            $flags = JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
            $json = $provider
                ? Json::encode($value, $flags)
                : json_encode($value, $flags | JSON_THROW_ON_ERROR);

            // A locked setting can still encode many inputs exactly. Never
            // admit a rounded payload or replace work with an unsafe part.
            if (ini_get('serialize_precision') !== '-1' && json_decode($json, true, flags: JSON_THROW_ON_ERROR) !== $value) {
                throw new \RuntimeException('Cannot preserve export JSON precision.');
            }
        } finally {
            if (ini_get('serialize_precision') !== $previous) {
                ini_set('serialize_precision', $previous);
            }
        }
        if (ini_get('serialize_precision') !== $previous) {
            throw new \RuntimeException('Cannot restore export JSON precision.');
        }

        return $json;
    }
}
