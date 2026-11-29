<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\Concerns\BindsLob;
use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;

/**
 * An IN OUT CLOB bind. Sent as `In\Clob` sends it; the server sends back a locator, as `Out\Clob`.
 */
final readonly class Clob implements SendsValue, ReturnsValue
{
    use BindsLob;
}
