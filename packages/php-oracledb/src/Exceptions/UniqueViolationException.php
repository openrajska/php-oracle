<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Exceptions;

/**
 * ORA-00001: a unique constraint was violated.
 */
final class UniqueViolationException extends QueryException
{
}
