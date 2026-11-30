<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsText;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * NCHAR: fixed-length text in the national character set.
 */
final readonly class NChar implements SendsValue
{
    use BindsText;
}
