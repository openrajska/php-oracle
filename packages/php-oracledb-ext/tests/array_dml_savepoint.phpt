--TEST--
takes one more round trip for the savepoint of an array dml inside a transaction
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$rows = array_map(fn (int $id): array => ['id' => $id], range(1, 100));
$connection = connection(['standalone' => true]);
$connection->execute('create table savepoint_rows (id number(10) primary key)', [], options());
$sid = sid($connection);

$trips = roundTrips($sid, fn () => $connection->executeMany('insert into savepoint_rows (id) values (:id)', $rows, ['autocommit' => false] + options()));

echo 'round trips: ', $trips, PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists savepoint_rows purge', [], options());
?>
--EXPECT--
round trips: 2
