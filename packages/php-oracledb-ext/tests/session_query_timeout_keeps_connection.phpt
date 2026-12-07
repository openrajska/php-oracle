--TEST--
keeps the Connection usable after a query over the call timeout
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$setup = connection(['standalone' => true]);
$setup->execute('create table timeout_bulk (id number(10) primary key)', [], options());
$setup->execute('insert into timeout_bulk (id) select level from dual connect by level <= 10000', [], options());
$connection = connection();
try {
    $connection->query('select count(*) from timeout_bulk a, timeout_bulk b', [], ['timeout' => 500] + options())['cursor']->fetchBatch();
} catch (Exception $e) {
}

$rows = $connection->query('select 1 as one from dual', [], options())['cursor']->fetchBatch();

echo $e->kind, ', then ', $rows[0]['ONE'], PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists timeout_bulk', [], options());
?>
--EXPECT--
timeout, then 1
