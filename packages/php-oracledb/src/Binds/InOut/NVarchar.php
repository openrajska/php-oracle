<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsText;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT NVARCHAR2 bind. Declares the largest buffer: 32767 bytes in PL/SQL.
 */
final readonly class NVarchar implements SendsValue, ReturnsValue
{
    use BindsText;
}
