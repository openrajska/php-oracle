<?php

namespace Pest;

use Pest\Arch\PendingArchExpectation;
use Pest\Expectations\EachExpectation;
use Pest\Expectations\OppositeExpectation;

/**
 * @template TValue
 *
 * @property OppositeExpectation<TValue> $not
 * @property EachExpectation<TValue> $each
 * @property PendingArchExpectation $classes
 * @property PendingArchExpectation $traits
 * @property PendingArchExpectation $interfaces
 * @property PendingArchExpectation $enums
 *
 * @mixin Mixins\Expectation<TValue>
 * @mixin PendingArchExpectation
 *
 * @method self<TValue> toHaveOutValues(array<string, mixed> $values)
 * @method self<TValue> toHaveRowCount(int $count)
 * @method self<TValue> toMatchTemporal(mixed $expected)
 * @method self<TValue> toBeLocked()
 */
final class Expectation
{
}
