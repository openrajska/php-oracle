<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsIntervalDs;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * INTERVAL DAY TO SECOND, from a `DateInterval` of days, hours, minutes,
 * seconds and microseconds (`invert` for a negative one). Years and months
 * have no fixed length in days, so they are rejected: use `In\IntervalYm`.
 * Read back, the interval is a `DateInterval` normalised to days, hours,
 * minutes and seconds.
 */
final readonly class IntervalDs implements SendsValue
{
    use BindsIntervalDs;
}
