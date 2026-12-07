--TEST--
takes one round trip to commit
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$connection = connection(['standalone' => true]);
$connection->execute('create table commit_rows (id number(10))', [], options());
$sid = sid($connection);
$connection->execute('insert into commit_rows (id) values (1)', [], ['autocommit' => false] + options());

echo roundTrips($sid, $connection->commit(...)), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists commit_rows purge', [], options());
?>
--EXPECT--
1
