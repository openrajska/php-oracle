<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional;

use Override;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Oracle;
use Rajska\Oracle\Database\Tests\TestCase as BaseTestCase;

/**
 * The tests of Core's public API, as an application uses it:
 * `Oracle::connect($config)`.
 */
abstract class TestCase extends BaseTestCase
{
    /** @var list<Connection> */
    private array $connections = [];

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];
        parent::tearDown();
    }

    /**
     * A standalone Connection to the process's schema, closed after the
     * test: no Session outlives the test, as Laravel purges its connections
     * between tests. Named arguments override config fields; a test of the
     * Pool passes `standalone: false`.
     */
    public function connect(mixed ...$fields): Connection
    {
        $connection = Oracle::connect(self::config(...['standalone' => true, ...$fields]));
        $this->connections[] = $connection;

        return $connection;
    }

    public static function sid(Connection $connection): int
    {
        $sid = $connection->select("select sys_context('userenv', 'sid') from dual")->value();
        self::assertIsString($sid);

        return (int) $sid;
    }

    /**
     * The server cursors open in the Session of $connection whose SQL holds
     * $marker, read from V$OPEN_CURSOR by another Session. Reading the SID
     * first sends the closes the client queued for the next Round trip. The
     * Statement cache keeps a closed cursor open on the server: measure a
     * Connection with `statementCacheSize: 0`.
     */
    public function openCursors(Connection $connection, string $marker): int
    {
        $count = $this->otherSession()->select(
            "select count(*) from v\$open_cursor where sid = :sid and cursor_type = 'OPEN' and instr(sql_text, :marker) > 0",
            ['sid' => self::sid($connection), 'marker' => $marker],
        )->value();
        self::assertIsInt($count);

        return $count;
    }
}
