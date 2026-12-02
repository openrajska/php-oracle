<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsBinaryFloat;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * BINARY_FLOAT: a 32-bit IEEE 754 float. NaN and ±INF bind as themselves.
 */
final readonly class BinaryFloat implements SendsValue
{
    use BindsBinaryFloat;
}
