--TEST--
does not let the temporary LOBs of binds pile up on the Session
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php

namespace Rajska\Oracle\Database\Binds;

interface Bindable
{
}

namespace Rajska\Oracle\Database\Binds\In;

final class Clob implements \Rajska\Oracle\Database\Binds\Bindable
{
    public function __construct(public mixed $value)
    {
    }
}

final class Blob implements \Rajska\Oracle\Database\Binds\Bindable
{
    public function __construct(public mixed $value)
    {
    }
}

namespace Test;

use Rajska\Oracle\Database\Binds\In;

require __DIR__ . '/connect.inc';

/** @return resource */
function stream(string $contents)
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $contents);
    rewind($stream);

    return $stream;
}

$connection = connection();

// A Clob, a Blob from a stream, and a string too long for a VARCHAR2: each
// binds through a temporary LOB.
for ($i = 0; $i < 200; ++$i) {
    $connection->execute(
        'declare n number; begin n := dbms_lob.getlength(:c) + dbms_lob.getlength(:b) + length(:long); end;',
        ['c' => new In\Clob("text $i"), 'b' => new In\Blob(stream("bytes $i")), 'long' => str_repeat('x', 40_000)],
        options(),
    );
}

$held = $connection->query(<<<'SQL'
    select nvl(sum(cache_lobs + nocache_lobs + abstract_lobs), 0) as held
      from v$temporary_lobs
     where sid = sys_context('userenv', 'sid')
    SQL, [], options())['cursor']->fetchBatch()[0]['HELD'];

echo $held <= 3 ? 'at most 3 temporary LOBs held' : "$held temporary LOBs held", PHP_EOL;
?>
--EXPECT--
at most 3 temporary LOBs held
