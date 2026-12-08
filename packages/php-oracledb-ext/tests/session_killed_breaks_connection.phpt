--TEST--
marks the Connection broken once a call finds its Session killed
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

function failure(callable $call): ?Exception
{
    try {
        $call();

        return null;
    } catch (Exception $e) {
        return $e;
    }
}

$pool = ['maxConnections' => 1];
connection($pool)->close();
foreach (['kill immediate' => true, 'kill' => false] as $case => $immediate) {
    $connection = connection($pool);
    $cursor = $connection->query('select level as n from dual connect by level <= 5', [], ['fetchSize' => 2] + options())['cursor'];
    kill(session($connection), $immediate);
    $later = [
        'execute()' => fn () => $connection->execute('select 1 from dual', [], options()),
        'commit()' => $connection->commit(...),
        'rollback()' => $connection->rollback(...),
        'serverVersion()' => $connection->serverVersion(...),
        'trace()' => fn () => $connection->trace(['module' => 'broken', 'action' => null, 'clientIdentifier' => null, 'clientInfo' => null]),
        'fetchBatch()' => $cursor->fetchBatch(...),
        'columns()' => $cursor->columns(...),
    ];

    $lost = failure(fn () => $connection->query('select 1 from dual', [], options())['cursor']->fetchBatch());

    echo "$case: ", $lost->kind, str_starts_with($lost->getMessage(), 'Connection is broken: ') ? ', already broken' : '', PHP_EOL;
    foreach ($later as $call => $run) {
        $broken = failure($run);
        echo "  then $call: ", $broken?->kind, $broken?->getMessage() === 'Connection is broken: ' . $lost->getMessage() ? ', broken' : ', not broken', PHP_EOL;
    }
    $cursor->close();
    $connection->close();
}
?>
--EXPECT--
kill immediate: connection_lost
  then execute(): connection_lost, broken
  then commit(): connection_lost, broken
  then rollback(): connection_lost, broken
  then serverVersion(): connection_lost, broken
  then trace(): connection_lost, broken
  then fetchBatch(): connection_lost, broken
  then columns(): connection_lost, broken
kill: connection_lost
  then execute(): connection_lost, broken
  then commit(): connection_lost, broken
  then rollback(): connection_lost, broken
  then serverVersion(): connection_lost, broken
  then trace(): connection_lost, broken
  then fetchBatch(): connection_lost, broken
  then columns(): connection_lost, broken
