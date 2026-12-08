--TEST--
takes one round trip to roll back
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$connection = connection(['standalone' => true]);
$connection->execute('create table rollback_rows (id number(10))', [], options());
$sid = sid($connection);
$connection->execute('insert into rollback_rows (id) values (1)', [], ['autocommit' => false] + options());

echo roundTrips($sid, $connection->rollback(...)), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists rollback_rows purge', [], options());
?>
--EXPECT--
1
