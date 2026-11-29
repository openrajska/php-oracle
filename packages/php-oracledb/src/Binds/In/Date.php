<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\In;

use Rajska\Oracle\Database\Binds\Concerns\BindsTemporal;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * DATE: stores the object's Wall clock, its zone ignored, and drops the
 * fraction of a second. Read back, a DATE is that Wall clock in PHP's
 * default zone.
 */
final readonly class Date implements SendsValue
{
    use BindsTemporal;
}
