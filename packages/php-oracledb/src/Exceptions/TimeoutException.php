<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Exceptions;

use Rajska\Oracle\Database\Exceptions\Concerns\CarriesStatement;
use RuntimeException;

/**
 * A Round trip took longer than the Call timeout.
 */
final class TimeoutException extends RuntimeException implements OracleException
{
    use CarriesStatement;
}
