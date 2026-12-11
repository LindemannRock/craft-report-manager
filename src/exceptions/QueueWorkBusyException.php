<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\exceptions;

use RuntimeException;

/**
 * Another worker owns the durable operation for this reservation.
 *
 * @since 5.6.5
 */
final class QueueWorkBusyException extends RuntimeException
{
}
