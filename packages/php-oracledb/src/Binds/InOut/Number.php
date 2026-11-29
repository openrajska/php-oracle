<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsNumber;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT NUMBER bind: sent as `In\Number` sends it, read back as the server writes it.
 */
final readonly class Number implements SendsValue, ReturnsValue
{
    use BindsNumber;
}
