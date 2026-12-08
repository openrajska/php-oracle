--TEST--
should not be able to give a Session whose call timed out during a server sleep to the next connect
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$pool = ['maxConnections' => 1];
endFirstLoans($pool);
$connection = connection($pool);
$session = session($connection);
try {
    $connection->execute('begin dbms_session.sleep(3); end;', [], ['timeout' => 500] + options());
} catch (Exception $e) {
    echo $e->kind, PHP_EOL;
}

$connection->close();

echo session(connection($pool)) === $session ? 'session handed out' : 'session dropped', PHP_EOL;
?>
--EXPECT--
timeout
session dropped
