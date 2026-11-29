<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsTemporal;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * TIMESTAMP WITH TIME ZONE: stores the Instant with the object's offset at
 * that Instant. An offset in seconds (a zone's local mean time, before about
 * 1900) cannot be stored and fails before any Round trip. Read back, a TSTZ
 * keeps its own offset.
 */
final readonly class TimestampTz implements SendsValue
{
    use BindsTemporal;
}
