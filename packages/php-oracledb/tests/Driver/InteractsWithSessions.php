<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver;

use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Contracts\Driver\Locator;
use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\Driver\Options;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;

/**
 * What a Driver test reads through a Session besides the code under test:
 * Options with defaults, a query's Cursor, its rows or its first value, and
 * the contents of a LOB Locator.
 */
trait InteractsWithSessions
{
    public function options(
        int $fetchSize = 100,
        bool $autocommit = true,
        float | int | null $timeout = null,
        ValueMapping $values = new ValueMapping(),
        RowShape $rowShape = RowShape::Assoc,
        KeyCase $keyCase = KeyCase::Native,
    ): Options {
        return new Options(
            autocommit: $autocommit,
            timeout: $timeout,
            fetchSize: $fetchSize,
            values: $values,
            rowShape: $rowShape,
            keyCase: $keyCase,
        );
    }

    /**
     * @param array<string, mixed> $binds
     */
    public function cursor(Session $connection, string $sql, array $binds = [], Options | null $options = null): Cursor
    {
        $cursor = $connection->execute($sql, $binds, $options ?? $this->options())->cursor();
        self::assertNotNull($cursor, "Not a query: $sql");

        return $cursor;
    }

    /**
     * @param array<string, mixed> $binds
     *
     * @return list<array<int|string, mixed>>
     *
     * @phpstan-impure
     */
    public function rows(Session $connection, string $sql, array $binds = [], Options | null $options = null): array
    {
        $cursor = $this->cursor($connection, $sql, $binds, $options);
        $rows = [];
        while (($batch = $cursor->fetchBatch()) !== []) {
            array_push($rows, ...$batch);
        }
        $cursor->close();

        return $rows;
    }

    /**
     * The first column of the first row of a query. It runs without
     * Autocommit, so reading never commits the test's open work.
     *
     * @param array<string, mixed> $binds
     */
    public function value(Session $connection, string $sql, array $binds = []): mixed
    {
        $cursor = $this->cursor($connection, $sql, $binds, $this->options(autocommit: false));
        $rows = $cursor->fetchBatch();
        $cursor->close();
        self::assertNotSame([], $rows, "No row: $sql");

        return array_values($rows[0])[0];
    }

    public function sid(Session $connection): int
    {
        $sid = $this->value($connection, "select sys_context('userenv', 'sid') from dual");
        self::assertIsString($sid);

        return (int) $sid;
    }

    /**
     * A decoded JSON value with its object keys sorted at every level: the
     * server does not keep their order.
     */
    public function sortedKeys(mixed $value): mixed
    {
        if (! \is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->sortedKeys(...), $value);
    }

    /**
     * Every chunk of a LOB Locator, from where its reads stand.
     */
    public function read(mixed $lob): string
    {
        self::assertInstanceOf(Locator::class, $lob);
        $contents = '';
        while (($chunk = $lob->readChunk()) !== '') {
            $contents .= $chunk;
        }

        return $contents;
    }

    /**
     * The rows with each LOB read to its contents, and contents longer than
     * 1 KiB replaced by their MD5, so that rows compare readably.
     *
     * @param list<array<int|string, mixed>> $rows
     *
     * @return list<array<int|string, mixed>>
     */
    public function comparable(array $rows): array
    {
        return array_map(fn (array $row): array => array_map(function (mixed $value): mixed {
            $value = $value instanceof Locator ? $this->read($value) : $value;

            return \is_string($value) && \strlen($value) > 1024 ? md5($value) : $value;
        }, $row), $rows);
    }
}
