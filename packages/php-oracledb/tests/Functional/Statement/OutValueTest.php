<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\OutValueTest;

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\DataType\SparseVector;
use Rajska\Oracle\Database\DataType\VectorFormat;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Statement\OutValue;
use Rajska\Oracle\Database\Statement\TemporalMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

const TEMPORALS = "begin
    :d := date '2026-03-01'; :tz := timestamp '2026-03-01 10:00:00 +05:45';
    :ds := interval '1 02:00:00' day to second; :nothing := null;
end;";

beforeEach(function (): void {
    schema()->run('create type out_point as object (x number, y number, label varchar2(30))');
    schema()->run('create type out_tags as varray(10) of varchar2(100)');
    schema()->run(<<<'SQL'
        create package out_maps as
            type t_number_map is table of number index by pls_integer;
        end;
        SQL);
    schema()->run('create table out_shapes (id number(10) primary key, center out_point, tags out_tags)');
    schema()->run("insert into out_shapes values (1, out_point(1.5, -2, 'center'), out_tags('red', unistr('caf\\00e9')))");
    schema()->run('insert into out_shapes values (2, null, null)');
    schema()->run('create table out_items (id number(10) primary key, text_value clob)');
    schema()->run(<<<'SQL'
        insert into out_items
        select level, case when level = 1 then to_clob(unistr('Hello, LOB! A\00e7\00e3o \65e5\672c')) end from dual connect by level <= 4
        SQL);
    schema()->run('create global temporary table out_inserts (id number(10), code char(5)) on commit delete rows');
});

describe('out values', function (): void {
    it('should be able to read the out and in out binds of a block', function (): void {
        $binds = ['a' => 1, 'b' => new In\Number('2.5'), 'total' => new Out\Number(), 'greeting' => new InOut\Varchar('hello'), 'ok' => new Out\Boolean()];

        $execution = connect()->run("begin :total := :a + :b; :greeting := :greeting || ', world'; :ok := :total > 2; end;", $binds);

        expect($execution)->toHaveOutValues(['total' => '3.5', 'greeting' => 'hello, world', 'ok' => true]);
    });

    it('should not be able to read a name that has no out value', function (string $sql, array $binds, string $name, string $message): void {
        /** @var array<string, mixed> $binds */
        $execution = connect()->run($sql, $binds);

        expect(fn (): OutValue => $execution->out($name))->toThrow(function (UsageException $usageException) use ($message, $sql): void {
            expect($usageException->getMessage())->toContain($message)
                ->and($usageException->sql())->toBe($sql);
        });
    })->with([
        'an unknown name' => [
            "begin :total := :a; :Label := 'x'; end;",
            ['a' => 1, 'total' => new Out\Number(), 'Label' => new InOut\Varchar(null)],
            'missing',
            "No OUT bind is named 'missing'; they are 'total', 'Label'.",
        ],
        'an in only name' => [
            "begin :total := :a; :Label := 'x'; end;",
            ['a' => 1, 'total' => new Out\Number(), 'Label' => new InOut\Varchar(null)],
            'a',
            "Bind 'a' is IN only, so it has no OUT value; bind it with an Out\\ or InOut\\ class to read it back.",
        ],
        'a statement with no out bind' => ['begin null; end;', [], 'x', "No OUT bind is named 'x'; the statement has none."],
        'an in bind of a query' => ['select :v from dual', ['v' => new In\Varchar('y')], 'v', "Bind 'v' is IN only"],
    ]);

    it('should be able to read a name ignoring case', function (string $name): void {
        $execution = connect()->run('begin :TOTAL := 7; end;', ['Total' => new Out\Number()]);

        $value = $execution->out($name)->int();

        expect($value)->toBe(7);
    })->with(['the name as bound' => ['Total'], 'lower case' => ['total'], 'upper case' => ['TOTAL']]);

    it('should be able to read json and vectors as their mapped types', function (): void {
        $binds = [
            'doc' => new InOut\Json(['a' => [1, 0.5]]),
            'scalar' => new Out\Json(),
            'dense' => new InOut\Vector([1, 2], VectorFormat::Int8),
            'sparse' => new InOut\Vector(new SparseVector(4, [2 => 0.5])),
        ];

        $execution = connect()->run("begin :doc := :doc; :scalar := json('5'); :dense := :dense; :sparse := :sparse; end;", $binds);

        expect($execution->out('doc')->array())->toBe(['a' => [1, '0.5']])
            ->and($execution->out('scalar')->int())->toBe(5)
            ->and($execution->out('dense')->array())->toBe([1, 2])
            ->and($execution->out('sparse')->value())->toEqual(new SparseVector(4, [2 => 0.5]));
    });
});

describe('getters', function (): void {
    it('should be able to read a value with the getter of its type', function (string $value, Out\Boolean | Out\Number | Out\Varchar $bind, string $getter, bool | int | string $expected): void {
        $execution = connect()->run("begin :v := $value; end;", ['v' => $bind]);

        $read = $execution->out('v')->$getter();

        expect($read)->toBe($expected);
    })->with([
        'an int' => ['5', new Out\Number(), 'int', 5],
        'a string' => ["'5'", new Out\Varchar(), 'string', '5'],
        'a bool' => ['true', new Out\Boolean(), 'bool', true],
    ]);

    it('should not be able to read a value with the getter of another type', function (string $value, Out\Number | Out\Varchar $bind, string $getter, string $message, Options | null $options = null): void {
        $execution = connect()->run("begin :v := $value; end;", ['v' => $bind], $options);

        expect(static fn (): mixed => $execution->out('v')->$getter())->toThrow(UsageException::class, $message);
    })->with([
        'an int of a fraction' => [
            '12.5',
            new Out\Number(),
            'int',
            "OUT bind 'v' holds string, not an int. A NUMBER that is not an integer, or beyond 64 bits, arrives as its exact string: read it with string(), or with number(), which reads a NUMBER in any shape.",
        ],
        'a float of an integer' => [
            '5',
            new Out\Number(),
            'float',
            "OUT bind 'v' holds int, not a float. Read it with int(), or with number(), which reads a NUMBER in any shape.",
        ],
        'a string of an integer' => [
            '5',
            new Out\Number(),
            'string',
            "OUT bind 'v' holds int, not a string. Read it with int(), or with number(), which reads a NUMBER in any shape.",
        ],
        'an int of a fraction under the float number mode' => [
            '12.5',
            new Out\Number(),
            'int',
            "OUT bind 'v' holds float, not an int. Read it with float(), or with number(), which reads a NUMBER in any shape.",
            new Options(values: new ValueMapping(numbers: NumberMode::Float)),
        ],
        'an int of a text' => ["'5'", new Out\Varchar(), 'int', "OUT bind 'v' holds string, not an int."],
        'a bool of a text' => ["'5'", new Out\Varchar(), 'bool', "OUT bind 'v' holds string, not a bool."],
    ]);

    it('should be able to read a null out value as null', function (string $getter): void {
        $execution = connect()->run('begin :v := null; end;', ['v' => new Out\Number()]);

        $value = $execution->out('v')->$getter();

        expect($value)->toBeNull();
    })->with([
        'an int' => ['int'],
        'a number' => ['number'],
        'a string' => ['string'],
        'a bool' => ['bool'],
        'the value as it is' => ['value'],
        'a date time' => ['dateTime'],
        'an interval' => ['interval'],
    ]);

    it('should be able to read a float under the float number mode', function (): void {
        $float = new Options(values: new ValueMapping(numbers: NumberMode::Float));

        $execution = connect()->run('begin :fraction := 12.5; end;', ['fraction' => new Out\Number()], $float);

        expect($execution->out('fraction')->float())->toBe(12.5);
    });

    it('should be able to read a number in whatever shape the value mapping gives it', function (string $value, NumberMode $numbers, float | int | string $expected): void {
        $options = new Options(values: new ValueMapping(numbers: $numbers));

        $execution = connect()->run("begin :v := $value; end;", ['v' => new Out\Number()], $options);

        expect($execution->out('v')->number())->toBe($expected);
    })->with([
        'a fraction under float' => ['12.5', NumberMode::Float, 12.5],
        'a whole value under float' => ['120.00', NumberMode::Float, 120],
        'a fraction under exact' => ['12.5', NumberMode::Exact, '12.5'],
        'a value beyond 64 bits under exact' => ['123456789012345678901234567890', NumberMode::Exact, '123456789012345678901234567890'],
    ]);

    it('should not be able to read a value without a getter of its own except through value', function (): void {
        $execution = connect()->run('begin :sparse := :sparse; end;', ['sparse' => new InOut\Vector(new SparseVector(4, [2 => 0.5]))]);

        expect(static fn (): string | null => $execution->out('sparse')->string())
            ->toThrow(UsageException::class, "OUT bind 'sparse' holds Rajska\\Oracle\\Database\\DataType\\SparseVector, not a string. Read it with value().");
    });

    it('should be able to list the one value of a block', function (): void {
        $execution = connect()->run('begin :total := 3.5; end;', ['total' => new Out\Number()]);

        $list = $execution->out('total')->list();

        expect($list)->toBe(['3.5']);
    });
});

describe('dates and intervals', function (): void {
    it('should be able to read them as date times and intervals', function (): void {
        $connection = connect();

        $execution = inTimeZone('UTC', fn (): Execution => $connection->run(TEMPORALS, temporalBinds()));

        expect(temporalText($execution->out('d')->dateTime()))->toBe('+2026-03-01 00:00:00.000000 UTC')
            ->and(temporalText($execution->out('tz')->dateTime()))->toBe('+2026-03-01 10:00:00.000000 +05:45')
            ->and(temporalText($execution->out('ds')->interval()))->toBe('+0Y0M1DT2H0M0S.000000');
    });

    it('should not be able to read them with the getter of another kind', function (string $name, string $getter, string $message): void {
        $execution = connect()->run(TEMPORALS, temporalBinds());

        expect(static fn (): mixed => $execution->out($name)->$getter())->toThrow(UsageException::class, $message);
    })->with([
        'an interval of a date' => ['d', 'interval', "OUT bind 'd' holds DateTimeImmutable, not a DateInterval. Read it with dateTime()."],
        'a date time of an interval' => ['ds', 'dateTime', "OUT bind 'ds' holds DateInterval, not a DateTimeImmutable. Read it with interval()."],
        'a number of a date' => ['d', 'number', "OUT bind 'd' holds DateTimeImmutable, not a NUMBER. Read it with dateTime()."],
        'a string of a date' => ['d', 'string', "OUT bind 'd' holds DateTimeImmutable, not a string. Read it with dateTime()."],
    ]);

    it('should be able to read them as text under the string temporal mode', function (): void {
        $string = new Options(values: new ValueMapping(temporals: TemporalMode::String));

        $execution = connect()->run(TEMPORALS, temporalBinds(), $string);

        expect($execution->out('d')->string())->toBe('2026-03-01 00:00:00');
    });

    it('should not be able to read them as date times under the string temporal mode', function (): void {
        $execution = connect()->run(TEMPORALS, temporalBinds(), new Options(values: new ValueMapping(temporals: TemporalMode::String)));

        expect(static fn (): mixed => $execution->out('d')->dateTime())
            ->toThrow(UsageException::class, "OUT bind 'd' holds string, not a DateTimeImmutable. Under ValueMapping(temporals: TemporalMode::String), a temporal value arrives as ISO text: read it with string().");
    });
});

describe('objects and collections', function (): void {
    it('should be able to read them as arrays', function (): void {
        $binds = [
            'label' => 'p',
            'point' => new Out\Struct('out_point'),
            'tags' => new InOut\Collection('out_tags', ['a', null]),
            'map' => new InOut\Indexed('out_maps.t_number_map', [-1 => 1]),
            'none' => new Out\Struct('out_point'),
        ];

        $execution = connect()->run('begin :point := out_point(1, 2, :label); :tags := :tags; :map := :map; :none := null; end;', $binds);

        expect($execution->out('point')->array())->toBe(['X' => 1, 'Y' => 2, 'LABEL' => 'p'])
            ->and($execution->out('tags')->array())->toBe(['a', null])
            ->and($execution->out('map')->array())->toBe([-1 => 1])
            ->and($execution->out('none')->array())->toBeNull();
    });

    it('should not be able to read them with the getter of another kind', function (string $name, string $getter, string $message): void {
        $execution = connect()->run('begin :point := out_point(1, 2, null); :n := 1; end;', ['point' => new Out\Struct('out_point'), 'n' => new Out\Number()]);

        expect(static fn (): mixed => $execution->out($name)->$getter())->toThrow(UsageException::class, $message);
    })->with([
        'an array of a number' => ['n', 'array', "OUT bind 'n' holds int, not an array. Read it with int()."],
        'a string of an object' => ['point', 'string', "OUT bind 'point' holds array, not a string. Read it with array()."],
        'a number of an object' => ['point', 'number', "OUT bind 'point' holds array, not a NUMBER. Read it with array()."],
    ]);
});

describe('returning into', function (): void {
    it('should be able to read the values of one row', function (): void {
        $binds = ['id' => 42, 'code' => new In\Char('AB'), 'new_id' => new Out\Number(), 'new_code' => new Out\Char()];

        $execution = connect()->run('insert into out_inserts (id, code) values (:id, :code) returning id, code into :new_id, :new_code', $binds);

        expect($execution)->toHaveOutValues(['new_id' => 42, 'new_code' => 'AB   ']);
    });

    it('should be able to list one value per row', function (string $where, array $ids): void {
        $execution = connect()->run("update out_items set id = id where $where returning id into :id", ['id' => new Out\Number()]);

        $list = $execution->out('id')->list();

        expect($list)->toEqualCanonicalizing($ids);
    })->with([
        'two rows' => ['id in (3, 4)', [3, 4]],
        'one row' => ['id = 3', [3]],
        'no row' => ['id < 0', []],
    ]);

    it('should not be able to read a scalar unless exactly one row returned', function (string $where, string $getter, string $message): void {
        $execution = connect()->run("update out_items set id = id where $where returning id into :id", ['id' => new Out\Number()]);

        expect(static fn (): mixed => $execution->out('id')->$getter())->toThrow(UsageException::class, $message);
    })->with([
        'an int of two rows' => ['id in (3, 4)', 'int', "OUT bind 'id' returned 2 rows, and int() needs exactly one; read every returned row with list()."],
        'an int of no row' => ['id < 0', 'int', "OUT bind 'id' returned 0 rows, and int() needs exactly one; read every returned row with list()."],
        'the value of no row' => ['id < 0', 'value', "OUT bind 'id' returned 0 rows, and value() needs exactly one"],
        'a number of two rows' => ['id in (3, 4)', 'number', "OUT bind 'id' returned 2 rows, and number() needs exactly one; read every returned row with list()."],
        'a number of no row' => ['id < 0', 'number', "OUT bind 'id' returned 0 rows, and number() needs exactly one; read every returned row with list()."],
    ]);

    it('should be able to read a lob', function (): void {
        $execution = connect()->run('update out_items set id = id where id = 1 returning text_value into :t', ['t' => new Out\Clob()]);

        $lob = $execution->out('t')->lob();

        expect($lob?->contents())->toBe("Hello, LOB! A\u{e7}\u{e3}o \u{65e5}\u{672c}");
    });

    it('should be able to read one object or collection per row', function (): void {
        $binds = ['id' => new Out\Number(), 'center' => new Out\Struct('out_point'), 'tags' => new Out\Collection('out_tags')];

        $execution = connect()->run('update out_shapes set id = id where id in (1, 2) returning id, center, tags into :id, :center, :tags', $binds);

        $rows = array_map(null, $execution->out('id')->list(), $execution->out('center')->list(), $execution->out('tags')->list());
        usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        expect($rows)->toBe([
            [1, ['X' => '1.5', 'Y' => -2, 'LABEL' => 'center'], ['red', "caf\u{e9}"]],
            [2, null, null],
        ]);
    });
});

describe('number strings', function (): void {
    it('should not be able to build a number bind from a text that is not a decimal literal', function (string $class, string $text): void {
        expect(static fn (): object => new $class($text))
            ->toThrow(UsageException::class, "A NUMBER bind takes a decimal literal with '.' as the separator, such as '12.30'");
    })->with([
        'a comma separator' => ['1,5'],
        'an exponent' => ['1e5'],
        'an empty text' => [''],
        'a leading space' => [' 1'],
        'letters' => ['abc'],
        'two separators' => ['1.2.3'],
        'a hexadecimal literal' => ['0x1A'],
    ]);

    it('should be able to keep the decimal literal as written', function (string $class, string $text): void {
        $bind = new $class($text);

        assert($bind instanceof In\Number || $bind instanceof InOut\Number);
        expect($bind->value)->toBe($text);
    })->with([
        'a leading separator' => ['-.5'],
        'a trailing separator' => ['12.'],
        'trailing zeros' => ['12.30'],
    ]);
})->with([
    'an in bind' => [In\Number::class],
    'an in out bind' => [InOut\Number::class],
]);

/**
 * @return array<string, Out\Date|Out\IntervalDs|Out\IntervalYm|Out\TimestampTz>
 */
function temporalBinds(): array
{
    return ['d' => new Out\Date(), 'tz' => new Out\TimestampTz(), 'ds' => new Out\IntervalDs(), 'nothing' => new Out\IntervalYm()];
}
