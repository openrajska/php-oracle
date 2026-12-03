<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Subprogram\CallTest;

use DateTimeImmutable;
use Override;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\DataType\SparseVector;
use Rajska\Oracle\Database\Exceptions\OracleException;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\Cursor;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Statement\OutValue;
use Rajska\Oracle\Database\Statement\TemporalMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Subprogram\PendingFunction;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use RuntimeException;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table call_rows (id number(10) primary key)');
    schema()->run('insert into call_rows values (1)');
    schema()->run('create type call_point as object (x number, y number, label varchar2(30))');
    schema()->run('create type call_point_list as table of call_point');
    schema()->run('create type call_polygon as object (name varchar2(50), vertices call_point_list)');
    schema()->run('create type call_number_list as table of number');
    schema()->run('create type call_string_varray as varray(10) of varchar2(100)');
    schema()->run(<<<'SQL'
        create package call_pkg as
            -- p_label defaults, so a Call may leave it out.
            procedure echo(
                p_num number,
                p_label varchar2 default 'default',
                o_doubled out number,
                o_label out varchar2,
                io_text in out varchar2
            );
            procedure grow(io_text in out varchar2, p_length pls_integer);
            procedure repeat_out(p_char varchar2, p_length number, o_str out varchar2);
            procedure fail(p_value varchar2);
            function f_fail(p_value varchar2) return number;
            function greet(p_name varchar2) return varchar2;
            function f_number(p_value number) return number;
            function f_varchar(p_null boolean default false) return varchar2;
            function f_nvarchar(p_null boolean default false) return nvarchar2;
            function f_char(p_null boolean default false) return char;
            function f_nchar(p_null boolean default false) return nchar;
            function f_binary_float(p_null boolean default false) return binary_float;
            function f_binary_double(p_null boolean default false) return binary_double;
            function f_pls_integer(p_null boolean default false) return pls_integer;
            function f_boolean(p_null boolean default false) return boolean;
            function f_raw(p_null boolean default false) return raw;
            function f_rowid(p_null boolean default false) return rowid;
            function f_date(p_null boolean default false) return date;
            function f_timestamp(p_null boolean default false) return timestamp;
            function f_timestamp_tz(p_null boolean default false) return timestamp with time zone;
            function f_timestamp_ltz(p_null boolean default false) return timestamp with local time zone;
            function f_interval_ds(p_null boolean default false) return interval day to second;
            function f_interval_ym(p_null boolean default false) return interval year to month;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body call_pkg as
            procedure echo(
                p_num number,
                p_label varchar2 default 'default',
                o_doubled out number,
                o_label out varchar2,
                io_text in out varchar2
            ) is
            begin
                o_doubled := p_num * 2;
                o_label := p_label;
                io_text := io_text || '!';
            end;

            procedure grow(io_text in out varchar2, p_length pls_integer) is
            begin
                io_text := rpad(nvl(io_text, 'a'), p_length, 'a');
            end;

            procedure repeat_out(p_char varchar2, p_length number, o_str out varchar2) is
            begin
                o_str := rpad(p_char, p_length, p_char);
            end;

            procedure fail(p_value varchar2) is
            begin
                raise_application_error(-20046, 'call_pkg.fail raised');
            end;

            function f_fail(p_value varchar2) return number is
            begin
                raise_application_error(-20046, 'call_pkg.f_fail raised');
            end;

            function greet(p_name varchar2) return varchar2 is
            begin
                return 'Hello, ' || p_name || '!';
            end;

            function f_number(p_value number) return number is
            begin
                return p_value;
            end;

            function f_varchar(p_null boolean default false) return varchar2 is
            begin
                return case when p_null then null else 'text' end;
            end;

            function f_nvarchar(p_null boolean default false) return nvarchar2 is
            begin
                return case when p_null then null else unistr('A\00e7\00e3o \65e5\672c') end;
            end;

            function f_char(p_null boolean default false) return char is
                l_value char(5) := 'AB';
            begin
                return case when p_null then null else l_value end;
            end;

            function f_nchar(p_null boolean default false) return nchar is
                l_value nchar(5) := unistr('\00e7');
            begin
                return case when p_null then null else l_value end;
            end;

            function f_binary_float(p_null boolean default false) return binary_float is
            begin
                return case when p_null then null else 0.5f end;
            end;

            function f_binary_double(p_null boolean default false) return binary_double is
            begin
                return case when p_null then null else 0.1d end;
            end;

            function f_pls_integer(p_null boolean default false) return pls_integer is
            begin
                return case when p_null then null else -7 end;
            end;

            function f_boolean(p_null boolean default false) return boolean is
            begin
                return case when p_null then null else true end;
            end;

            function f_raw(p_null boolean default false) return raw is
            begin
                return case when p_null then null else hextoraw('00FF10') end;
            end;

            function f_rowid(p_null boolean default false) return rowid is
                l_rowid rowid;
            begin
                if p_null then
                    return null;
                end if;
                select rowid into l_rowid from call_rows where id = 1;
                return l_rowid;
            end;

            function f_date(p_null boolean default false) return date is
            begin
                return case when p_null then null else to_date('2026-03-01 10:00:00', 'YYYY-MM-DD HH24:MI:SS') end;
            end;

            function f_timestamp(p_null boolean default false) return timestamp is
            begin
                return case when p_null then null else timestamp '2026-03-01 10:00:00.123456' end;
            end;

            function f_timestamp_tz(p_null boolean default false) return timestamp with time zone is
            begin
                return case when p_null then null else timestamp '2026-03-01 10:00:00.123456 +05:45' end;
            end;

            function f_timestamp_ltz(p_null boolean default false) return timestamp with local time zone is
            begin
                return case when p_null then null else timestamp '2026-03-01 13:00:00 +00:00' end;
            end;

            function f_interval_ds(p_null boolean default false) return interval day to second is
            begin
                return case when p_null then null else interval '3 04:05:06.789' day to second end;
            end;

            function f_interval_ym(p_null boolean default false) return interval year to month is
            begin
                return case when p_null then null else interval '2-5' year to month end;
            end;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create function "CALL_Mixed_Case"("pValue" number) return number is
        begin
            return "pValue" * 2;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package call_objects as
            type t_number_map is table of number index by pls_integer;
            function make_point(p_x number, p_y number, p_label varchar2) return call_point;
            function make_polygon(p_name varchar2, p_sides number) return call_polygon;
            function split_csv(p_csv varchar2) return call_string_varray;
            function sparse_numbers return call_number_list;
            function echo_numbers(p_numbers call_number_list) return call_number_list;
            function echo_map(p_map t_number_map) return t_number_map;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body call_objects as
            function make_point(p_x number, p_y number, p_label varchar2) return call_point is
            begin
                return call_point(p_x, p_y, p_label);
            end;

            -- p_sides vertices on the unit circle, labelled 'v1' .. 'vN'.
            function make_polygon(p_name varchar2, p_sides number) return call_polygon is
                l_vertices call_point_list := call_point_list();
                l_angle number;
            begin
                for i in 1 .. p_sides loop
                    l_angle := 2 * acos(-1) * (i - 1) / p_sides;
                    l_vertices.extend;
                    l_vertices(i) := call_point(round(cos(l_angle), 6), round(sin(l_angle), 6), 'v' || i);
                end loop;
                return call_polygon(p_name, l_vertices);
            end;

            function split_csv(p_csv varchar2) return call_string_varray is
                l_parts call_string_varray := call_string_varray();
            begin
                if p_csv is null then
                    return l_parts;
                end if;
                for i in 1 .. regexp_count(p_csv, ',') + 1 loop
                    l_parts.extend;
                    l_parts(i) := regexp_substr(p_csv, '([^,]*)(,|$)', 1, i, null, 1);
                end loop;
                return l_parts;
            end;

            -- 1 .. 5 with 2 and 4 deleted.
            function sparse_numbers return call_number_list is
                l_numbers call_number_list := call_number_list(1, 2, 3, 4, 5);
            begin
                l_numbers.delete(2);
                l_numbers.delete(4);
                return l_numbers;
            end;

            function echo_numbers(p_numbers call_number_list) return call_number_list is
            begin
                return p_numbers;
            end;

            function echo_map(p_map t_number_map) return t_number_map is
            begin
                return p_map;
            end;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package call_json as
            function f_json(p_null boolean default false) return json;
            function f_vector(p_null boolean default false) return vector;
            function f_sparse return vector;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body call_json as
            function f_json(p_null boolean default false) return json is
            begin
                return case when p_null then null else json('{"a": [1, 2.5]}') end;
            end;

            function f_vector(p_null boolean default false) return vector is
            begin
                return case when p_null then null else to_vector('[1.5, 2]', 2, float32) end;
            end;

            function f_sparse return vector is
            begin
                return to_vector('[10, [3], [-1]]', 10, int8, sparse);
            end;
        end;
        SQL);
});

describe('procedures', function (): void {
    it('should be able to read its out and in out parameters by name', function (): void {
        $binds = ['p_num' => 21, 'o_doubled' => new Out\Number(), 'o_label' => new Out\Varchar(), 'io_text' => new InOut\Varchar('hi')];

        $execution = connect()->procedure('call_pkg.echo', $binds);

        expect($execution)->toHaveOutValues(['o_doubled' => 42, 'o_label' => 'default', 'IO_TEXT' => 'hi!']);
    });

    it('gives a complete execution', function (): void {
        $execution = connect()->procedure('call_pkg.grow', ['io_text' => new InOut\Varchar('a'), 'p_length' => 3]);

        expect($execution->affected())->toBe(0)
            ->and($execution->warning())->toBeNull()
            ->and($execution)->toHaveOutValues(['io_text' => 'aaa']);
    });

    it('should not be able to read rows from a procedure', function (): void {
        $execution = connect()->procedure('call_pkg.grow', ['io_text' => new InOut\Varchar('a'), 'p_length' => 3]);

        expect(fn (): Cursor => $execution->rows())->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toStartWith('The statement is not a query')
                ->and($usageException->sql())->toBe('BEGIN call_pkg.grow(io_text => :b1, p_length => :b2); END;')
                ->and($usageException->call())->toBe('call_pkg.grow');
        });
    });

    it('should be able to read a varchar2 out value of the largest size', function (string $character, int $length, string $expected): void {
        $execution = connect()->procedure('call_pkg.repeat_out', ['p_char' => $character, 'p_length' => $length, 'o_str' => new Out\Varchar()]);

        expect($execution)->toHaveOutValues(['o_str' => $expected]);
    })->with([
        '32767 ascii bytes' => ['x', 32767, str_repeat('x', 32767)],
        '16383 two byte characters' => ['ç', 16383, str_repeat('ç', 16383)],
    ]);

    it('should be able to grow an in out varchar2 to the largest size', function (string | null $start): void {
        $execution = connect()->procedure('call_pkg.grow', ['io_text' => new InOut\Varchar($start), 'p_length' => 32767]);

        expect($execution)->toHaveOutValues(['io_text' => str_repeat('a', 32767)]);
    })->with([null, 'a']);

    it('should not be able to read an out value of a name that has none', function (): void {
        $execution = connect()->procedure('call_pkg.echo', ['p_num' => 1, 'P_Label' => 'x', 'o_doubled' => new Out\Number(), 'o_label' => new Out\Varchar(), 'io_text' => new InOut\Varchar(null)]);

        expect(fn (): OutValue => $execution->out('nothing'))->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toBe("No OUT bind is named 'nothing'; they are 'o_doubled', 'o_label', 'io_text'.")
                ->and($usageException->sql())->toBe('BEGIN call_pkg.echo(p_num => :b1, P_Label => :b2, o_doubled => :b3, o_label => :b4, io_text => :b5); END;')
                ->and($usageException->call())->toBe('call_pkg.echo');
        });
    });
});

describe('function results', function (): void {
    it('should be able to read the value of its return type', function (string $function, string $terminal, mixed $expected): void {
        $pending = connect()->function($function);

        $value = $pending->$terminal();

        expect($value)->toBe($expected);
    })->with([
        ['call_pkg.f_varchar', 'varchar', 'text'],
        ['call_pkg.f_nvarchar', 'nVarchar', 'Ação 日本'],
        ['call_pkg.f_char', 'char', 'AB   '],
        ['call_pkg.f_nchar', 'nChar', 'ç    '],
        ['call_pkg.f_binary_float', 'binaryFloat', 0.5],
        ['call_pkg.f_binary_double', 'binaryDouble', 0.1],
        ['call_pkg.f_pls_integer', 'plsInteger', -7],
        ['call_pkg.f_boolean', 'boolean', true],
        ['call_pkg.f_raw', 'raw', "\x00\xff\x10"],
        ['call_json.f_json', 'json', ['a' => [1, '2.5']]],
        ['call_json.f_vector', 'vector', [1.5, 2.0]],
    ]);

    it('should be able to read an integral number', function (): void {
        $pending = connect()->function('call_pkg.f_number', ['p_value' => 42]);

        $value = $pending->number();

        expect($value)->toBe(42);
    });

    it('should be able to read a decimal number as its exact string', function (): void {
        $pending = connect()->function('call_pkg.f_number', ['p_value' => new In\Number('12.5')]);

        $value = $pending->number();

        expect($value)->toBe('12.5');
    });

    it('should be able to read a decimal number as a float under the float number mode', function (): void {
        $options = new Options(values: new ValueMapping(numbers: NumberMode::Float));
        $pending = connect()->function('call_pkg.f_number', ['p_value' => new In\Number('12.5')], $options);

        $value = $pending->number();

        expect($value)->toBe(12.5);
    });

    it('should be able to read the numbers of a json as floats under the float number mode', function (): void {
        $options = new Options(values: new ValueMapping(numbers: NumberMode::Float));
        $pending = connect()->function('call_json.f_json', [], $options);

        $value = $pending->json();

        expect($value)->toBe(['a' => [1, 2.5]]);
    });

    it('should be able to read an object', function (): void {
        $pending = connect()->function('call_objects.make_point', ['p_x' => new In\Number('1.5'), 'p_y' => -2, 'p_label' => 'p']);

        $value = $pending->struct('call_point');

        expect($value)->toBe(['X' => '1.5', 'Y' => -2, 'LABEL' => 'p']);
    });

    it('should be able to read an object with a collection attribute under the lower key case', function (): void {
        $pending = connect()->function('call_objects.make_polygon', ['p_name' => 'tri', 'p_sides' => 1], new Options(keyCase: KeyCase::Lower));

        $value = $pending->struct('CALL_POLYGON');

        expect($value)->toBe(['name' => 'tri', 'vertices' => [['x' => 1, 'y' => 0, 'label' => 'v1']]]);
    });

    it('should be able to read a varray with nulls', function (): void {
        $pending = connect()->function('call_objects.split_csv', ['p_csv' => 'a,,b']);

        $value = $pending->collection('call_string_varray');

        expect($value)->toBe(['a', null, 'b']);
    });

    it('should be able to read an empty collection', function (): void {
        $pending = connect()->function('call_objects.split_csv', ['p_csv' => null]);

        $value = $pending->collection('call_string_varray');

        expect($value)->toBe([]);
    });

    it('should be able to read a sparse nested table as a list', function (): void {
        $pending = connect()->function('call_objects.sparse_numbers');

        $value = $pending->collection('call_number_list');

        expect($value)->toBe([1, 3, 5]);
    });

    it('should be able to read an associative array with its keys in order', function (): void {
        $pending = connect()->function('call_objects.echo_map', ['p_map' => new In\Indexed('call_objects.t_number_map', [3 => 6, -1 => 5])]);

        $value = $pending->indexed('call_objects.t_number_map');

        expect($value)->toBe([-1 => 5, 3 => 6]);
    });

    it('gives an empty associative array for a null one', function (): void {
        $pending = connect()->function('call_objects.echo_map', ['p_map' => new In\Indexed('call_objects.t_number_map', null)]);

        $value = $pending->indexed('call_objects.t_number_map');

        expect($value)->toBe([]);
    });

    it('should be able to read a sparse vector as a sparse vector', function (): void {
        $pending = connect()->function('call_json.f_sparse');

        $vector = $pending->vector();

        expect($vector)->toEqual(new SparseVector(10, [3 => -1]));
    });

    it('should be able to read a rowid as text', function (): void {
        $connection = connect();
        $rowid = $connection->select('select rowidtochar(rowid) from call_rows where id = 1')->value();

        $value = $connection->function('call_pkg.f_rowid')->rowid();

        expect($value)->toBe($rowid);
    });

    it('gives null for a null return value', function (string $function, string $terminal): void {
        $pending = connect()->function($function, ['p_null' => true]);

        $value = $pending->$terminal();

        expect($value)->toBeNull();
    })->with([
        ['call_pkg.f_varchar', 'varchar'],
        ['call_pkg.f_nvarchar', 'nVarchar'],
        ['call_pkg.f_char', 'char'],
        ['call_pkg.f_nchar', 'nChar'],
        ['call_pkg.f_binary_float', 'binaryFloat'],
        ['call_pkg.f_binary_double', 'binaryDouble'],
        ['call_pkg.f_pls_integer', 'plsInteger'],
        ['call_pkg.f_boolean', 'boolean'],
        ['call_pkg.f_raw', 'raw'],
        ['call_pkg.f_rowid', 'rowid'],
        ['call_pkg.f_date', 'date'],
        ['call_pkg.f_timestamp', 'timestamp'],
        ['call_pkg.f_timestamp_tz', 'timestampTz'],
        ['call_pkg.f_timestamp_ltz', 'timestampLtz'],
        ['call_pkg.f_interval_ds', 'intervalDs'],
        ['call_pkg.f_interval_ym', 'intervalYm'],
        ['call_json.f_json', 'json'],
        ['call_json.f_vector', 'vector'],
    ]);

    it('gives null for a null number', function (): void {
        $pending = connect()->function('call_pkg.f_number', ['p_value' => null]);

        $value = $pending->number();

        expect($value)->toBeNull();
    });

    it('gives null for a null collection', function (): void {
        $pending = connect()->function('call_objects.echo_numbers', ['p_numbers' => new In\Collection('call_number_list', null)]);

        $value = $pending->collection('call_number_list');

        expect($value)->toBeNull();
    });

    it('should be able to read dates as php objects in the php zone', function (string $terminal, string $function, string $expected): void {
        $value = inTimeZone('America/Sao_Paulo', fn (): mixed => connect()->function($function)->$terminal());

        expect(temporalText($value))->toBe($expected);
    })->with([
        ['date', 'call_pkg.f_date', '+2026-03-01 10:00:00.000000 America/Sao_Paulo'],
        ['timestamp', 'call_pkg.f_timestamp', '+2026-03-01 10:00:00.123456 America/Sao_Paulo'],
        ['timestampTz', 'call_pkg.f_timestamp_tz', '+2026-03-01 10:00:00.123456 +05:45'],
        ['timestampLtz', 'call_pkg.f_timestamp_ltz', '+2026-03-01 10:00:00.000000 America/Sao_Paulo'],
        ['intervalDs', 'call_pkg.f_interval_ds', '+0Y0M3DT4H5M6S.789000'],
        ['intervalYm', 'call_pkg.f_interval_ym', '+2Y5M0DT0H0M0S.000000'],
    ]);

    it('should be able to read dates as iso text under the string temporal mode', function (string $terminal, string $function, string $expected): void {
        $options = new Options(values: new ValueMapping(temporals: TemporalMode::String));

        $value = inTimeZone('America/Sao_Paulo', fn (): mixed => connect()->function($function, [], $options)->$terminal());

        expect($value)->toBe($expected);
    })->with([
        ['date', 'call_pkg.f_date', '2026-03-01 10:00:00'],
        ['timestamp', 'call_pkg.f_timestamp', '2026-03-01 10:00:00.123456000'],
        ['timestampTz', 'call_pkg.f_timestamp_tz', '2026-03-01 10:00:00.123456000 +05:45'],
        ['timestampLtz', 'call_pkg.f_timestamp_ltz', '2026-03-01 10:00:00.000000000 -03:00'],
    ]);

    it('should not be able to read a collection as an object', function (): void {
        $pending = connect()->function('call_objects.split_csv', ['p_csv' => 'a']);

        expect(fn (): array | null => $pending->struct('call_string_varray'))->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toStartWith('The return value of call_objects.split_csv: ')
                ->toEndWith('.CALL_STRING_VARRAY is a Collection type (nested table or VARRAY), not an Object type; use Collection, not Struct.')
                ->and($usageException->call())->toBe('call_objects.split_csv');
        });
    });

    it('should not be able to bind an out or in out parameter', function (InOut\Number | Out\Number $bind): void {
        expect(fn (): PendingFunction => connect()->function('call_pkg.f_number', ['p_value' => $bind]))->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toBe("Parameter 'p_value' takes an OUT or IN OUT bind, but function() reads only the return value; call call_pkg.f_number in an Anonymous block through run() to read it.")
                ->and($usageException->call())->toBe('call_pkg.f_number')
                ->and($usageException->sql())->toBeNull();
        });
    })->with([new Out\Number(), new InOut\Number(1)]);
});

describe('call names', function (): void {
    it('should be able to call a name under oracle naming rules', function (string $name, array $binds, int $expected): void {
        /** @var array<string, mixed> $binds */
        $pending = connect()->function($name, $binds);

        $value = $pending->number();

        expect($value)->toBe($expected);
    })->with([
        'quoted mixed case, with a quoted parameter' => ['"CALL_Mixed_Case"', ['"pValue"' => 21], 42],
        'schema qualified, quoted' => [fn (): string => TestCase::config()->user . '."CALL_Mixed_Case"', ['"pValue"' => 4], 8],
        'schema qualified, in a package' => [fn (): string => TestCase::config()->user . '.call_pkg.f_number', ['P_VALUE' => 3], 3],
        'unquoted mixed case' => ['CALL_PKG.F_Number', ['p_value' => 7], 7],
    ]);

    it('should not be able to call an invalid name', function (string $name, string $message, string $verb): void {
        expect(fn (): mixed => connect()->$verb($name))->toThrow(function (UsageException $usageException) use ($name, $message): void {
            expect($usageException->getMessage())->toContain($message)
                ->and($usageException->call())->toBe($name)
                ->and($usageException->sql())->toBeNull();
        });
    })->with([
        'four parts' => ['a.b.c.d', "Call name 'a.b.c.d' has 4 parts; a name has at most 3: schema.package.name."],
        'an unterminated quote' => ['call_pkg."f_number', "Call name 'call_pkg.\"f_number' is not valid: it has an unterminated quote."],
        'a semicolon' => ['call_pkg.echo;call_pkg.fail', "Call name 'call_pkg.echo;call_pkg.fail' is not valid: each dot-separated part must be an identifier (a letter, then letters, digits, _, $ or #) or a double-quoted name, of at most 128 bytes."],
        'a whitespace' => ['call_pkg. echo', "Call name 'call_pkg. echo' is not valid"],
        'a comment' => ['call_pkg.echo--', "Call name 'call_pkg.echo--' is not valid"],
        'an empty name' => ['', "Call name '' is not valid"],
        'an empty part' => ['call_pkg..echo', "Call name 'call_pkg..echo' is not valid"],
        'a trailing dot' => ['call_pkg.', "Call name 'call_pkg.' is not valid"],
        'empty quotes' => ['""', "Call name '\"\"' is not valid"],
        'a leading digit' => ['1fx', "Call name '1fx' is not valid"],
        'a part too long' => [str_repeat('a', 129), 'is not valid: each dot-separated part must be an identifier (a letter, then letters, digits, _, $ or #) or a double-quoted name, of at most 128 bytes.'],
        'a database link' => ['call_pkg.echo@remote', "Call name 'call_pkg.echo@remote' is not valid: each dot-separated part must be an identifier (a letter, then letters, digits, _, $ or #) or a double-quoted name, of at most 128 bytes. Database links (@) are not supported."],
    ])->with(['procedure', 'function']);

    it('should not be able to pass an invalid parameter name', function (array $binds, string $message, string $verb): void {
        expect(fn (): mixed => connect()->$verb('call_pkg.echo', $binds))->toThrow(function (UsageException $usageException) use ($message): void {
            expect($usageException->getMessage())->toContain($message)
                ->and($usageException->call())->toBe('call_pkg.echo')
                ->and($usageException->sql())->toBeNull();
        });
    })->with([
        'a space' => [['p num' => 1], "Parameter name 'p num' is not valid: a parameter name must be an identifier (a letter, then letters, digits, _, $ or #) or a double-quoted name, of at most 128 bytes."],
        'a colon' => [[':p_num' => 1], "Parameter name ':p_num' is not valid"],
        'a dot' => [['fx.p_num' => 1], "Parameter name 'fx.p_num' is not valid: a parameter name must be an identifier (a letter, then letters, digits, _, $ or #) or a double-quoted name, of at most 128 bytes."],
        'a name breaking out' => [['p_num => 1); call_pkg.fail(p_value => 1' => 1], "Parameter name 'p_num => 1); call_pkg.fail(p_value => 1' is not valid"],
        'parameters by position' => [[1, 2], 'Call parameters are passed by name, but key 0 is an integer (is the array a list?); key every value by its parameter name.'],
        'one parameter twice' => [['p_num' => 1, 'P_NUM' => 2], "Parameters 'p_num' and 'P_NUM' name the same parameter; keep one of them."],
        'one parameter quoted and not' => [['p_num' => 1, '"P_NUM"' => 2], "Parameters 'p_num' and '\"P_NUM\"' name the same parameter"],
    ])->with(['procedure', 'function']);
});

describe('the call cache', function (): void {
    it('should be able to repeat a call with other values', function (): void {
        $connection = connect();
        $binds = ['o_doubled' => new Out\Number(), 'o_label' => new Out\Varchar(), 'io_text' => new InOut\Varchar('hi')];
        $connection->procedure('call_pkg.echo', ['p_num' => 21, ...$binds]);

        $execution = $connection->procedure('call_pkg.echo', ['p_num' => 5, ...$binds]);

        expect($execution)->toHaveOutValues(['o_doubled' => 10]);
    });

    it('should not be able to call a name that collides with a cached call', function (): void {
        $connection = connect();
        $binds = ['o_doubled' => new Out\Number(), 'o_label' => new Out\Varchar(), 'io_text' => new InOut\Varchar('hi')];
        $connection->procedure('call_pkg.echo', ['p_num' => 21, ...$binds]);

        expect(fn (): Execution => $connection->procedure("call_pkg.echo\0p_num", $binds))->toThrow(UsageException::class, "Call name 'call_pkg.echo\0p_num' is not valid");
    });

    it('should be able to run a call after more call shapes than the cache keeps', function (): void {
        $connection = connect();
        $connection->function('call_pkg.f_number', ['p_value' => 1])->number();
        foreach (range(1, 256) as $i) {
            $connection->function("never_called_$i");
        }

        $value = $connection->function('call_pkg.f_number', ['p_value' => 2])->number();

        expect($value)->toBe(2);
    });
});

describe('failing calls', function (): void {
    it('names the procedure and its block when the procedure fails', function (): void {
        expect(fn (): Execution => connect()->procedure('call_pkg.fail', ['p_value' => 'x']))->toThrow(function (QueryException $queryException): void {
            expect($queryException->getCode())->toBe(20046)
                ->and($queryException->getMessage())->toStartWith('ORA-20046: call_pkg.fail raised')
                ->and($queryException->sql())->toBe('BEGIN call_pkg.fail(p_value => :b1); END;')
                ->and($queryException->call())->toBe('call_pkg.fail');
        });
    });

    it('names the function and its block when the function fails', function (): void {
        $pending = connect()->function('call_pkg.f_fail', ['p_value' => 'x']);

        expect(fn (): float | int | string | null => $pending->number())->toThrow(function (QueryException $queryException): void {
            expect($queryException->getCode())->toBe(20046)
                ->and($queryException->getMessage())->toStartWith('ORA-20046: call_pkg.f_fail raised')
                ->and($queryException->sql())->toBe('BEGIN :b0 := call_pkg.f_fail(p_value => :b1); END;')
                ->and($queryException->call())->toBe('call_pkg.f_fail');
        });
    });

    it('names the parameter and the procedure on a bind error', function (): void {
        expect(fn (): Execution => connect()->procedure('call_pkg.fail', ['P_Value' => new DateTimeImmutable()]))->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toBe("Bind 'P_Value': a DateTimeInterface does not bind by itself; use In\\Date or In\\Timestamp.")
                ->and($usageException->call())->toBe('call_pkg.fail');
        });
    });

    it('names the parameter and the function on a bind error', function (): void {
        $pending = connect()->function('call_pkg.f_fail', ['P_Value' => new DateTimeImmutable()]);

        expect(fn (): float | int | string | null => $pending->number())->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toBe("Bind 'P_Value': a DateTimeInterface does not bind by itself; use In\\Date or In\\Timestamp.")
                ->and($usageException->call())->toBe('call_pkg.f_fail');
        });
    });

    it('passes the exception of another backend to the caller as it was thrown', function (): void {
        $failure = new class ('the backend failed') extends RuntimeException implements OracleException {
            #[Override]
            public function sql(): string | null
            {
                return null;
            }

            #[Override]
            public function call(): string | null
            {
                return null;
            }
        };
        $driver = $this->createStub(Session::class);
        $driver->method('execute')->willThrowException($failure);
        $connection = new Connection($driver, TestCase::config());

        expect(fn (): Execution => $connection->procedure('any_procedure'))->toThrow(function (RuntimeException $exception) use ($failure): void {
            expect($exception)->toBe($failure);
        });
    });
});
