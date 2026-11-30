<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsIntervalYm;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT INTERVAL YEAR TO MONTH bind: sent as `In\IntervalYm` sends it, read back as the server writes it.
 */
final readonly class IntervalYm implements SendsValue, ReturnsValue
{
    use BindsIntervalYm;
}
