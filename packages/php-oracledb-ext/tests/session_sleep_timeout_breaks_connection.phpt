--TEST--
marks the Connection broken when the call timeout runs out during a server sleep
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$connection = connection();
try {
    $connection->execute('begin dbms_session.sleep(3); end;', [], ['timeout' => 500] + options());
} catch (Exception $e) {
}

try {
    $connection->execute('select 1 from dual', [], options());
} catch (Exception $next) {
    echo $next->kind, ': ', $next->getMessage(), PHP_EOL;
}
?>
--EXPECT--
connection_lost: Connection is broken: Call timeout of 500 ms exceeded. The server did not stop the call, so the Session is lost.
