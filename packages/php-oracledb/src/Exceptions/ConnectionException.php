<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Exceptions;

use Rajska\Oracle\Database\Exceptions\Concerns\CarriesStatement;
use RuntimeException;

/**
 * No Session was obtained: wrong credentials, an unreachable listener, a
 * connect timeout.
 */
class ConnectionException extends RuntimeException implements OracleException
{
    use CarriesStatement;
}
