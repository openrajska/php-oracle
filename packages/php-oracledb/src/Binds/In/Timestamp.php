<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsTemporal;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * TIMESTAMP: stores the object's Wall clock, its zone ignored, to the
 * microsecond. Read back, a TIMESTAMP is that Wall clock in PHP's default
 * zone.
 */
final readonly class Timestamp implements SendsValue
{
    use BindsTemporal;
}
