--TEST--
should not be able to read a type altered since the Session described it on a later try either
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$setup = connection(['standalone' => true]);
$setup->execute('create type altered_point as object (a number)', [], options());
$connection = connection();
$connection->query('select altered_point(1) from dual', [], options())['cursor']->fetchBatch();
$setup->execute('alter type altered_point add attribute (b varchar2(10)) cascade', [], options());
try {
    $connection->query("select altered_point(4, 'y') from dual", [], options())['cursor']->fetchBatch();
} catch (Exception $e) {
}

try {
    $connection->query("select altered_point(4, 'y') from dual", [], options())['cursor']->fetchBatch();
} catch (Exception $again) {
    echo $again->kind, ', code ', $again->getCode(), ': ', $again->getMessage(), PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop type if exists altered_point force', [], options());
?>
--EXPECTF--
database, code 0: database object type %s.ALTERED_POINT has changed since this connection described it
