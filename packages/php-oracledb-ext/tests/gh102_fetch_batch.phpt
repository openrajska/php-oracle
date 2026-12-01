--TEST--
GH-102: a fatal error while fetchBatch() builds the rows makes the Connection Broken
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php

namespace Rajska\Oracle\Database\DataType;

final class SparseVector
{
    public static function fromDriver(int $dimensions, array $values): self
    {
        eval('function twice() {} function twice() {}');
    }
}

namespace Test;

require __DIR__ . '/connect.inc';

$connection = connection();

register_shutdown_function(function () use ($connection): void {
    try {
        $connection->execute('select 1 from dual', [], options());
    } catch (\Rajska\Oracle\Database\Extension\Exception $e) {
        echo $e->kind, ': ', $e->getMessage(), PHP_EOL;
    }
});

$result = $connection->query(
    "select to_vector('[5,[1,3],[1.5,2.5]]', 5, float32, sparse) v from dual",
    [],
    options(),
);
$result['cursor']->fetchBatch();
?>
--EXPECTF--
Fatal error: Cannot redeclare function twice() %s
connection_lost: Connection is broken: %s
