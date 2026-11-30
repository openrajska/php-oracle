<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Out;

use Rajska\Oracle\Database\Binds\ReturnsValue;

/**
 * An OUT CHAR bind. Declares the largest buffer: 32767 bytes in PL/SQL.
 */
final readonly class Char implements ReturnsValue
{
    //
}
