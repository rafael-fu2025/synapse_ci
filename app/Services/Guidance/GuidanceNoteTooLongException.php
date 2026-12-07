<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use InvalidArgumentException;

/**
 * Thrown when a counseling session note exceeds the 8,192 UTF-8 byte ceiling.
 */
final class GuidanceNoteTooLongException extends InvalidArgumentException
{
}
