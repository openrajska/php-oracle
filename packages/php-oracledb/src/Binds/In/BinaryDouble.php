<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsFloat;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * BINARY_DOUBLE: a 64-bit IEEE 754 float, as PHP's `float`. NaN and ±INF bind
 * as themselves.
 */
final readonly class BinaryDouble implements SendsValue
{
    use BindsFloat;
}
