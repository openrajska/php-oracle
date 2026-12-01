<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Exceptions;

use Rajska\Oracle\Database\Exceptions\Concerns\CarriesStatement;
use RuntimeException;

/**
 * The Session is gone: a Broken Connection. Thrown by the call that saw it
 * and by every later one. Work may have run, and a commit in flight may or
 * may not have landed, so unlike a `ConnectionException` it is not safe to
 * retry.
 */
final class ConnectionLostException extends RuntimeException implements OracleException
{
    use CarriesStatement;
}
