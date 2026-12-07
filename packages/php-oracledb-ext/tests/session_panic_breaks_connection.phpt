--TEST--
marks the Connection broken after a panic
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
}

try {
    $connection->execute('select 1 from dual', [], options());
} catch (Exception $next) {
    echo $next->kind, ': ', $next->getMessage() === 'Connection is broken: ' . $panic->getMessage() ? 'broken' : $next->getMessage(), PHP_EOL;
}
?>
--EXPECT--
connection_lost: broken
