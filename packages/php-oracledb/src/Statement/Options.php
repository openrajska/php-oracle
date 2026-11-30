<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Statement;

use Rajska\Oracle\Database\Exceptions\UsageException;

/**
 * Options for one Execution and every Cursor and OUT value it produces.
 * Every null field uses the Connection's default from its ConnectionConfig.
 */
final readonly class Options
{
    /**
     * The largest `fetchSize`: a whole batch of rows is held in memory.
     */
    public const int MAX_FETCH_SIZE = 100_000;

    /**
     * @param ?int $fetchSize rows per Round trip, 1 to MAX_FETCH_SIZE
     * @param float|int|null $timeout seconds per Round trip, > 0
     *
     * @throws UsageException for a fetchSize outside 1 to MAX_FETCH_SIZE or a timeout that is not a positive number of seconds
     */
    public function __construct(
        public int | null $fetchSize = null,
        public float | int | null $timeout = null,
        public ValueMapping | null $values = null,
        public RowShape | null $rowShape = null,
        public KeyCase | null $keyCase = null,
    ) {
        if ($fetchSize !== null && ($fetchSize < 1 || $fetchSize > self::MAX_FETCH_SIZE)) {
            throw new UsageException('Options: fetchSize must be between 1 and ' . self::MAX_FETCH_SIZE . ", got $fetchSize.");
        }

        if ($timeout !== null && (! ($timeout > 0) || ! is_finite($timeout))) {
            throw new UsageException("Options: timeout must be a positive number of seconds or null, got $timeout.");
        }
    }
}
