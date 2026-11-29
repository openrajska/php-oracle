<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;
use SensitiveParameter;

/**
 * An IN OUT ROWID bind: sent as `In\Rowid` sends it, read back as the server writes it.
 */
final readonly class Rowid implements SendsValue, ReturnsValue
{
    public function __construct(#[SensitiveParameter] public string | null $value)
    {
    }
}
