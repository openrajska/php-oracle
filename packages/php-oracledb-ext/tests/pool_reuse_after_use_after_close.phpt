--TEST--
leaves the next owner of a Session unaffected by what the last one used after close
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';
require __DIR__ . '/binds.inc';

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Extension\Connection;
use Rajska\Oracle\Database\Extension\Cursor;
use Rajska\Oracle\Database\Extension\Exception;
use Rajska\Oracle\Database\Extension\Lob;

function query(Connection $c): Cursor
{
    return $c->query('select level as n from dual connect by level <= 3', [], ['fetchSize' => 1] + options())['cursor'];
}

function started(Cursor $cursor): Cursor
{
    $cursor->fetchBatch();

    return $cursor;
}

function refCursor(Connection $c): Cursor
{
    return $c->execute('begin open :o for select level as n from dual connect by level <= 3; end;', ['o' => new Out\RefCursor()], options())['outValues']['o'][0];
}

function nestedCursor(Connection $c): Cursor
{
    return $c->query('select cursor(select level as n from dual connect by level <= 3) as rows_of from dual', [], options())['cursor']->fetchBatch()[0]['ROWS_OF'];
}

function implicitResult(Connection $c): Cursor
{
    return $c->execute('declare c sys_refcursor; begin open c for select level as n from dual connect by level <= 3; dbms_sql.return_result(c); end;', [], options())['implicitResults'][0];
}

function lob(Connection $c): Lob
{
    return $c->query("select to_clob('text') as c from dual", [], options())['cursor']->fetchBatch()[0]['C'];
}

$uses = [
    'execute()' => fn (Connection $c) => fn () => $c->execute('select 1 from dual', [], options()),
    'query()' => fn (Connection $c) => fn () => $c->query('select 1 from dual', [], options()),
    'executeMany()' => fn (Connection $c) => fn () => $c->executeMany('insert into reuse_rows (id) values (:id)', [['id' => 1]], options()),
    'commit()' => fn (Connection $c) => $c->commit(...),
    'rollback()' => fn (Connection $c) => $c->rollback(...),
    'trace()' => fn (Connection $c) => fn () => $c->trace(['module' => 'after close', 'action' => null, 'clientIdentifier' => null, 'clientInfo' => null]),
    'serverVersion()' => fn (Connection $c) => $c->serverVersion(...),
    "a cursor's fetchBatch()" => fn (Connection $c) => started(query($c))->fetchBatch(...),
    "a cursor's columns()" => fn (Connection $c) => query($c)->columns(...),
    "a REF CURSOR's fetchBatch()" => fn (Connection $c) => refCursor($c)->fetchBatch(...),
    "a REF CURSOR's columns()" => fn (Connection $c) => refCursor($c)->columns(...),
    "a nested cursor's fetchBatch()" => fn (Connection $c) => nestedCursor($c)->fetchBatch(...),
    "a nested cursor's columns()" => fn (Connection $c) => nestedCursor($c)->columns(...),
    "an Implicit result's fetchBatch()" => fn (Connection $c) => implicitResult($c)->fetchBatch(...),
    "an Implicit result's columns()" => fn (Connection $c) => implicitResult($c)->columns(...),
    "a LOB's type()" => fn (Connection $c) => lob($c)->type(...),
    "a LOB's size()" => fn (Connection $c) => lob($c)->size(...),
    "a LOB's readChunk()" => fn (Connection $c) => lob($c)->readChunk(...),
];

$pool = ['maxConnections' => 1];
foreach ($uses as $case => $prepare) {
    $connection = connection($pool);
    $session = session($connection);
    $use = $prepare($connection);
    $connection->close();
    $refused = 'not refused';
    try {
        $use();
    } catch (Exception $e) {
        $refused = $e->kind;
    }

    $next = connection($pool);

    $rows = query($next);
    $read = [...$rows->fetchBatch(), ...$rows->fetchBatch(), ...$rows->fetchBatch(), ...$rows->fetchBatch()];
    echo "$case: $refused, ", session($next) === $session ? 'same session' : 'new session', ', rows ', implode(', ', array_column($read, 'N')), PHP_EOL;
    $rows->close();
    $next->close();
}
?>
--EXPECT--
execute(): usage, same session, rows 1, 2, 3
query(): usage, same session, rows 1, 2, 3
executeMany(): usage, same session, rows 1, 2, 3
commit(): usage, same session, rows 1, 2, 3
rollback(): usage, same session, rows 1, 2, 3
trace(): usage, same session, rows 1, 2, 3
serverVersion(): usage, same session, rows 1, 2, 3
a cursor's fetchBatch(): usage, same session, rows 1, 2, 3
a cursor's columns(): usage, same session, rows 1, 2, 3
a REF CURSOR's fetchBatch(): usage, same session, rows 1, 2, 3
a REF CURSOR's columns(): usage, same session, rows 1, 2, 3
a nested cursor's fetchBatch(): usage, same session, rows 1, 2, 3
a nested cursor's columns(): usage, same session, rows 1, 2, 3
an Implicit result's fetchBatch(): usage, same session, rows 1, 2, 3
an Implicit result's columns(): usage, same session, rows 1, 2, 3
a LOB's type(): usage, same session, rows 1, 2, 3
a LOB's size(): usage, same session, rows 1, 2, 3
a LOB's readChunk(): usage, same session, rows 1, 2, 3
