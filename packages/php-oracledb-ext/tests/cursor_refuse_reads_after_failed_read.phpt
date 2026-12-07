--TEST--
should not be able to read a Cursor after a read that failed, every later read repeating its error
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$setup = connection(['standalone' => true]);
$setup->execute('create json collection table failed_read_docs tablespace users', [], options());
$setup->execute('insert into failed_read_docs values (\'{"name": "first"}\')', [], options());
$connection = connection();
$cursor = $connection->query(
    "select level n, case when level = 5 then (select data from failed_read_docs) else json('{}') end doc from dual connect by level <= 10",
    [],
    ['fetchSize' => 3] + options(),
)['cursor'];
$cursor->fetchBatch();
try {
    $cursor->fetchBatch();
} catch (Exception $e) {
}

foreach (['the next read', 'the read after it'] as $read) {
    try {
        $cursor->fetchBatch();
    } catch (Exception $e) {
        echo "$read: ", $e->kind, ': ', $e->getMessage(), PHP_EOL;
    }
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists failed_read_docs', [], options());
?>
--EXPECTF--
the next read: usage: This Cursor stopped at an error and cannot be read any further: A JSON value holds an OSON id%s
the read after it: usage: This Cursor stopped at an error and cannot be read any further: A JSON value holds an OSON id%s
