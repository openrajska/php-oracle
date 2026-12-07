<?php

use Rajska\Oracle\Database\Extension\Connection;

function connection(array $pool = []): Connection
{
    return Connection::connect(
        [
            'dsn' => getenv('ORACLE_CONNECT_STRING') ?: 'localhost:1521/FREEPDB1',
            'user' => getenv('ORACLE_USER') ?: 'system',
            'password' => getenv('ORACLE_PASSWORD') ?: 'oracle',
            'proxyUser' => null,
            'walletLocation' => null,
            'walletPassword' => null,
            'configDir' => null,
            'connectTimeout' => 5000,
            'drcpConnectionClass' => null,
            'maxConnections' => 1,
            'acquireTimeout' => 5000,
            'pingInterval' => 60000,
            'statementCacheSize' => 20,
            'standalone' => false,
            ...$pool,
        ],
        [
            'tracing' => ['module' => null, 'action' => null, 'clientIdentifier' => null, 'clientInfo' => null],
            'callTimeout' => null,
        ],
    );
}

function options(): array
{
    return [
        'autocommit' => true,
        'timeout' => null,
        'fetchSize' => 100,
        'numbers' => 'exact',
        'temporals' => 'object',
        'lobs' => 'locator',
        'rowShape' => 'assoc',
        'keyCase' => 'native',
    ];
}

function sid(Connection $connection): int
{
    $sql = "select sys_context('userenv', 'sid') as sid from dual";

    return (int) $connection->query($sql, [], options())['cursor']->fetchBatch()[0]['SID'];
}

/**
 * Which Session is behind a Connection: `sid,serial#`, unique per logon (a
 * SID alone is reused by the next Session in its slot).
 */
function session(Connection $connection): string
{
    $sql = "select sid || ',' || serial# as id from v\$session where sid = sys_context('userenv', 'sid')";

    return $connection->query($sql, [], options())['cursor']->fetchBatch()[0]['ID'];
}

/**
 * Kills the Session `$session` (`sid,serial#`) as a DBA would: `immediate`
 * ends it at once, otherwise its next call gets ORA-00028 first.
 */
function kill(string $session, bool $immediate = true): void
{
    $dba = connection(['standalone' => true]);
    $dba->execute("alter system kill session '$session'" . ($immediate ? ' immediate' : ''), [], options());
    $dba->close();
}

/**
 * How many round trips the Session `$sid` makes while `$action` runs, read
 * from another Session so the reading costs it none.
 */
function roundTrips(int $sid, callable $action): int
{
    return statisticGrowth('SQL*Net roundtrips to/from client', $sid, $action);
}

/**
 * How many statements the Session `$sid` parses while `$action` runs, read
 * from another Session.
 */
function parses(int $sid, callable $action): int
{
    return statisticGrowth('parse count (total)', $sid, $action);
}

/**
 * How much the V$SESSTAT statistic `$name` of the Session `$sid` grows while
 * `$action` runs, read from another Session so the reading costs it nothing.
 */
function statisticGrowth(string $name, int $sid, callable $action): int
{
    static $observer = null;
    $observer ??= connection(['standalone' => true]);
    $sql = <<<'SQL'
        select s.value
          from v$sesstat s
          join v$statname n on n.statistic# = s.statistic#
         where n.name = :name
           and s.sid = :sid
        SQL;
    $read = fn (): int => (int) $observer->query($sql, ['name' => $name, 'sid' => $sid], options())['cursor']->fetchBatch()[0]['VALUE'];

    $before = $read();
    $action();

    return $read() - $before;
}

/**
 * Empties `$table`, created if missing, down to the single row (1, null) a
 * release test leaves a transaction open on.
 */
function releaseRows(string $table): void
{
    $observer = connection(['standalone' => true]);
    $observer->execute("create table if not exists $table (id number(10) primary key, note varchar2(100))", [], options());
    $observer->execute("delete from $table", [], options());
    $observer->execute("insert into $table (id) values (1)", [], options());
    $observer->close();
}

/**
 * What a release left in a table of releaseRows(), seen from another
 * Session: `still locked`, `rolled back` or `committed`.
 */
function releaseOutcome(string $table): string
{
    $observer = connection(['standalone' => true]);
    try {
        $observer->query("select id from $table where id = 1 for update nowait", [], options())['cursor']->fetchBatch();
    } catch (Rajska\Oracle\Database\Extension\Exception $e) {
        return 'still locked';
    }
    $rows = $observer->query("select id, note from $table order by id", [], options())['cursor']->fetchBatch();
    $observer->close();

    return $rows === [['ID' => 1, 'NOTE' => null]] ? 'rolled back' : 'committed';
}

/**
 * Lends the Pool's first `$sessions` Sessions once and takes them back, so a
 * test works on a later loan: the crate ends a Session's first loan with a
 * round trip of its own, which would drop a killed Session by itself and hide
 * a Session going back to the Pool.
 */
function endFirstLoans(array $pool, int $sessions = 1): void
{
    $loans = array_map(fn () => connection($pool), range(1, $sessions));
    foreach ($loans as $loan) {
        $loan->close();
    }
}
