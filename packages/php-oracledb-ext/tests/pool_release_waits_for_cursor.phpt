--TEST--
waits for a live Cursor to release the Session and rolls back once it is freed
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$observer = connection(['standalone' => true]);
$observer->execute('drop table if exists cursor_release_rows', [], options());
$observer->execute('create table cursor_release_rows (id number(10) primary key, note varchar2(100))', [], options());
$observer->execute('insert into cursor_release_rows (id) values (1)', [], options());
$locked = function () use ($observer): string {
    try {
        $observer->query('select id from cursor_release_rows where id = 1 for update nowait', [], options())['cursor']->fetchBatch();

        return 'unlocked';
    } catch (Exception $e) {
        return 'locked';
    }
};
$open = ['autocommit' => false, 'fetchSize' => 2] + options();
$connection = connection();
$connection->execute("update cursor_release_rows set note = 'uncommitted' where id = 1", [], $open);
$cursor = $connection->query('select level as n from dual connect by level <= 5', [], $open)['cursor'];

unset($connection);

echo 'while the cursor lives: ', $locked(), PHP_EOL;
$rows = [...$cursor->fetchBatch(), ...$cursor->fetchBatch(), ...$cursor->fetchBatch()];
echo 'rows: ', implode(', ', array_column($rows, 'N')), PHP_EOL;
unset($cursor);
echo 'once it is freed: ', $locked(), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists cursor_release_rows', [], options());
?>
--EXPECT--
while the cursor lives: locked
rows: 1, 2, 3, 4, 5
once it is freed: unlocked
