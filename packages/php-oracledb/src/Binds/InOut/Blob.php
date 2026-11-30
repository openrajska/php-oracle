<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsLob;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT BLOB bind. Sent as `In\Blob` sends it; the server sends back a locator, as `Out\Blob`.
 */
final readonly class Blob implements SendsValue, ReturnsValue
{
    use BindsLob;
}
