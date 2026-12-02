<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsBinaryFloat;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT BINARY_FLOAT bind: sent as `In\BinaryFloat` sends it, read back as the server writes it.
 */
final readonly class BinaryFloat implements SendsValue, ReturnsValue
{
    use BindsBinaryFloat;
}
