--TEST--
describes an object type with round trips only on its first use in a session
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php

namespace Rajska\Oracle\Database\Binds;

interface Bindable
{
}

namespace Rajska\Oracle\Database\Binds\In;

final class Collection implements \Rajska\Oracle\Database\Binds\Bindable
{
    public function __construct(public string $name, public ?array $value)
    {
    }
}

namespace Rajska\Oracle\Database\Binds\Out;

final class Collection implements \Rajska\Oracle\Database\Binds\Bindable
{
    public function __construct(public string $name)
    {
    }
}

namespace Test;

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Extension\Connection;

require __DIR__ . '/connect.inc';

function echoes(Connection $connection, string $type): void
{
    $binds = ['i' => new In\Collection($type, [[1], []]), 'o' => new Out\Collection($type)];

    $connection->execute('begin :o := :i; end;', $binds, ['autocommit' => false] + options());
}

$setup = connection(['standalone' => true]);
$setup->execute('create type described_numbers as table of number', [], options());
$setup->execute('create type described_matrix as table of described_numbers', [], options());
$connection = connection();
$sid = sid($connection);

$first = roundTrips($sid, fn () => echoes($connection, 'described_matrix'));
$again = roundTrips($sid, fn () => echoes($connection, 'DESCRIBED_MATRIX'));
$connection->close();
$next = connection();
$nextLoan = roundTrips($sid, fn () => echoes($next, 'Described_Matrix'));
$column = roundTrips($sid, fn () => $next->query('select described_matrix(described_numbers(1)) from dual', [], options())['cursor']->fetchBatch());

echo 'the same session on its next loan: ', var_export(sid($next) === $sid, true), PHP_EOL;
echo 'first use: ', $first > 1 ? 'more than one' : $first, PHP_EOL;
echo 'the same type again: ', $again, PHP_EOL;
echo 'the next loan: ', $nextLoan, PHP_EOL;
echo 'a column of the type: ', $column, PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

$connection = connection(['standalone' => true]);
$connection->execute('drop type if exists described_matrix force', [], options());
$connection->execute('drop type if exists described_numbers force', [], options());
?>
--EXPECT--
the same session on its next loan: true
first use: more than one
the same type again: 1
the next loan: 1
a column of the type: 1
