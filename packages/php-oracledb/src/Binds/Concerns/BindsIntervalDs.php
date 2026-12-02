<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Concerns;

use DateInterval;
use Rajska\Oracle\Database\Exceptions\UsageException;
use SensitiveParameter;

/**
 * The constructor of the INTERVAL DAY TO SECOND binds.
 *
 * @internal
 */
trait BindsIntervalDs
{
    private const int MOST_DAYS = 2 ** 31 - 1;

    public readonly DateInterval | null $value;

    /**
     * @throws UsageException if the interval has years or months, or more days than the bind holds
     */
    public function __construct(#[SensitiveParameter] DateInterval | null $value)
    {
        if ($value instanceof DateInterval && ($value->y !== 0 || $value->m !== 0)) {
            throw new UsageException('An INTERVAL DAY TO SECOND bind takes days and smaller units, but the DateInterval has years or months; bind those with In\\IntervalYm.');
        }
        if ($value instanceof DateInterval && self::days($value) > self::MOST_DAYS) {
            throw new UsageException('An INTERVAL DAY TO SECOND bind takes at most 2147483647 days, but the DateInterval adds up to more.');
        }
        $this->value = $value instanceof DateInterval ? clone $value : null;
    }

    /**
     * The whole days the interval's days, hours, minutes and seconds add up to.
     */
    private static function days(DateInterval $interval): float
    {
        return floor(abs((($interval->d * 24 + $interval->h) * 60 + $interval->i) * 60 + $interval->s) / 86400);
    }
}
