--TEST--
rolls back the transaction of a gone Connection once its last Cursor is freed
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$observer = connection(['standalone' => true]);
$observer->execute('drop table if exists cursor_freed_rows', [], options());
$observer->execute('create table cursor_freed_rows (id number(10) primary key, note varchar2(100))', [], options());
$observer->execute('insert into cursor_freed_rows (id) values (1)', [], options());
$open = ['autocommit' => false, 'fetchSize' => 2] + options();
$connection = connection();
$connection->execute("update cursor_freed_rows set note = 'uncommitted' where id = 1", [], $open);
$cursor = $connection->query('select level as n from dual connect by level <= 5', [], $open)['cursor'];
unset($connection);

unset($cursor);

try {
    $observer->query('select id from cursor_freed_rows where id = 1 for update nowait', [], options())['cursor']->fetchBatch();
    echo 'unlocked', PHP_EOL;
} catch (Exception $e) {
    echo 'locked', PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists cursor_freed_rows', [], options());
?>
--EXPECT--
unlocked
