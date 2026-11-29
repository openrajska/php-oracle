<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsIntervalDs;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT INTERVAL DAY TO SECOND bind: sent as `In\IntervalDs` sends it, read back as the server writes it.
 */
final readonly class IntervalDs implements SendsValue, ReturnsValue
{
    use BindsIntervalDs;
}
