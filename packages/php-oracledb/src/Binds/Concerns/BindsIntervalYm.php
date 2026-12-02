<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Concerns;

use DateInterval;
use Rajska\Oracle\Database\Exceptions\UsageException;
use SensitiveParameter;

/**
 * The constructor of the INTERVAL YEAR TO MONTH binds.
 *
 * @internal
 */
trait BindsIntervalYm
{
    private const int MOST_YEARS = 2 ** 31 - 1;

    public readonly DateInterval | null $value;

    /**
     * @throws UsageException if the interval has days or smaller units, or more years than the bind holds
     */
    public function __construct(#[SensitiveParameter] DateInterval | null $value)
    {
        if ($value instanceof DateInterval && ($value->d !== 0 || $value->h !== 0 || $value->i !== 0 || $value->s !== 0 || $value->f !== 0.0)) {
            throw new UsageException('An INTERVAL YEAR TO MONTH bind takes years and months only, but the DateInterval has days or smaller units; bind those with In\\IntervalDs.');
        }
        if ($value instanceof DateInterval && floor(abs($value->y * 12 + $value->m) / 12) > self::MOST_YEARS) {
            throw new UsageException('An INTERVAL YEAR TO MONTH bind takes at most 2147483647 years, but the DateInterval adds up to more.');
        }
        $this->value = $value instanceof DateInterval ? clone $value : null;
    }
}
