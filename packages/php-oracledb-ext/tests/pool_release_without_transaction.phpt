--TEST--
makes no round trip to release a session with no transaction open
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Connection;

$manual = ['autocommit' => false] + options();
$work = [
    'no call' => fn (Connection $c) => null,
    'a query' => fn (Connection $c) => $c->query('select id from idle_release_rows', [], options())['cursor']->fetchBatch(),
    'a dml under autocommit' => fn (Connection $c) => $c->execute('insert into idle_release_rows (id) values (2)', [], options()),
    'a block under autocommit' => fn (Connection $c) => $c->execute("begin update idle_release_rows set note = 'block' where id = 1; end;", [], options()),
    'a select for update under autocommit' => fn (Connection $c) => $c->query('select id from idle_release_rows for update', [], options())['cursor']->fetchBatch(),
    'a commit' => function (Connection $c) use ($manual): void {
        $c->execute('insert into idle_release_rows (id) values (3)', [], $manual);
        $c->commit();
    },
    'a rollback' => function (Connection $c) use ($manual): void {
        $c->execute('insert into idle_release_rows (id) values (4)', [], $manual);
        $c->rollback();
    },
];
// The crate ends a Session's first loan with a round trip of its own, so
// the first loan sets up the table and the measured ones come after it.
$setup = connection();
$setup->execute('create table idle_release_rows (id number(10), note varchar2(100))', [], options());
$setup->execute('insert into idle_release_rows (id) values (1)', [], options());
$setup->close();

foreach ($work as $case => $run) {
    $connection = connection();
    $sid = sid($connection);
    $run($connection);

    echo $case, ': ', roundTrips($sid, $connection->close(...)), PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists idle_release_rows purge', [], options());
?>
--EXPECT--
no call: 0
a query: 0
a dml under autocommit: 0
a block under autocommit: 0
a select for update under autocommit: 0
a commit: 0
a rollback: 0
