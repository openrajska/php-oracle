--TEST--
rolls back at release the transaction the server keeps open, whatever opened it
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';
require __DIR__ . '/binds.inc';

use Rajska\Oracle\Database\Binds\In;

$pool = ['maxConnections' => 1];
$open = ['autocommit' => false] + options();
endFirstLoans($pool);

releaseRows('release_rows');
$connection = connection($pool);
$connection->execute("update release_rows set note = 'open' where id = 1", [], $open);
$connection->close();
echo 'DML: ', releaseOutcome('release_rows'), PHP_EOL;

releaseRows('release_rows');
$connection = connection($pool);
$connection->execute("begin update release_rows set note = 'open' where id = 1; insert into release_rows (id) values (2); end;", [], $open);
$connection->close();
echo 'DML in a PL/SQL block: ', releaseOutcome('release_rows'), PHP_EOL;

releaseRows('release_rows');
$connection = connection($pool);
$connection->query('select id from release_rows where id = 1 for update', [], $open)['cursor']->fetchBatch();
$connection->close();
echo 'SELECT … FOR UPDATE: ', releaseOutcome('release_rows'), PHP_EOL;

releaseRows('release_rows');
$connection = connection($pool);
$connection->execute('lock table release_rows in exclusive mode', [], $open);
$connection->close();
echo 'LOCK TABLE: ', releaseOutcome('release_rows'), PHP_EOL;

releaseRows('release_rows');
$connection = connection($pool);
$connection->execute('set transaction read only', [], $open);
$connection->close();
echo 'SET TRANSACTION READ ONLY: ', releaseOutcome('release_rows'), PHP_EOL;

releaseRows('release_rows');
$connection = connection($pool);
$connection->executeMany('insert into release_rows (id) values (:id)', [['id' => 2], ['id' => 3]], $open);
$connection->close();
echo 'executeMany(): ', releaseOutcome('release_rows'), PHP_EOL;

releaseRows('release_rows');
$connection = connection($pool);
$connection->execute('update release_rows set note = dbms_lob.substr(:note, 10) where id = 1', ['note' => new In\Clob(str_repeat('x', 40_000))], $open);
$connection->close();
echo 'a DML with a LOB bind: ', releaseOutcome('release_rows'), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists release_rows', [], options());
?>
--EXPECT--
DML: rolled back
DML in a PL/SQL block: rolled back
SELECT … FOR UPDATE: rolled back
LOCK TABLE: rolled back
SET TRANSACTION READ ONLY: rolled back
executeMany(): rolled back
a DML with a LOB bind: rolled back
