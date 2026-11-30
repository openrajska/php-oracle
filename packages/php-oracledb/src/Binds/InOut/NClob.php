<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsLob;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT NCLOB bind. Sent as `In\NClob` sends it; the server sends back a locator, as `Out\NClob`.
 */
final readonly class NClob implements SendsValue, ReturnsValue
{
    use BindsLob;
}
