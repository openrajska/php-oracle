--TEST--
rolls back at release whatever the server keeps open and never commits
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';
require __DIR__ . '/binds.inc';

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Extension\Connection;
use Rajska\Oracle\Database\Extension\Exception;

$observer = connection(['standalone' => true]);
$observer->execute('drop table if exists release_rows', [], options());
$observer->execute('create table release_rows (id number(10) primary key, note varchar2(100))', [], options());

$open = ['autocommit' => false] + options();
$lock = fn (Connection $c) => $c->execute("update release_rows set note = 'open' where id = 1", [], $open);
$failing = function (callable $call): void {
    try {
        $call();
    } catch (Exception $e) {
    }
};
$work = [
    'DML' => $lock,
    'DML in a PL/SQL block' => fn (Connection $c) => $c->execute("begin update release_rows set note = 'open' where id = 1; insert into release_rows (id) values (2); end;", [], $open),
    'SELECT … FOR UPDATE' => fn (Connection $c) => $c->query('select id from release_rows where id = 1 for update', [], $open)['cursor']->fetchBatch(),
    'LOCK TABLE' => fn (Connection $c) => $c->execute('lock table release_rows in exclusive mode', [], $open),
    'SET TRANSACTION READ ONLY' => fn (Connection $c) => $c->execute('set transaction read only', [], $open),
    'executeMany()' => fn (Connection $c) => $c->executeMany('insert into release_rows (id) values (:id)', [['id' => 2], ['id' => 3]], $open),
    'executeMany() with a failing row, after a DML' => function (Connection $c) use ($lock, $open, $failing): void {
        $lock($c);
        $failing(fn () => $c->executeMany('insert into release_rows (id) values (:id)', [['id' => 2], ['id' => 1]], $open));
    },
    'a failed execute, after a DML' => function (Connection $c) use ($lock, $open, $failing): void {
        $lock($c);
        $failing(fn () => $c->execute('insert into release_rows (id) values (1)', [], $open));
    },
    'a query, after a DML' => function (Connection $c) use ($lock, $open): void {
        $lock($c);
        $c->query('select id from release_rows', [], $open)['cursor']->fetchBatch();
    },
    'DBMS_OUTPUT calls, after a DML' => function (Connection $c) use ($lock, $open): void {
        $lock($c);
        $c->execute("begin dbms_output.enable(null); dbms_output.put_line('line'); end;", [], $open);
        $c->execute('begin dbms_output.disable; end;', [], $open);
    },
    'a DML with a LOB bind' => fn (Connection $c) => $c->execute('update release_rows set note = dbms_lob.substr(:note, 10) where id = 1', ['note' => new In\Clob(str_repeat('x', 40_000))], $open),
    'a LOB write, after a DML' => function (Connection $c) use ($lock, $open): void {
        $lock($c);
        $c->query('select dbms_lob.getlength(:text) as n from dual', ['text' => new In\Clob(str_repeat('x', 40_000))], $open)['cursor']->fetchBatch();
    },
];
$releases = [
    'close()' => [[], function (?Connection &$c): void {
        $c->close();
    }],
    'destroying the Connection' => [[], function (?Connection &$c): void {
        $c = null;
    }],
    'close() of a standalone Connection' => [['standalone' => true], function (?Connection &$c): void {
        $c->close();
    }],
];

$pool = ['maxConnections' => 1];
connection($pool)->close();
foreach ($releases as $releaseName => [$fields, $release]) {
    foreach ($work as $workName => $leaveOpen) {
        $observer->execute('delete from release_rows', [], options());
        $observer->execute('insert into release_rows (id) values (1)', [], options());
        $connection = connection($fields + $pool);
        $leaveOpen($connection);

        $release($connection);

        try {
            $observer->query('select id from release_rows where id = 1 for update nowait', [], options())['cursor']->fetchBatch();
            $locked = false;
        } catch (Exception $e) {
            $locked = true;
        }
        $rows = $observer->query('select id, note from release_rows order by id', [], options())['cursor']->fetchBatch();
        $state = $locked ? 'still locked' : ($rows === [['ID' => 1, 'NOTE' => null]] ? 'rolled back' : 'committed');
        echo "$workName, $releaseName: $state", PHP_EOL;
    }
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists release_rows', [], options());
?>
--EXPECT--
DML, close(): rolled back
DML in a PL/SQL block, close(): rolled back
SELECT … FOR UPDATE, close(): rolled back
LOCK TABLE, close(): rolled back
SET TRANSACTION READ ONLY, close(): rolled back
executeMany(), close(): rolled back
executeMany() with a failing row, after a DML, close(): rolled back
a failed execute, after a DML, close(): rolled back
a query, after a DML, close(): rolled back
DBMS_OUTPUT calls, after a DML, close(): rolled back
a DML with a LOB bind, close(): rolled back
a LOB write, after a DML, close(): rolled back
DML, destroying the Connection: rolled back
DML in a PL/SQL block, destroying the Connection: rolled back
SELECT … FOR UPDATE, destroying the Connection: rolled back
LOCK TABLE, destroying the Connection: rolled back
SET TRANSACTION READ ONLY, destroying the Connection: rolled back
executeMany(), destroying the Connection: rolled back
executeMany() with a failing row, after a DML, destroying the Connection: rolled back
a failed execute, after a DML, destroying the Connection: rolled back
a query, after a DML, destroying the Connection: rolled back
DBMS_OUTPUT calls, after a DML, destroying the Connection: rolled back
a DML with a LOB bind, destroying the Connection: rolled back
a LOB write, after a DML, destroying the Connection: rolled back
DML, close() of a standalone Connection: rolled back
DML in a PL/SQL block, close() of a standalone Connection: rolled back
SELECT … FOR UPDATE, close() of a standalone Connection: rolled back
LOCK TABLE, close() of a standalone Connection: rolled back
SET TRANSACTION READ ONLY, close() of a standalone Connection: rolled back
executeMany(), close() of a standalone Connection: rolled back
executeMany() with a failing row, after a DML, close() of a standalone Connection: rolled back
a failed execute, after a DML, close() of a standalone Connection: rolled back
a query, after a DML, close() of a standalone Connection: rolled back
DBMS_OUTPUT calls, after a DML, close() of a standalone Connection: rolled back
a DML with a LOB bind, close() of a standalone Connection: rolled back
a LOB write, after a DML, close() of a standalone Connection: rolled back
