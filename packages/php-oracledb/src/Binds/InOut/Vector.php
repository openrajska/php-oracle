<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsVector;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT VECTOR bind: sent as `In\Vector` sends it, read back as the server writes it.
 */
final readonly class Vector implements SendsValue, ReturnsValue
{
    use BindsVector;
}
