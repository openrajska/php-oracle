<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\SendsValue;
use SensitiveParameter;

/**
 * PLS_INTEGER / BINARY_INTEGER: a 32-bit signed integer of PL/SQL.
 */
final readonly class PlsInteger implements SendsValue
{
    public function __construct(#[SensitiveParameter] public int | null $value)
    {
    }
}
