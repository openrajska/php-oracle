<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;
use SensitiveParameter;

/**
 * An IN OUT RAW bind. Declares the largest buffer: 32767 bytes.
 */
final readonly class Raw implements SendsValue, ReturnsValue
{
    public function __construct(#[SensitiveParameter] public string | null $value)
    {
    }
}
