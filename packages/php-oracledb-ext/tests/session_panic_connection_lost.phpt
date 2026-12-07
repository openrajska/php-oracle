--TEST--
turns a panic into a connection lost error
--SKIPIF--
<?php
require __DIR__ . '/skipif.inc';

try {
    connection(['standalone' => true])->execute('/* oracledb: panic */ select 1 from dual', [], options());
    die('skip the panic hook exists only in debug builds');
} catch (Rajska\Oracle\Database\Extension\Exception $e) {
}
?>
--CAPTURE_STDIO--
STDIN STDOUT
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$connection = connection();

try {
    $connection->execute('/* oracledb: panic */ select 1 from dual', [], options());
} catch (Exception $panic) {
    echo $panic->kind, ', code ', $panic->getCode(), ': ', $panic->getMessage(), PHP_EOL;
}
?>
--EXPECTF--
connection_lost, code 0: internal error in oracledb: %s
