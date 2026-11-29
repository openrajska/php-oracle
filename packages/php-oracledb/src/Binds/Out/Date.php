<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Out;

use Rajska\Oracle\Database\Binds\ReturnsValue;

/**
 * An OUT DATE bind: the server writes it, read back as `In\Date` describes.
 */
final readonly class Date implements ReturnsValue
{
    //
}
