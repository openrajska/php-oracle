--TEST--
should not be able to give a Session that panicked to the next connect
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

$pool = ['maxConnections' => 1];
// The crate ends a Session's first loan with a round trip of its own, which
// would hide a Session going back to the Pool: panic on a later loan.
connection($pool)->close();
$connection = connection($pool);
$session = session($connection);
try {
    $connection->execute('/* oracledb: panic */ select 1 from dual', [], options());
} catch (Exception $e) {
}

$connection->close();

echo session(connection($pool)) === $session ? 'session handed out' : 'session dropped', PHP_EOL;
?>
--EXPECT--
session dropped
