--TEST--
keeps a supplemental character whole at every chunk boundary of a write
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

final class NClob implements \Rajska\Oracle\Database\Binds\Bindable
{
    public function __construct(public mixed $value)
    {
    }
}

namespace Rajska\Oracle\Database\Binds\Out;

final class Clob implements \Rajska\Oracle\Database\Binds\Bindable
{
}

final class NClob implements \Rajska\Oracle\Database\Binds\Bindable
{
}

final class Number implements \Rajska\Oracle\Database\Binds\Bindable
{
}

namespace Test;

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\Out;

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

// 262,154 four-byte characters after a prefix of 0 to 3 bytes: the first
// 1 MiB chunk ends at every offset of a UTF-8 sequence.
foreach (['', 'a', 'ab', 'abc'] as $prefix) {
    $text = $prefix . str_repeat("\u{1f600}", 262_154);
    foreach (['string', 'stream'] as $source) {
        foreach (['Clob', 'NClob'] as $class) {
            $value = $source === 'string' ? $text : stream($text);
            $values = $connection->execute(
                'begin :o := :i; :units := dbms_lob.getlength(:i); end;',
                [
                    'i' => $class === 'Clob' ? new In\Clob($value) : new In\NClob($value),
                    'o' => $class === 'Clob' ? new Out\Clob() : new Out\NClob(),
                    'units' => new Out\Number(),
                ],
                options(),
            )['outValues'];

            $contents = '';
            while (($chunk = $values['o'][0]->readChunk()) !== '') {
                $contents .= $chunk;
            }

            echo "prefix '$prefix', $source, $class: ", $values['units'][0], ' code units, ';
            echo $contents === $text ? 'exact' : 'different', PHP_EOL;
        }
    }
}
?>
--EXPECT--
prefix '', string, Clob: 524308 code units, exact
prefix '', string, NClob: 524308 code units, exact
prefix '', stream, Clob: 524308 code units, exact
prefix '', stream, NClob: 524308 code units, exact
prefix 'a', string, Clob: 524309 code units, exact
prefix 'a', string, NClob: 524309 code units, exact
prefix 'a', stream, Clob: 524309 code units, exact
prefix 'a', stream, NClob: 524309 code units, exact
prefix 'ab', string, Clob: 524310 code units, exact
prefix 'ab', string, NClob: 524310 code units, exact
prefix 'ab', stream, Clob: 524310 code units, exact
prefix 'ab', stream, NClob: 524310 code units, exact
prefix 'abc', string, Clob: 524311 code units, exact
prefix 'abc', string, NClob: 524311 code units, exact
prefix 'abc', stream, Clob: 524311 code units, exact
prefix 'abc', stream, NClob: 524311 code units, exact
