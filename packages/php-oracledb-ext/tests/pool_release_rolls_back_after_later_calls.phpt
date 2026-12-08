--TEST--
rolls back at release a transaction later calls left open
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

releaseRows('later_release_rows');
$connection = connection($pool);
$connection->execute("update later_release_rows set note = 'open' where id = 1", [], $open);
$connection->query('select id from later_release_rows', [], $open)['cursor']->fetchBatch();
$connection->close();
echo 'a query: ', releaseOutcome('later_release_rows'), PHP_EOL;

releaseRows('later_release_rows');
$connection = connection($pool);
$connection->execute("update later_release_rows set note = 'open' where id = 1", [], $open);
$connection->execute("begin dbms_output.enable(null); dbms_output.put_line('line'); end;", [], $open);
$connection->execute('begin dbms_output.disable; end;', [], $open);
$connection->close();
echo 'DBMS_OUTPUT calls: ', releaseOutcome('later_release_rows'), PHP_EOL;

releaseRows('later_release_rows');
$connection = connection($pool);
$connection->execute("update later_release_rows set note = 'open' where id = 1", [], $open);
$connection->query('select dbms_lob.getlength(:text) as n from dual', ['text' => new In\Clob(str_repeat('x', 40_000))], $open)['cursor']->fetchBatch();
$connection->close();
echo 'a LOB write: ', releaseOutcome('later_release_rows'), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists later_release_rows', [], options());
?>
--EXPECT--
a query: rolled back
DBMS_OUTPUT calls: rolled back
a LOB write: rolled back
