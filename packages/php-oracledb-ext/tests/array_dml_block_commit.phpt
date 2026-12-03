--TEST--
takes one more round trip to commit an array dml of a block under autocommit
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$insert = 'insert into block_rows (id) values (:id)';
$block = "begin $insert; end;";
$ids = fn (int $from): array => array_map(fn (int $id): array => ['id' => $id], range($from, $from + 99));
$connection = connection(['standalone' => true]);
$connection->execute('create table block_rows (id number(10) primary key)', [], options());
$sid = sid($connection);
$connection->executeMany($insert, [['id' => 1]], options());
$connection->executeMany($block, [['id' => 2]], options());

$dml = roundTrips($sid, fn () => $connection->executeMany($insert, $ids(100), options()));
$plsql = roundTrips($sid, fn () => $connection->executeMany($block, $ids(200), options()));

$committed = connection(['standalone' => true])->query('select count(*) as n from block_rows', [], options())['cursor']->fetchBatch()[0]['N'];
echo 'dml: ', $dml, PHP_EOL;
echo 'block: ', $plsql, PHP_EOL;
echo 'committed: ', $committed, PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists block_rows purge', [], options());
?>
--EXPECT--
dml: 1
block: 2
committed: 202
