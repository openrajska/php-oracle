<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsTemporal;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * TIMESTAMP WITH LOCAL TIME ZONE: stores the Instant. Read back, a TSLTZ is
 * the Instant in PHP's default zone.
 */
final readonly class TimestampLtz implements SendsValue
{
    use BindsTemporal;
}
