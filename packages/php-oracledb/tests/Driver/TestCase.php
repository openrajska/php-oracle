<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver;

use Override;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Contracts\Driver\Manager;
use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\Driver\ExtensionManager;
use Rajska\Oracle\Database\Driver\Options;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\TestCase as BaseTestCase;

/**
 * The tests of the Driver contract, the seam every backend implements:
 * `new ExtensionManager()->connect($config)`.
 */
abstract class TestCase extends BaseTestCase
{
    /** @var list<Session> */
    private array $connections = [];

    private static int $pools = 0;

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];
        parent::tearDown();
    }

    public function driver(): Manager
    {
        return new ExtensionManager();
    }

    /**
     * A standalone Session, closed after the test, as Laravel purges its
     * connections between tests; named arguments override config fields.
     */
    public function session(mixed ...$fields): Session
    {
        $connection = $this->driver()->connect(self::config(...['standalone' => true, ...$fields]));
        $this->connections[] = $connection;

        return $connection;
    }

    /**
     * Config fields that give a test a Pool of its own (session() is
     * standalone otherwise): a Pool lives as long as the process, so one
     * test's Sessions would otherwise be another's. Only `connectTimeout`
     * changes, by a millisecond per call.
     *
     * @return array{standalone: false, connectTimeout: float}
     */
    public static function ownPool(): array
    {
        return ['standalone' => false, 'connectTimeout' => 30 + ++self::$pools / 1000];
    }

    public static function options(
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
    public static function cursor(Session $connection, string $sql, array $binds = [], Options | null $options = null): Cursor
    {
        $cursor = $connection->execute($sql, $binds, $options ?? self::options())->cursor();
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
    public static function rows(Session $connection, string $sql, array $binds = [], Options | null $options = null): array
    {
        $cursor = self::cursor($connection, $sql, $binds, $options);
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
    public static function value(Session $connection, string $sql, array $binds = []): mixed
    {
        $cursor = self::cursor($connection, $sql, $binds, self::options(autocommit: false));
        $rows = $cursor->fetchBatch();
        $cursor->close();
        self::assertNotSame([], $rows, "No row: $sql");

        return array_values($rows[0])[0];
    }

    public static function sid(Session $connection): int
    {
        $sid = self::value($connection, "select sys_context('userenv', 'sid') from dual");
        self::assertIsString($sid);

        return (int) $sid;
    }

    /**
     * A decoded JSON value with its object keys sorted at every level: the
     * server does not keep their order.
     */
    public static function sortedKeys(mixed $value): mixed
    {
        if (! \is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortedKeys(...), $value);
    }

    /**
     * How many server cursors the Session holds open whose SQL contains
     * $marker, in any case: PL/SQL upper-cases the static SQL it opens.
     */
    public function openCursors(Session $connection, string $marker): int
    {
        $count = $this->otherSession()->select(
            "select count(*) from v\$open_cursor where sid = :sid and cursor_type = 'OPEN' and instr(upper(sql_text), upper(:marker)) > 0",
            ['sid' => self::sid($connection), 'marker' => $marker],
        )->value();
        self::assertIsInt($count);

        return $count;
    }
}
