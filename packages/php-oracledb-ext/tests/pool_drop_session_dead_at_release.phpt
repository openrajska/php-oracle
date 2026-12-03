--TEST--
releases a Session killed after its last call without a throw and drops it from the Pool
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Connection;

$admin = connection(['standalone' => true]);
$admin->execute('drop table if exists dead_release_rows', [], options());
$admin->execute('create table dead_release_rows (id number(10) primary key, note varchar2(100))', [], options());
$admin->execute('insert into dead_release_rows (id) values (1)', [], options());
$releases = [
    'close()' => function (?Connection &$c): void {
        $c->close();
    },
    'the destructor' => function (?Connection &$c): void {
        $c = null;
    },
];

$pool = ['maxConnections' => 1];
connection($pool)->close();
foreach ($releases as $case => $release) {
    $connection = connection($pool);
    $session = session($connection);
    $connection->execute("update dead_release_rows set note = 'uncommitted' where id = 1", [], ['autocommit' => false] + options());
    kill($session);

    $release($connection);

    echo "$case: ", session(connection($pool)) === $session ? 'dead session handed out' : 'dead session dropped', PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
$admin = connection(['standalone' => true]);
// The server rolls back what a killed Session left on its own time.
$admin->execute('alter session set ddl_lock_timeout = 30', [], options());
$admin->execute('drop table if exists dead_release_rows', [], options());
?>
--EXPECT--
close(): dead session dropped
the destructor: dead session dropped
