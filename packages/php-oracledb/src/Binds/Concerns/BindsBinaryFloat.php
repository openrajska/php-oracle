<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Concerns;

use Rajska\Oracle\Database\Exceptions\UsageException;
use SensitiveParameter;

/**
 * The constructor of the BINARY_FLOAT binds: an `int` becomes a `float`.
 *
 * @internal
 */
trait BindsBinaryFloat
{
    /** The smallest magnitude a 32-bit float rounds to INF: halfway between its largest value and 2^128. */
    private const float OVERFLOW = 2 ** 128 - 2 ** 103;

    public readonly float | null $value;

    /**
     * @throws UsageException if a finite value is beyond BINARY_FLOAT's range
     */
    public function __construct(#[SensitiveParameter] float | int | null $value)
    {
        if ($value !== null && is_finite($value) && abs($value) >= self::OVERFLOW) {
            throw new UsageException('A BINARY_FLOAT bind takes floats up to ±3.4e38, NaN and ±INF; bind a larger one with In\\BinaryDouble.');
        }
        $this->value = $value === null ? null : (float) $value;
    }
}
