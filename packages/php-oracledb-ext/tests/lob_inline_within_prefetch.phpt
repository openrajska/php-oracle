--TEST--
costs no round trip of its own to read an inline lob within the prefetch size
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

/** A CLOB expression of `$count` `x` characters. */
function characters(int $count): string
{
    return implode(' || ', array_fill(0, intdiv($count, 4000), "to_clob(rpad('x', 4000, 'x'))"))
        . " || rpad('x', " . ($count % 4000) . ", 'x')";
}

// `Ação 日本 😀😀 `: multibyte text and surrogate pairs.
$text = 'A\\00e7\\00e3o \\65e5\\672c \\D83D\\DE00\\D83D\\DE00 ';
$queries = [
    'five rows of three lobs' => "select to_clob(unistr('$text') || level), to_nclob(unistr('$text') || level),"
        . " to_blob(hextoraw('dead' || to_char(level, 'fm0x'))) from dual connect by level <= 5",
    'empty and null' => 'select text_value, to_nclob(text_value), binary_value from inline_lobs where id in (1, 2)',
    'one lob of 32767 characters' => 'select ' . characters(32_767) . ' from dual',
    'one lob of 32768 characters' => 'select ' . characters(32_768) . ' from dual',
    'one lob of 16 mib' => 'select text_value from inline_lobs where id = 3',
];
$connection = connection(['standalone' => true]);
$connection->execute('create table inline_lobs (id number(10), text_value clob, binary_value blob)', [], options());
$connection->execute('insert into inline_lobs values (1, empty_clob(), empty_blob())', [], options());
$connection->execute('insert into inline_lobs values (2, null, null)', [], options());
$connection->execute(<<<'SQL'
    declare
        l clob;
    begin
        insert into inline_lobs (id, text_value) values (3, empty_clob()) returning text_value into l;
        for i in 1 .. 4096 loop
            dbms_lob.writeappend(l, 4096, rpad('x', 4096, 'x'));
        end loop;
    end;
    SQL, [], options());
$sid = sid($connection);

foreach ($queries as $case => $sql) {
    $query = fn (string $lobs): int => roundTrips($sid, function () use ($connection, $sql, $lobs): void {
        $cursor = $connection->query($sql, [], ['lobs' => $lobs] + options())['cursor'];
        while ($cursor->fetchBatch() !== []) {
        }
        $cursor->close();
    });
    $query('locator');
    $query('inline');

    $extra = $query('inline') - $query('locator');

    echo $case, ': ', $extra, PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists inline_lobs purge', [], options());
?>
--EXPECT--
five rows of three lobs: 0
empty and null: 0
one lob of 32767 characters: 0
one lob of 32768 characters: 1
one lob of 16 mib: 1
