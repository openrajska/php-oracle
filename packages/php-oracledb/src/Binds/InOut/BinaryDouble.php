<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsFloat;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT BINARY_DOUBLE bind: sent as `In\BinaryDouble` sends it, read back as the server writes it.
 */
final readonly class BinaryDouble implements SendsValue, ReturnsValue
{
    use BindsFloat;
}
