<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Binds\BindTest;

use DateTime;
use DateTimeImmutable;
use DomainException;
use JsonSerializable;
use Override;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Locator;
use Rajska\Oracle\Database\Contracts\Driver\Response;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use stdClass;
use Stringable;
use Throwable;

uses(TestCase::class);

enum Color: string
{
    case Red = 'red';
    case Green = 'green';
}

enum Priority: int
{
    case Low = 1;
    case High = 2;
}

/**
 * An enum with no backing value: nothing to bind it as.
 */
enum Suit
{
    case Hearts;
    case Spades;
}

/**
 * A date that is also `Stringable`, as Carbon is: it must fail as a
 * DateTimeInterface, never bind as its text.
 */
final class StringableDate extends DateTimeImmutable implements Stringable
{
    #[Override]
    public function __toString(): string
    {
        return $this->format('Y-m-d H:i:s');
    }
}

beforeEach(function (): void {
    schema()->run('create table bind_lobs (id number(10) primary key, text_value clob)');

    // Not TRUNCATE: re-running the cached LOB query of a pooled Session
    // after it fails with ORA-01002, a bug of ours still open.
    schema()->run('delete from bind_lobs');
});

dataset('ever longer texts', [
    [1, 10],
    [10, 100],
    [100, 2000],
    [2000, 4000],
    [4000, 4001],
    [4001, 16000],
    [16000, 32767],
    [10, 16000],
    [100, 16000],
    [4000, 32767],
    [1, 32767],
]);

describe('plain binds', function (): void {
    it('should be able to bind a plain value as its inferred type', function (mixed $value, string $dump): void {
        $dumped = $this->value(session(), 'select dump(:v) from dual', ['v' => $value]);

        expect($dumped)->toBe($dump);
    })->with([
        [42, 'Typ=2 Len=2: 193,43'],
        [-7, 'Typ=2 Len=3: 62,94,102'],
        [\PHP_INT_MAX, 'Typ=2 Len=11: 202,10,23,34,73,4,69,55,78,59,8'],
        [2.5, 'Typ=2 Len=3: 193,3,51'],
        [5.0, 'Typ=2 Len=2: 193,6'],
        [-0.0, 'Typ=2 Len=1: 128'],
        ['héllo', 'Typ=1 Len=6: 104,195,169,108,108,111'],
        ['12.30', 'Typ=1 Len=5: 49,50,46,51,48'],
        [Priority::High, 'Typ=2 Len=2: 193,3'],
        [Color::Green, 'Typ=1 Len=5: 103,114,101,101,110'],
        'a Stringable' => [new class implements Stringable {
            #[Override]
            public function __toString(): string
            {
                return 'from __toString';
            }
        }, 'Typ=1 Len=15: 102,114,111,109,32,95,95,116,111,83,116,114,105,110,103'],
        [null, 'NULL'],
        [true, 'Typ=252 Len=4: 1,0,0,0'],
        [false, 'Typ=252 Len=4: 0,0,0,0'],
    ]);

    it('should be able to read a plain value back', function (mixed $value, mixed $read): void {
        $readBack = $this->value(session(), 'select :v from dual', ['v' => $value]);

        expect($readBack)->toBe($read);
    })->with([
        [42, 42],
        [-7, -7],
        [\PHP_INT_MAX, \PHP_INT_MAX],
        [2.5, '2.5'],
        [5.0, 5],
        [-0.0, 0],
        ['héllo', 'héllo'],
        ['12.30', '12.30'],
        [Priority::High, 2],
        [Color::Green, 'green'],
        'a Stringable' => [new class implements Stringable {
            #[Override]
            public function __toString(): string
            {
                return 'from __toString';
            }
        }, 'from __toString'],
        [null, null],
    ]);

    it('should be able to test a bool as a condition', function (bool $value, string $truth): void {
        $tested = $this->value(session(), "select case when :v then 'true' else 'false' end from dual", ['v' => $value]);

        expect($tested)->toBe($truth);
    })->with([
        [true, 'true'],
        [false, 'false'],
    ]);

    it('should be able to bind a string as varchar2 up to 32767 bytes and as a clob beyond', function (int $bytes, string $type): void {
        $connection = session();
        // 4-byte characters, so a cut inside one would show.
        $value = str_repeat('x', $bytes % 4) . str_repeat("\u{1f600}", intdiv($bytes, 4));

        $bound = $connection->execute(
            "declare
                   function type_of(v varchar2) return varchar2 is begin return 'VARCHAR2'; end;
                   function type_of(v clob) return varchar2 is begin return 'CLOB'; end;
                 begin
                   :type := type_of(:v);
                   insert into bind_lobs (id, text_value) values (1, :v);
                 end;",
            ['v' => $value, 'type' => new Out\Varchar()],
            $this->options(),
        )->outValues();

        expect($bound)->toBe(['type' => [$type]])
            ->and(readLob($this->value($connection, 'select text_value from bind_lobs')))->toBe($value);
    })->with([
        [4000, 'VARCHAR2'],
        [4001, 'VARCHAR2'],
        [32767, 'VARCHAR2'],
        [32768, 'CLOB'],
        [1 << 20, 'CLOB'],
    ]);

    it('should be able to bind a float as the exact number its shortest text shows', function (float $float, string $literal): void {
        $equal = $this->value(session(), "select case when cast(:f as number) = $literal then 1 else 0 end from dual", ['f' => $float]);

        expect($equal)->toBe(1);
    })->with([
        // As BINARY_DOUBLE, 0.1 would become 0.1000000000000000055511151231257827.
        [0.1, '0.1'],
        [1e-130, '1e-130'],
        [-1.5e-7, '-1.5e-7'],
        [1e30, '1e30'],
        [9.99e125, '9.99e125'],
        [0.1 + 0.2, '0.30000000000000004'],
    ]);

    it('should be able to match the binds of a block to its placeholders in any order and case', function (): void {
        $execution = session()->execute(
            'begin :Total := :a + :b; :Echo := to_char(:b) || :a; end;',
            ['B' => 2, 'echo' => new Out\Varchar(), 'TOTAL' => new Out\Number(), 'a' => 40],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['echo' => ['240'], 'TOTAL' => [42]]);
    });
});

describe('the statement cache', function (): void {
    it('should be able to bind values of different types to one sql text', function (): void {
        $connection = session(statementCacheSize: 20);
        $sid = $this->sid($connection);
        $sql = 'select :v from dual';

        $read = [
            $this->value($connection, $sql, ['v' => 1]),
            $this->value($connection, $sql, ['v' => 'x']),
            $this->value($connection, $sql, ['v' => 2]),
            $this->value($connection, $sql, ['v' => 'y']),
            $this->value($connection, $sql, ['v' => 2.5]),
            $this->value($connection, $sql, ['v' => null]),
            $this->value($connection, $sql, ['v' => 3]),
            $this->value($connection, $sql, ['v' => Color::Green]),
            $this->value($connection, $sql, ['v' => Priority::High]),
            $this->value($connection, $sql, ['v' => 'z']),
        ];

        expect($read)->toBe([1, 'x', 2, 'y', '2.5', null, 3, 'green', 2, 'z'])
            ->and($this->sid($connection))->toBe($sid);
    });

    it('should be able to bind ever longer text to one sql text', function (int $shorter, int $longer): void {
        $connection = session(statementCacheSize: 20);
        $this->value($connection, 'select :v from dual', ['v' => str_repeat('x', $shorter)]);

        $read = $this->value($connection, 'select :v from dual', ['v' => str_repeat('x', $longer)]);

        expect($read)->toBe(str_repeat('x', $longer));
    })->with('ever longer texts');

    it('should be able to bind ever longer varchar binds to one sql text', function (int $shorter, int $longer): void {
        $connection = session(statementCacheSize: 20);
        $this->value($connection, 'select :v from dual', ['v' => new In\Varchar(str_repeat('x', $shorter))]);

        $read = $this->value($connection, 'select :v from dual', ['v' => new In\Varchar(str_repeat('x', $longer))]);

        expect($read)->toBe(str_repeat('x', $longer));
    })->with('ever longer texts');
});

describe('bind mistakes', function (): void {
    it('should not be able to execute a bind mistake', function (array $binds, string $sql, string $fix): void {
        // @phpstan-ignore argument.type (the mistake is the point)
        expect(fn (): Response => session()->execute($sql, $binds, $this->options()))->toThrow(function (UsageException $thrown) use ($fix, $sql): void {
            expect($thrown->getMessage())->toContain($fix)
                ->and($thrown->sql())->toBe($sql);
        });
    })->with([
        'a DateTimeImmutable' => [['v' => new DateTimeImmutable()], 'select :v from dual', 'use In\Date or In\Timestamp'],
        'a DateTime' => [['v' => new DateTime()], 'select :v from dual', 'use In\Date or In\Timestamp'],
        'a Stringable date, as Carbon' => [['v' => new StringableDate()], 'select :v from dual', 'use In\Date or In\Timestamp'],
        'an array' => [['v' => [1, 2]], 'select :v from dual', 'use In\Json'],
        'a JsonSerializable' => [['v' => new class implements JsonSerializable {
            #[Override]
            public function jsonSerialize(): mixed
            {
                return [];
            }
        }], 'select :v from dual', 'use In\Json'],
        'another object' => [['v' => new stdClass()], 'select :v from dual', 'an object of class stdClass does not bind by itself; use In\Json or a typed bind'],
        'an enum without a backing value' => [['v' => Suit::Hearts], 'select :v from dual', 'an object of class ' . Suit::class . ' does not bind by itself'],
        'a resource' => [['v' => fopen('php://memory', 'r')], 'select :v from dual', 'use In\Clob or In\Blob'],
        'bytes that are not UTF-8' => [['v' => "\xff\xfe"], 'select :v from dual', 'bind binary data with In\Raw or In\Blob'],
        'not a number' => [['v' => \NAN], 'select :v from dual', 'bind it with In\BinaryDouble'],
        'infinity' => [['v' => \INF], 'select :v from dual', 'bind it with In\BinaryDouble'],
        'a float beyond NUMBER' => [['v' => 1e126], 'select :v from dual', 'bind it with In\BinaryDouble'],
        'a float below NUMBER' => [['v' => 1e-131], 'select :v from dual', 'bind it with In\BinaryDouble'],
        'a list' => [[1], 'select :v from dual', 'key 0 is an integer (is the array a list?)'],
        'a string over 32767 bytes beside an extra bind' => [['v' => 1, 'long' => str_repeat('x', 40_000)], 'select :v from dual', "Bind 'long' matches no placeholder"],
        'an int key' => [[5 => 1], 'select :v from dual', 'key 5 is an integer'],
        'a numeric string key' => [['7' => 1], 'select :v from dual', 'key 7 is an integer'],
        'a key starting with a colon' => [[':v' => 1], 'select :v from dual', "write the key without ':', as 'v'"],
        'keys differing only in case' => [['v' => 1, 'V' => 2], 'select :v from dual', "Binds 'v' and 'V' differ only in case"],
        'an extra bind' => [['v' => 1, 'w' => 2], 'select :v from dual', "Bind 'w' matches no placeholder in the SQL; its placeholders are :V"],
        'a missing bind' => [['v' => 1], 'select :v, :w from dual', "Placeholder :W has no bind; add it to the binds, keyed 'w'"],
        'no bind at all' => [[], 'select :v from dual', 'Placeholder :V has no bind'],
        'a bind and no placeholder' => [['v' => 1], 'select 1 from dual', "Bind 'v' matches no placeholder: the SQL has none"],
        'a question mark with a list' => [[1], 'select ? from dual', "Positional and '?' placeholders are not accepted"],
        'a question mark with a name' => [['v' => 1], 'select ? from dual', "'?' is not accepted"],
    ]);

    it('lets an exception thrown while turning a value into a string reach the caller', function (): void {
        $connection = session();
        $thrown = new DomainException('from __toString');
        $value = new readonly class ($thrown) implements Stringable {
            public function __construct(private Throwable $thrown)
            {
            }

            #[Override]
            public function __toString(): string
            {
                throw $this->thrown;
            }
        };

        expect(fn (): Response => $connection->execute('select :v from dual', ['v' => $value], $this->options()))
            ->toThrow(function (DomainException $caught) use ($thrown): void {
                expect($caught)->toBe($thrown);
            })
            ->and($this->value($connection, 'select :v from dual', ['v' => 1]))->toBe(1);
    });
});

function readLob(mixed $lob): string
{
    assert($lob instanceof Locator);
    $read = '';
    while (($chunk = $lob->readChunk()) !== '') {
        $read .= $chunk;
    }

    return $read;
}
