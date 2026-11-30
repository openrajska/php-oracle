<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsNumber;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * NUMBER, exact. A float binds as the decimal its shortest round-trip text
 * writes (`0.1` stores `0.1`); a string must be a decimal literal with `.`,
 * independent of NLS and with no exponent (`'12.30'`, `'-.5'`).
 */
final readonly class Number implements SendsValue
{
    use BindsNumber;
}
