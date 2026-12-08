--TEST--
should be able to read a Cursor whose Connection is gone
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$observer = connection(['standalone' => true]);
$observer->execute('drop table if exists cursor_read_rows', [], options());
$observer->execute('create table cursor_read_rows (id number(10) primary key, note varchar2(100))', [], options());
$observer->execute('insert into cursor_read_rows (id) values (1)', [], options());
$open = ['autocommit' => false, 'fetchSize' => 2] + options();
$connection = connection();
$connection->execute("update cursor_read_rows set note = 'uncommitted' where id = 1", [], $open);
$cursor = $connection->query('select level as n from dual connect by level <= 5', [], $open)['cursor'];
unset($connection);

$rows = [...$cursor->fetchBatch(), ...$cursor->fetchBatch(), ...$cursor->fetchBatch()];

echo implode(', ', array_column($rows, 'N')), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists cursor_read_rows', [], options());
?>
--EXPECT--
1, 2, 3, 4, 5
