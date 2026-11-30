<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Out;

use Rajska\Oracle\Database\Binds\ReturnsValue;

/**
 * An OUT TIMESTAMP bind: the server writes it, read back as `In\Timestamp` describes.
 */
final readonly class Timestamp implements ReturnsValue
{
    //
}
