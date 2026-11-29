<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsTemporal;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT TIMESTAMP WITH TIME ZONE bind: sent as `In\TimestampTz` sends it, read back as the server writes it.
 */
final readonly class TimestampTz implements SendsValue, ReturnsValue
{
    use BindsTemporal;
}
