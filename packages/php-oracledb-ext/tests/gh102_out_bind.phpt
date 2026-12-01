--TEST--
GH-102: a fatal error while execute() builds an OUT value makes the Connection Broken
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

namespace Rajska\Oracle\Database\Binds;

interface Bindable
{
}

namespace Rajska\Oracle\Database\Binds\Out;

final class Vector implements \Rajska\Oracle\Database\Binds\Bindable
{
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

$connection->execute(
    "begin :v := to_vector('[5,[1,3],[1.5,2.5]]', 5, float32, sparse); end;",
    ['v' => new \Rajska\Oracle\Database\Binds\Out\Vector()],
    options(),
);
?>
--EXPECTF--
Fatal error: Cannot redeclare function twice() %s
connection_lost: Connection is broken: %s
