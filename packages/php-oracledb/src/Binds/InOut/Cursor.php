<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\InOut;

use Rajska\Oracle\Database\Binds\ReturnsValue;
use Rajska\Oracle\Database\Binds\SendsValue;
use Rajska\Oracle\Database\Statement\Cursor as Rows;
use SensitiveParameter;

/**
 * An IN OUT REF CURSOR, sent as NULL: the server opens it. Passing a
 * Cursor back to the server is later, so a value fails with
 * `UnsupportedException` when the statement runs.
 */
final readonly class Cursor implements SendsValue, ReturnsValue
{
    public function __construct(#[SensitiveParameter] public Rows | null $value = null)
    {
    }
}
