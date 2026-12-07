--TEST--
keeps the Connection usable after refusing to read inline a LOB memory_limit cannot hold
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--INI--
memory_limit=32M
--FILE--
<?php

namespace Rajska\Oracle\Database\Binds;

interface Bindable
{
}

namespace Rajska\Oracle\Database\Binds\In;

final class Blob implements \Rajska\Oracle\Database\Binds\Bindable
{
    public function __construct(public mixed $value)
    {
    }
}

namespace Test;

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Extension\Exception;

require __DIR__ . '/connect.inc';

$connection = connection();
$bytes = new In\Blob(str_repeat("\xff", 16 * 1024 * 1024));

try {
    $connection->query('select :bytes as bytes from dual', ['bytes' => $bytes], ['lobs' => 'inline'] + options())['cursor']->fetchBatch();
} catch (Exception $e) {
}

echo $connection->query('select 1 as one from dual', [], options())['cursor']->fetchBatch()[0]['ONE'], PHP_EOL;
?>
--EXPECT--
1
