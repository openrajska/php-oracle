<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsText;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * NVARCHAR2: text in the national character set.
 */
final readonly class NVarchar implements SendsValue
{
    use BindsText;
}
