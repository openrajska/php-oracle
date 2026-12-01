<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Out;

use Rajska\Oracle\Database\Binds\ReturnsValue;

/**
 * REF CURSOR: sent as NULL, the server opens it and sends it back, read with
 * `OutValue::cursor()` as a lazy `Cursor` that inherits the Execution's
 * options. It binds an OUT or an IN OUT REF CURSOR parameter alike.
 * Passing a Cursor to the server is later.
 */
final readonly class RefCursor implements ReturnsValue
{
    //
}
