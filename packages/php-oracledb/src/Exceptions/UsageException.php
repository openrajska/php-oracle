<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Exceptions;

use LogicException;
use Rajska\Oracle\Database\Exceptions\Concerns\CarriesStatement;

/**
 * A programmer mistake: a bind error, a transaction-state error, use after
 * `close()`, detected before the statement runs; or a mistake in reading
 * what a statement gave back, after it ran.
 */
final class UsageException extends LogicException implements OracleException
{
    use CarriesStatement;
}
