<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests;

use Override;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Oracle;

/**
 * What a test asks of the database besides the code under test: the
 * Connection it creates its objects through, and another Session to watch
 * from, as Laravel's InteractsWithDatabase gives a test its assertions.
 */
trait InteractsWithDatabase
{
    /** The Session the tests create and seed their objects through. */
    private static Connection | null $schema = null;

    /** The Session the test watches from: another user of the database. */
    private Connection | null $otherSession = null;

    /**
     * The Connection the test creates and seeds its objects through: one
     * standalone Session per process. Its DDL waits for a Session a previous
     * test killed, while Oracle rolls that transaction back and holds the
     * table.
     */
    public function schema(): Connection
    {
        if (! self::$schema instanceof Connection) {
            self::$schema = Oracle::connect(self::config(standalone: true));
            self::$schema->run('alter session set ddl_lock_timeout = 10');
        }

        return self::$schema;
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->otherSession?->close();
        $this->otherSession = null;
        parent::tearDown();
    }

    /**
     * Another Session, as a second user sees the database: committed rows
     * only.
     */
    public function otherSession(): Connection
    {
        return $this->otherSession ??= Oracle::connect(self::config(standalone: true));
    }

    /**
     * Whether another transaction holds the row: `FOR UPDATE NOWAIT` fails
     * with ORA-00054. Under Autocommit the query keeps no lock itself.
     */
    public function locked(string $table, int $id): bool
    {
        try {
            $this->otherSession()->select("select id from $table where id = :id for update nowait", ['id' => $id])->all();

            return false;
        } catch (QueryException $queryException) {
            return $queryException->getCode() === 54 ? true : throw $queryException;
        }
    }

    /**
     * Kills a Session as a DBA would: `immediate` ends it at once, otherwise
     * its next call gets ORA-00028 first.
     */
    public function kill(int $sid, bool $immediate = true): void
    {
        $serial = $this->otherSession()->select('select serial# from v$session where sid = :sid', ['sid' => $sid])->value();
        \assert(\is_int($serial));
        $this->otherSession()->run("alter system kill session '$sid,$serial'" . ($immediate ? ' immediate' : ''));
    }
}
