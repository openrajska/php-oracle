<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsJson;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT JSON bind: sent as `In\Json` sends it, read back as the server writes it.
 */
final readonly class Json implements SendsValue, ReturnsValue
{
    use BindsJson;
}
