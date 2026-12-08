<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver;

use Override;
use Rajska\Oracle\Database\Contracts\Driver\Manager;
use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\Driver\ExtensionManager;
use Rajska\Oracle\Database\Tests\TestCase as BaseTestCase;

/**
 * The tests of the Driver contract, the seam every backend implements:
 * `new ExtensionManager()->connect($config)`.
 */
abstract class TestCase extends BaseTestCase
{
    use InteractsWithConnectConfig;
    use InteractsWithSessions;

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

    /**
     * How many server cursors the Session holds open whose SQL contains
     * $marker, in any case: PL/SQL upper-cases the static SQL it opens.
     */
    public function openCursors(Session $connection, string $marker): int
    {
        $count = $this->otherSession()->select(
            "select count(*) from v\$open_cursor where sid = :sid and cursor_type = 'OPEN' and instr(upper(sql_text), upper(:marker)) > 0",
            ['sid' => $this->sid($connection), 'marker' => $marker],
        )->value();
        self::assertIsInt($count);

        return $count;
    }
}
