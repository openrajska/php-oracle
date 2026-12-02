--TEST--
should be able to read a 100 MiB LOB chunk by chunk with flat memory
--SKIPIF--
<?php
require __DIR__ . '/skipif.inc';

if (PHP_OS_FAMILY !== 'Linux') {
    die('skip ru_maxrss counts kilobytes on Linux only');
}
?>
--FILE--
<?php

namespace Rajska\Oracle\Database\Binds;

interface Bindable
{
}

namespace Rajska\Oracle\Database\Binds\Out;

final class Blob implements \Rajska\Oracle\Database\Binds\Bindable
{
}

namespace Test;

use Rajska\Oracle\Database\Binds\Out;

require __DIR__ . '/connect.inc';

function peakResidentSetSize(): int
{
    return getrusage()['ru_maxrss'] * 1024;
}

$connection = connection();
// 100 MiB where the byte at offset k is k mod 256.
$lob = $connection->execute(<<<'SQL'
    declare
        l blob;
        chunk raw(16384);
    begin
        for k in 0 .. 63 loop
            chunk := utl_raw.concat(chunk, hextoraw(
                '000102030405060708090A0B0C0D0E0F101112131415161718191A1B1C1D1E1F'
                || '202122232425262728292A2B2C2D2E2F303132333435363738393A3B3C3D3E3F'
                || '404142434445464748494A4B4C4D4E4F505152535455565758595A5B5C5D5E5F'
                || '606162636465666768696A6B6C6D6E6F707172737475767778797A7B7C7D7E7F'
                || '808182838485868788898A8B8C8D8E8F909192939495969798999A9B9C9D9E9F'
                || 'A0A1A2A3A4A5A6A7A8A9AAABACADAEAFB0B1B2B3B4B5B6B7B8B9BABBBCBDBEBF'
                || 'C0C1C2C3C4C5C6C7C8C9CACBCCCDCECFD0D1D2D3D4D5D6D7D8D9DADBDCDDDEDF'
                || 'E0E1E2E3E4E5E6E7E8E9EAEBECEDEEEFF0F1F2F3F4F5F6F7F8F9FAFBFCFDFEFF'));
        end loop;
        dbms_lob.createtemporary(l, true);
        for i in 1 .. 6400 loop
            dbms_lob.writeappend(l, 16384, chunk);
        end loop;
        :l := l;
    end;
    SQL, ['l' => new Out\Blob()], options())['outValues']['l'][0];
$mebibyte = str_repeat(implode('', array_map(chr(...), range(0, 255))), 4096);
$expected = hash_init('md5');
for ($i = 0; $i < 100; ++$i) {
    hash_update($expected, $mebibyte);
}
unset($mebibyte);
$hash = hash_init('md5');
$bytes = 0;
$start = peakResidentSetSize();

while (($chunk = $lob->readChunk()) !== '') {
    hash_update($hash, $chunk);
    $bytes += strlen($chunk);
}

$growth = peakResidentSetSize() - $start;
echo $bytes, ' bytes, ', hash_final($hash) === hash_final($expected) ? 'exact' : 'different', PHP_EOL;
echo $growth < 32 * 1024 * 1024 ? 'flat memory' : "memory grew by $growth bytes", PHP_EOL;
?>
--EXPECT--
104857600 bytes, exact
flat memory
