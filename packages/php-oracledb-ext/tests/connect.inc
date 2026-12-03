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
    static $observer = null;
    $observer ??= connection(['standalone' => true]);
    $sql = <<<'SQL'
        select s.value
          from v$sesstat s
          join v$statname n on n.statistic# = s.statistic#
         where n.name = 'SQL*Net roundtrips to/from client'
           and s.sid = :sid
        SQL;
    $read = fn (): int => (int) $observer->query($sql, ['sid' => $sid], options())['cursor']->fetchBatch()[0]['VALUE'];

    $before = $read();
    $action();

    return $read() - $before;
}
