--TEST--
keeps the Connection usable after refusing a type altered since the Session described it
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$setup = connection(['standalone' => true]);
$setup->execute('create type altered_shape as object (a number)', [], options());
$connection = connection();
$connection->query('select altered_shape(1) from dual', [], options())['cursor']->fetchBatch();
$setup->execute('alter type altered_shape add attribute (b varchar2(10)) cascade', [], options());
try {
    $connection->query("select altered_shape(4, 'y') from dual", [], options())['cursor']->fetchBatch();
} catch (Exception $e) {
}

$rows = $connection->query('select 1 as one from dual', [], options())['cursor']->fetchBatch();

echo $e->kind, ', then ', $rows[0]['ONE'], PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop type if exists altered_shape force', [], options());
?>
--EXPECT--
database, then 1
