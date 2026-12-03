<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Values\ObjectTest;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Rajska\Oracle\Database\Binds\Bindable;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Contracts\Driver\Response;
use Rajska\Oracle\Database\DataType\Type;
use Rajska\Oracle\Database\Exceptions\OracleException;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UnsupportedException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\TemporalMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create type obj_point as object (x number, y number, label varchar2(30))');
    schema()->run('create type obj_point_list as table of obj_point');
    schema()->run('create type obj_number_list as table of number');
    schema()->run('create type obj_number_matrix as table of obj_number_list');
    schema()->run('create type obj_string_varray as varray(10) of varchar2(100)');
    schema()->run('create type obj_polygon as object (name varchar2(50), vertices obj_point_list)');
    schema()->run('create type "OBJ_Mixed_Point" as object ("x" number, y number)');
    schema()->run(<<<'SQL'
        create type obj_all_scalars as object (
            c_char char(5),
            c_nchar nchar(5),
            c_varchar varchar2(20),
            c_nvarchar nvarchar2(20),
            c_raw raw(10),
            c_number number,
            c_float binary_float,
            c_double binary_double,
            c_boolean boolean,
            c_date date,
            c_ts timestamp(9),
            c_tstz timestamp(9) with time zone,
            c_tsltz timestamp(9) with local time zone,
            c_ids interval day(9) to second(9),
            c_iym interval year(9) to month
        )
        SQL);
    schema()->run('create type obj_tstz_holder as object (moment timestamp with time zone)');
    schema()->run('create type obj_lob_holder as object (id number, doc clob, ndoc nclob, bin blob)');
    schema()->run('create type obj_xml_holder as object (id number, doc sys.xmltype)');
    schema()->run('create type obj_ref_holder as object (id number, target ref obj_point)');
    schema()->run('create type obj_bfile_holder as object (id number, f bfile)');
    schema()->run('create type obj_animal as object (name varchar2(20)) not final');
    schema()->run('create type obj_dog under obj_animal (breed varchar2(20))');
    schema()->run('create synonym obj_point_alias for obj_point');

    schema()->run(<<<'SQL'
        create table obj_shapes (id number(10) primary key, center obj_point, tags obj_string_varray, outline obj_point_list)
            nested table outline store as obj_shapes_outline
        SQL);
    schema()->run(<<<'SQL'
        insert into obj_shapes values (
            1,
            obj_point(1.5, -2, 'center'),
            obj_string_varray('red', unistr('caf\00e9')),
            obj_point_list(obj_point(0, 0, 'a'), obj_point(1, 0, 'b'), obj_point(0, 1, null))
        )
        SQL);
    schema()->run('insert into obj_shapes values (2, null, null, null)');
    schema()->run('insert into obj_shapes values (3, obj_point(null, null, null), obj_string_varray(), obj_point_list())');
    schema()->run('create table obj_all_scalars_tab (id number(10) primary key, value obj_all_scalars)');
    schema()->run(<<<'SQL'
        insert into obj_all_scalars_tab values (
            1,
            obj_all_scalars(
                'ab', unistr('\00e7'), unistr('h\00e9llo'), unistr('\65e5\672c'), hextoraw('00FF80'),
                12.5, 0.1f, 0.1d, true,
                to_date('2026-03-01 10:00:00', 'YYYY-MM-DD HH24:MI:SS'),
                timestamp '2026-03-01 10:00:00.123456789',
                timestamp '2026-03-01 10:00:00.123456789 +05:45',
                timestamp '2026-03-01 10:00:00.123456789 +00:00',
                interval '3 04:05:06.789' day to second,
                interval '2-5' year to month
            )
        )
        SQL);
    schema()->run('insert into obj_all_scalars_tab values (2, obj_all_scalars(null, null, null, null, null, null, null, null, null, null, null, null, null, null, null))');
    schema()->run('create table obj_animals (id number(10) primary key, animal obj_animal)');
    schema()->run("insert into obj_animals values (1, obj_animal('cat'))");
    schema()->run("insert into obj_animals values (2, obj_dog('rex', 'labrador'))");

    schema()->run(<<<'SQL'
        create package obj_pkg as
            type t_number_map is table of number index by pls_integer;
            function make_point(p_x number, p_y number, p_label varchar2) return obj_point;
            procedure move_point(io_point in out obj_point, p_dx number, p_dy number);
            function count_vertices(p_polygon obj_polygon) return number;
            function sum_numbers(p_numbers obj_number_list) return number;
            procedure reverse_numbers(p_numbers obj_number_list, o_reversed out obj_number_list);
            procedure append_tag(io_tags in out obj_string_varray, p_tag varchar2);
            function sum_map(p_map t_number_map) return number;
            procedure fill_map(p_count number, o_map out t_number_map);
            function points(p_count number) return obj_point_list pipelined;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body obj_pkg as
            function make_point(p_x number, p_y number, p_label varchar2) return obj_point is
            begin
                return obj_point(p_x, p_y, p_label);
            end;

            procedure move_point(io_point in out obj_point, p_dx number, p_dy number) is
            begin
                io_point.x := io_point.x + p_dx;
                io_point.y := io_point.y + p_dy;
            end;

            function count_vertices(p_polygon obj_polygon) return number is
            begin
                return p_polygon.vertices.count;
            end;

            -- NULL for a NULL Collection, 0 for an empty one.
            function sum_numbers(p_numbers obj_number_list) return number is
                l_sum number := 0;
            begin
                if p_numbers is null then
                    return null;
                end if;
                for i in 1 .. p_numbers.count loop
                    l_sum := l_sum + p_numbers(i);
                end loop;
                return l_sum;
            end;

            procedure reverse_numbers(p_numbers obj_number_list, o_reversed out obj_number_list) is
            begin
                if p_numbers is null then
                    return;
                end if;
                o_reversed := obj_number_list();
                o_reversed.extend(p_numbers.count);
                for i in 1 .. p_numbers.count loop
                    o_reversed(i) := p_numbers(p_numbers.count - i + 1);
                end loop;
            end;

            procedure append_tag(io_tags in out obj_string_varray, p_tag varchar2) is
            begin
                io_tags.extend;
                io_tags(io_tags.count) := p_tag;
            end;

            function sum_map(p_map t_number_map) return number is
                l_sum number := 0;
                l_key pls_integer := p_map.first;
            begin
                while l_key is not null loop
                    l_sum := l_sum + p_map(l_key);
                    l_key := p_map.next(l_key);
                end loop;
                return l_sum;
            end;

            -- Sparse keys 10, 20, ... holding 1, 2, ...
            procedure fill_map(p_count number, o_map out t_number_map) is
            begin
                for i in 1 .. p_count loop
                    o_map(i * 10) := i;
                end loop;
            end;

            function points(p_count number) return obj_point_list pipelined is
            begin
                for i in 1 .. p_count loop
                    pipe row (obj_point(i, i * i, 'P' || i));
                end loop;
                return;
            end;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package obj_kinds as
            type t_record is record (id pls_integer, name varchar2(20), flag boolean);
            type t_numbers is table of number;
            type t_point_map is table of obj_point index by pls_integer;
            type t_string_map is table of varchar2(20) index by varchar2(10);
            function sparse_numbers return obj_number_list;
            function string_map return t_string_map;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body obj_kinds as
            -- 1 .. 5 with 2 and 4 deleted.
            function sparse_numbers return obj_number_list is
                l_numbers obj_number_list := obj_number_list(1, 2, 3, 4, 5);
            begin
                l_numbers.delete(2);
                l_numbers.delete(4);
                return l_numbers;
            end;

            function string_map return t_string_map is
                l_map t_string_map;
            begin
                l_map('a') := 'x';
                l_map('b') := 'y';
                return l_map;
            end;
        end;
        SQL);
});

describe('reading objects', function (): void {
    it('should be able to read object and collection columns as arrays', function (): void {
        $rows = $this->rows(session(), 'select * from obj_shapes order by id');

        expect($rows)->toBe([
            [
                'ID' => 1,
                'CENTER' => ['X' => '1.5', 'Y' => -2, 'LABEL' => 'center'],
                'TAGS' => ['red', 'café'],
                'OUTLINE' => [['X' => 0, 'Y' => 0, 'LABEL' => 'a'], ['X' => 1, 'Y' => 0, 'LABEL' => 'b'], ['X' => 0, 'Y' => 1, 'LABEL' => null]],
            ],
            ['ID' => 2, 'CENTER' => null, 'TAGS' => null, 'OUTLINE' => null],
            ['ID' => 3, 'CENTER' => ['X' => null, 'Y' => null, 'LABEL' => null], 'TAGS' => [], 'OUTLINE' => []],
        ]);
    });

    it('should be able to read object and collection columns from a ref cursor', function (): void {
        $cursor = session()->execute('begin open :o for select * from obj_shapes order by id; end;', ['o' => new Out\RefCursor()], $this->options())->outValues()['o'][0];
        assert($cursor instanceof Cursor);

        $rows = $cursor->fetchBatch();

        expect($rows)->toBe([
            [
                'ID' => 1,
                'CENTER' => ['X' => '1.5', 'Y' => -2, 'LABEL' => 'center'],
                'TAGS' => ['red', 'café'],
                'OUTLINE' => [['X' => 0, 'Y' => 0, 'LABEL' => 'a'], ['X' => 1, 'Y' => 0, 'LABEL' => 'b'], ['X' => 0, 'Y' => 1, 'LABEL' => null]],
            ],
            ['ID' => 2, 'CENTER' => null, 'TAGS' => null, 'OUTLINE' => null],
            ['ID' => 3, 'CENTER' => ['X' => null, 'Y' => null, 'LABEL' => null], 'TAGS' => [], 'OUTLINE' => []],
        ]);
    });

    it('should be able to read object and collection columns from an implicit result', function (): void {
        [$cursor] = session()->execute('declare c sys_refcursor; begin open c for select * from obj_shapes order by id; dbms_sql.return_result(c); end;', [], $this->options())->implicitResults();

        $rows = $cursor->fetchBatch();

        expect($rows)->toBe([
            [
                'ID' => 1,
                'CENTER' => ['X' => '1.5', 'Y' => -2, 'LABEL' => 'center'],
                'TAGS' => ['red', 'café'],
                'OUTLINE' => [['X' => 0, 'Y' => 0, 'LABEL' => 'a'], ['X' => 1, 'Y' => 0, 'LABEL' => 'b'], ['X' => 0, 'Y' => 1, 'LABEL' => null]],
            ],
            ['ID' => 2, 'CENTER' => null, 'TAGS' => null, 'OUTLINE' => null],
            ['ID' => 3, 'CENTER' => ['X' => null, 'Y' => null, 'LABEL' => null], 'TAGS' => [], 'OUTLINE' => []],
        ]);
    });

    it('should be able to read the objects of a pipelined function as arrays', function (): void {
        $rows = $this->rows(session(), 'select value(t) as p from table(obj_pkg.points(2)) t');

        expect($rows)->toBe([
            ['P' => ['X' => 1, 'Y' => 1, 'LABEL' => 'P1']],
            ['P' => ['X' => 2, 'Y' => 4, 'LABEL' => 'P2']],
        ]);
    });

    it('should be able to describe object and collection columns with their type', function (): void {
        $session = session();
        $schema = $this->value($session, "select sys_context('userenv', 'current_schema') from dual");
        assert(\is_string($schema));
        $cursor = $this->cursor($session, 'select center, tags, outline from obj_shapes');

        [$center, $tags, $outline] = $cursor->columns();

        expect($center)->toMatchArray(['type' => Type::Object->value, 'objectType' => "$schema.OBJ_POINT"])
            ->and($tags)->toMatchArray(['type' => Type::Collection->value, 'objectType' => "$schema.OBJ_STRING_VARRAY"])
            ->and($outline)->toMatchArray(['type' => Type::Collection->value, 'objectType' => "$schema.OBJ_POINT_LIST"]);
    });
});

describe('attributes', function (): void {
    it('should be able to key attributes in the key case of the row', function (): void {
        $rows = $this->rows(
            session(),
            "select center, obj_point_list(obj_point(0, 0, 'a')) from obj_shapes where id = 1",
            options: $this->options(rowShape: RowShape::List, keyCase: KeyCase::Lower),
        );

        expect($rows)->toBe([[['x' => '1.5', 'y' => -2, 'label' => 'center'], [['x' => 0, 'y' => 0, 'label' => 'a']]]]);
    });

    it('should be able to keep the case of a quoted attribute name', function (): void {
        $rows = $this->rows(session(), 'select "OBJ_Mixed_Point"(1, 2) as p from dual');

        expect($rows)->toBe([['P' => ['x' => 1, 'Y' => 2]]]);
    });

    it('should be able to map attributes as columns under the default mapping', function (): void {
        $session = session();

        $rows = inTimeZone('America/Sao_Paulo', fn (): array => $this->rows($session, 'select value from obj_all_scalars_tab where id = 1'));

        $value = $rows[0]['VALUE'];
        assert(\is_array($value));
        expect(array_map(temporalText(...), $value))->toBe([
            'C_CHAR' => 'ab   ',
            'C_NCHAR' => 'ç    ',
            'C_VARCHAR' => 'héllo',
            'C_NVARCHAR' => '日本',
            'C_RAW' => "\x00\xff\x80",
            'C_NUMBER' => '12.5',
            'C_FLOAT' => 0.1,
            'C_DOUBLE' => 0.1,
            'C_BOOLEAN' => true,
            'C_DATE' => '+2026-03-01 10:00:00.000000 America/Sao_Paulo',
            'C_TS' => '+2026-03-01 10:00:00.123456 America/Sao_Paulo',
            'C_TSTZ' => '+2026-03-01 10:00:00.123456 +05:45',
            // Stored at UTC: 07:00 in São Paulo.
            'C_TSLTZ' => '+2026-03-01 07:00:00.123456 America/Sao_Paulo',
            'C_IDS' => '+0Y0M3DT4H5M6S.789000',
            'C_IYM' => '+2Y5M0DT0H0M0S.000000',
        ]);
    });

    it('should be able to read null attributes as null', function (): void {
        $rows = $this->rows(session(), 'select value from obj_all_scalars_tab where id = 2');

        expect($rows)->toBe([[
            'VALUE' => ['C_CHAR' => null, 'C_NCHAR' => null, 'C_VARCHAR' => null, 'C_NVARCHAR' => null, 'C_RAW' => null, 'C_NUMBER' => null, 'C_FLOAT' => null, 'C_DOUBLE' => null, 'C_BOOLEAN' => null, 'C_DATE' => null, 'C_TS' => null, 'C_TSTZ' => null, 'C_TSLTZ' => null, 'C_IDS' => null, 'C_IYM' => null],
        ]]);
    });

    it('should be able to read a number attribute as a float under the float mapping', function (): void {
        $rows = $this->rows(session(), 'select value from obj_all_scalars_tab where id = 1', options: $this->options(values: new ValueMapping(numbers: NumberMode::Float)));

        $value = $rows[0]['VALUE'];
        assert(\is_array($value));
        expect($value['C_NUMBER'])->toBe(12.5);
    });

    it('should be able to read temporal attributes as text and keep intervals as objects under the string mapping', function (): void {
        $session = session();

        $rows = inTimeZone('America/Sao_Paulo', fn (): array => $this->rows($session, 'select value from obj_all_scalars_tab where id = 1', options: $this->options(values: new ValueMapping(temporals: TemporalMode::String))));

        $value = $rows[0]['VALUE'];
        assert(\is_array($value));
        expect($value['C_DATE'])->toBe('2026-03-01 10:00:00')
            ->and($value['C_TS'])->toBe('2026-03-01 10:00:00.123456789')
            ->and($value['C_TSTZ'])->toBe('2026-03-01 10:00:00.123456789 +05:45')
            ->and($value['C_TSLTZ'])->toBe('2026-03-01 07:00:00.123456789 -03:00')
            ->and($value['C_IDS'])->toBeInstanceOf(DateInterval::class);
    });

    it('should be able to key attributes in the lower key case', function (): void {
        $rows = $this->rows(session(), 'select value from obj_all_scalars_tab where id = 1', options: $this->options(keyCase: KeyCase::Lower));

        $value = $rows[0]['value'];
        assert(\is_array($value));
        expect(array_keys($value))->toBe(['c_char', 'c_nchar', 'c_varchar', 'c_nvarchar', 'c_raw', 'c_number', 'c_float', 'c_double', 'c_boolean', 'c_date', 'c_ts', 'c_tstz', 'c_tsltz', 'c_ids', 'c_iym']);
    });

    it('should be able to read a boolean attribute from a block', function (string $flag, bool | null $expected): void {
        $values = session()->execute(
            "begin :o := obj_all_scalars(null, null, null, null, null, null, null, null, $flag, null, null, null, null, null, null); end;",
            ['o' => new Out\Struct('obj_all_scalars')],
            $this->options(),
        )->outValues();

        [$value] = $values['o'];
        assert(\is_array($value));
        expect($value['C_BOOLEAN'])->toBe($expected);
    })->with([['true', true], ['false', false], ['null', null]]);

    it('should be able to read a boolean attribute from a query', function (string $flag, bool | null $expected): void {
        $value = $this->value(session(), "select obj_all_scalars(null, null, null, null, null, null, null, null, $flag, null, null, null, null, null, null) from dual");

        assert(\is_array($value));
        expect($value['C_BOOLEAN'])->toBe($expected);
    })->with([['true', true], ['false', false], ['null', null]]);
});

describe('binding structs', function (): void {
    it('should be able to read a struct from an out bind', function (): void {
        $values = session()->execute(
            'begin :o := obj_pkg.make_point(:x, :y, :label); end;',
            ['x' => 1, 'y' => '0.5', 'label' => 'p', 'o' => new Out\Struct('obj_point')],
            $this->options(),
        )->outValues();

        expect($values['o'])->toBe([['X' => 1, 'Y' => '0.5', 'LABEL' => 'p']]);
    });

    it('should be able to bind a struct in and out', function (): void {
        $values = session()->execute(
            'begin obj_pkg.move_point(:io, 1, 2); end;',
            ['io' => new InOut\Struct('obj_point', ['x' => 1, 'y' => 1, 'label' => 'moved'])],
            $this->options(),
        )->outValues();

        expect($values['io'])->toBe([['X' => 2, 'Y' => 3, 'LABEL' => 'moved']]);
    });

    it('should be able to bind a struct holding a collection of structs', function (): void {
        $values = session()->execute(
            'begin :n := obj_pkg.count_vertices(:polygon); end;',
            [
                'polygon' => new In\Struct('obj_polygon', ['name' => 'tri', 'vertices' => [['x' => 0, 'y' => 0, 'label' => null], ['x' => 1, 'y' => 0, 'label' => null], ['x' => 0, 'y' => 1, 'label' => null]]]),
                'n' => new Out\Number(),
            ],
            $this->options(),
        )->outValues();

        expect($values['n'])->toBe([3]);
    });

    it('should be able to send each attribute as its type stores it', function (): void {
        $value = [
            'C_CHAR' => null,
            'C_NCHAR' => 'ç',
            'C_VARCHAR' => null,
            'C_NVARCHAR' => null,
            'C_RAW' => null,
            'C_NUMBER' => 0.1,
            'C_FLOAT' => null,
            'C_DOUBLE' => null,
            'C_BOOLEAN' => true,
            'C_DATE' => new DateTimeImmutable('2026-03-01 10:00:00.5', new DateTimeZone('Asia/Tokyo')),
            'C_TS' => null,
            'C_TSTZ' => new DateTimeImmutable('2026-03-01 10:00:00.5', new DateTimeZone('-03:30')),
            'C_TSLTZ' => new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('+02:00')),
            'C_IDS' => null,
            'C_IYM' => null,
        ];

        $values = session()->execute(
            "declare v obj_all_scalars := :i; begin :s := to_char(v.c_number) || '|' || to_char(v.c_date, 'YYYY-MM-DD HH24:MI:SS') || '|' || to_char(v.c_tstz, 'YYYY-MM-DD HH24:MI:SS.FF3 TZH:TZM') || '|' || to_char(sys_extract_utc(v.c_tsltz), 'YYYY-MM-DD HH24:MI:SS') || '|' || case when v.c_boolean then 'T' else 'F' end || '|' || v.c_nchar || '|'; end;",
            ['i' => new In\Struct('obj_all_scalars', $value), 's' => new Out\Varchar()],
            $this->options(),
        )->outValues();

        // A CHAR or NCHAR attribute is stored as given, unpadded.
        expect($values['s'])->toBe(['.1|2026-03-01 10:00:00|2026-03-01 10:00:00.500 -03:30|2026-03-01 08:00:00|T|ç|']);
    });

    it('should be able to tell a null struct from one with null attributes', function (): void {
        $values = session()->execute(
            "begin :null_is_null := case when :null_point is null then 'Y' else 'N' end; :all_null_is_null := case when :all_null_point is null then 'Y' else 'N' end; end;",
            [
                'null_point' => new In\Struct('obj_point', null),
                'all_null_point' => new In\Struct('obj_point', ['X' => null, 'Y' => null, 'LABEL' => null]),
                'null_is_null' => new Out\Varchar(),
                'all_null_is_null' => new Out\Varchar(),
            ],
            $this->options(),
        )->outValues();

        expect($values['null_is_null'])->toBe(['Y'])
            ->and($values['all_null_is_null'])->toBe(['N']);
    });

    it('should be able to read back a null struct apart from one with null attributes', function (): void {
        $values = session()->execute(
            'begin :point_o := :all_null_point; :null_point_o := :null_point; end;',
            [
                'null_point' => new In\Struct('obj_point', null),
                'all_null_point' => new In\Struct('obj_point', ['X' => null, 'Y' => null, 'LABEL' => null]),
                'point_o' => new Out\Struct('obj_point'),
                'null_point_o' => new Out\Struct('obj_point'),
            ],
            $this->options(),
        )->outValues();

        expect($values['point_o'])->toBe([['X' => null, 'Y' => null, 'LABEL' => null]])
            ->and($values['null_point_o'])->toBe([null]);
    });
});

describe('binding collections', function (): void {
    it('should be able to read a collection from an out bind', function (): void {
        $values = session()->execute(
            'begin obj_pkg.reverse_numbers(:numbers, :reversed); end;',
            ['numbers' => new In\Collection('obj_number_list', [1, 2.5, -3]), 'reversed' => new Out\Collection('obj_number_list')],
            $this->options(),
        )->outValues();

        expect($values['reversed'])->toBe([[-3, '2.5', 1]]);
    });

    it('should be able to bind a collection in and out', function (): void {
        $values = session()->execute(
            "begin obj_pkg.append_tag(:tags, 'z'); end;",
            ['tags' => new InOut\Collection('obj_string_varray', ['x', 'y'])],
            $this->options(),
        )->outValues();

        expect($values['tags'])->toBe([['x', 'y', 'z']]);
    });

    it('should be able to bind a collection in', function (): void {
        $values = session()->execute(
            'begin :sum := obj_pkg.sum_numbers(:numbers); end;',
            ['numbers' => new In\Collection('obj_number_list', [1, 2.5, -3]), 'sum' => new Out\Number()],
            $this->options(),
        )->outValues();

        expect($values['sum'])->toBe(['0.5']);
    });

    it('should be able to tell a null collection from an empty one', function (): void {
        $values = session()->execute(
            'begin :null_sum := obj_pkg.sum_numbers(:null_list); :empty_sum := obj_pkg.sum_numbers(:empty_list); end;',
            [
                'null_list' => new In\Collection('obj_number_list', null),
                'empty_list' => new In\Collection('obj_number_list', []),
                'null_sum' => new Out\Number(),
                'empty_sum' => new Out\Number(),
            ],
            $this->options(),
        )->outValues();

        expect($values['null_sum'])->toBe([null])
            ->and($values['empty_sum'])->toBe([0]);
    });

    it('should be able to read back a null collection', function (): void {
        $values = session()->execute(
            'begin obj_pkg.reverse_numbers(:null_list, :reversed); end;',
            ['null_list' => new In\Collection('obj_number_list', null), 'reversed' => new Out\Collection('obj_number_list')],
            $this->options(),
        )->outValues();

        expect($values['reversed'])->toBe([null]);
    });

    it('should be able to bind null elements of a collection', function (): void {
        $values = session()->execute(
            'begin obj_pkg.reverse_numbers(:with_nulls, :reversed); end;',
            ['with_nulls' => new In\Collection('obj_number_list', [null, 1, null]), 'reversed' => new Out\Collection('obj_number_list')],
            $this->options(),
        )->outValues();

        expect($values['reversed'])->toBe([[null, 1, null]]);
    });

    it('should be able to read a sparse nested table as a list', function (): void {
        $values = session()->execute('begin :o := obj_kinds.sparse_numbers; end;', ['o' => new Out\Collection('obj_number_list')], $this->options())->outValues();

        expect($values['o'])->toBe([[1, 3, 5]]);
    });
});

describe('binding associative arrays', function (): void {
    it('should be able to read an associative array from an out bind', function (): void {
        $values = session()->execute('begin obj_pkg.fill_map(3, :filled); end;', ['filled' => new Out\Indexed('obj_pkg.t_number_map')], $this->options())->outValues();

        expect($values['filled'])->toBe([[10 => 1, 20 => 2, 30 => 3]]);
    });

    it('should be able to bind an associative array in', function (): void {
        $values = session()->execute(
            'begin :sum := obj_pkg.sum_map(:map); end;',
            ['map' => new In\Indexed('obj_pkg.t_number_map', [7 => 1, -2 => 2]), 'sum' => new Out\Number()],
            $this->options(),
        )->outValues();

        expect($values['sum'])->toBe([3]);
    });

    it('should be able to bind an associative array in and out', function (): void {
        $values = session()->execute('begin :io := :io; end;', ['io' => new InOut\Indexed('obj_pkg.t_number_map', [1 => 1])], $this->options())->outValues();

        expect($values['io'])->toBe([[1 => 1]]);
    });

    it('should be able to keep the sparse and negative keys of an associative array in order', function (): void {
        $values = session()->execute(
            'begin :o := :i; end;',
            ['i' => new In\Indexed('obj_pkg.t_number_map', [10 => 2, -5 => 1, 3 => 3, -2147483648 => 4, 2147483647 => 5]), 'o' => new Out\Indexed('obj_pkg.t_number_map')],
            $this->options(),
        )->outValues();

        expect($values['o'])->toBe([[-2147483648 => 4, -5 => 1, 3 => 3, 10 => 2, 2147483647 => 5]]);
    });
});

describe('objects in dml', function (): void {
    it('should be able to insert a struct and collections', function (): void {
        $session = session();

        $response = $session->execute(
            'insert into obj_shapes (id, center, tags, outline) values (:id, :center, :tags, :outline)',
            [
                'id' => 99,
                'center' => new In\Struct('obj_point', ['x' => 5, 'y' => 6, 'label' => 'new']),
                'tags' => new In\Collection('obj_string_varray', ['t']),
                'outline' => new In\Collection('obj_point_list', []),
            ],
            $this->options(),
        );

        expect($response->rowCount())->toBe(1)
            ->and($this->rows($session, 'select center, tags, outline from obj_shapes where id = 99'))->toBe([['CENTER' => ['X' => 5, 'Y' => 6, 'LABEL' => 'new'], 'TAGS' => ['t'], 'OUTLINE' => []]]);
    });

    it('should be able to read back the struct and collection an insert returns', function (string $sql): void {
        $values = session()->execute(
            $sql,
            [
                'id' => 99,
                'center' => new In\Struct('obj_point', ['x' => 5, 'y' => 6, 'label' => 'new']),
                'tags' => new In\Collection('obj_string_varray', ['t']),
                'outline' => new In\Collection('obj_point_list', []),
                'center_o' => new Out\Struct('obj_point'),
                'tags_o' => new Out\Collection('obj_string_varray'),
            ],
            $this->options(),
        )->outValues();

        expect($values['center_o'])->toBe([['X' => 5, 'Y' => 6, 'LABEL' => 'new']])
            ->and($values['tags_o'])->toBe([['t']]);
    })->with([
        'a statement' => ['insert into obj_shapes (id, center, tags, outline) values (:id, :center, :tags, :outline) returning center, tags into :center_o, :tags_o'],
        'a block' => ['begin insert into obj_shapes (id, center, tags, outline) values (:id, :center, :tags, :outline) returning center, tags into :center_o, :tags_o; end;'],
    ]);

    it('should be able to read back the objects of every row an update returns', function (): void {
        $values = session()->execute(
            'update obj_shapes set id = id where id in (1, 2, 3) returning id, center, tags into :id_o, :center_o, :tags_o',
            ['id_o' => new Out\Number(), 'center_o' => new Out\Struct('obj_point'), 'tags_o' => new Out\Collection('obj_string_varray')],
            $this->options(),
        )->outValues();

        expect($values['id_o'])->toBe([1, 2, 3])
            ->and($values['center_o'])->toBe([['X' => '1.5', 'Y' => -2, 'LABEL' => 'center'], null, ['X' => null, 'Y' => null, 'LABEL' => null]])
            ->and($values['tags_o'])->toBe([['red', 'café'], null, []]);
    });

    it('should not be able to return a nested table column', function (string $sql): void {
        $session = session();

        expect(fn (): Response => $session->execute($sql, ['outline_o' => new Out\Collection('obj_point_list')], $this->options()))
            ->toThrow(UnsupportedException::class, 'database object stored in a LOB')
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    })->with([
        'a statement' => ['update obj_shapes set id = id where id = 1 returning outline into :outline_o'],
        'a block' => ['begin update obj_shapes set id = id where id = 1 returning outline into :outline_o; end;'],
    ]);
});

describe('tables of a collection bind', function (): void {
    it('should be able to select from a table of ten thousand ids', function (string $type, array $ids): void {
        /** @var list<int|string> $ids */
        $rows = $this->rows(session(), 'select count(*) as n, sum(column_value) as s from table(:ids)', ['ids' => new In\Collection($type, $ids)]);

        expect($rows)->toBe([['N' => 10000, 'S' => 50005000]]);
    });

    it('should be able to join a table of ten thousand ids', function (string $type, array $ids): void {
        /** @var list<int|string> $ids */
        $rows = $this->rows(
            session(),
            'select count(*) as n, sum(i.id) as s from (select level as id from dual connect by level <= 1000) i join table(:ids) t on t.column_value = i.id',
            ['ids' => new In\Collection($type, $ids)],
        );

        expect($rows)->toBe([['N' => 1000, 'S' => 500500]]);
    });
})->with([
    'sys.odcinumberlist' => ['sys.odcinumberlist', range(1, 10000)],
    'sys.odcivarchar2list' => ['sys.odcivarchar2list', array_map(strval(...), range(1, 10000))],
    'a user type' => ['obj_number_list', range(1, 10000)],
]);

describe('binding a fetched value back', function (): void {
    it('should be able to bind back a struct of every scalar type unchanged', function (ValueMapping $values): void {
        $session = session();
        $options = $this->options(values: $values);
        /** @var array<string, mixed> $value */
        $value = inTimeZone('Asia/Kathmandu', fn (): mixed => $this->rows($session, 'select value from obj_all_scalars_tab where id = 1', options: $options)[0]['VALUE']);

        $back = inTimeZone('Asia/Kathmandu', fn (): array => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_all_scalars', $value), 'o' => new Out\Struct('obj_all_scalars')], $options)->outValues());

        [$sent] = $back['o'];
        assert(\is_array($sent));
        expect(array_map(temporalText(...), $sent))->toBe(array_map(temporalText(...), $value));
    });

    it('should be able to bind back objects and collections unchanged', function (ValueMapping $values): void {
        $session = session();
        $options = $this->options(values: $values);
        /** @var list<array{CENTER: array<string, mixed>, TAGS: list<mixed>, OUTLINE: list<mixed>}> $rows */
        $rows = inTimeZone('Asia/Kathmandu', fn (): array => $this->rows($session, 'select center, tags, outline from obj_shapes where id = 1', options: $options));
        [['CENTER' => $center, 'TAGS' => $tags, 'OUTLINE' => $outline]] = $rows;

        $back = inTimeZone('Asia/Kathmandu', fn (): array => $session->execute(
            'begin :center_o := :center; :tags_o := :tags; :outline_o := :outline; end;',
            [
                'center' => new In\Struct('obj_point', $center), 'center_o' => new Out\Struct('obj_point'),
                'tags' => new In\Collection('obj_string_varray', $tags), 'tags_o' => new Out\Collection('obj_string_varray'),
                'outline' => new In\Collection('obj_point_list', $outline), 'outline_o' => new Out\Collection('obj_point_list'),
            ],
            $options,
        )->outValues());

        expect($back['center_o'])->toBe([$center])
            ->and($back['tags_o'])->toBe([$tags])
            ->and($back['outline_o'])->toBe([$outline]);
    });
})->with([
    'the default mapping' => [new ValueMapping()],
    'string temporals and float numbers' => [new ValueMapping(numbers: NumberMode::Float, temporals: TemporalMode::String)],
]);

describe('bind mistakes', function (): void {
    it('should not be able to bind a mistake', function (Bindable $bind, string $message): void {
        $session = session();
        $schema = $this->value($session, "select sys_context('userenv', 'current_schema') from dual");
        assert(\is_string($schema));
        $expected = str_replace('{schema}', $schema, $message);
        assert($expected !== '');

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => $bind, 'o' => new Out\Number()], $this->options()))
            ->toThrow(function (UsageException $usageException) use ($expected): void {
                expect($usageException->getMessage())->toStartWith($expected);
            });
    })->with([
        // @phpstan-ignore argument.type (deliberately the wrong shape)
        'a collection that is not a list' => [new In\Collection('obj_number_list', [1 => 1, 0 => 2]), "Bind 'i': a Collection is a list (keys 0, 1, 2… in order), but key 1 is not; pass array_values() of it, or bind an Associative array with In\\Indexed."],
        // @phpstan-ignore argument.type (deliberately the wrong shape)
        'a collection with string keys' => [new In\Collection('obj_number_list', ['a' => 1]), "Bind 'i': a Collection is a list (keys 0, 1, 2… in order), but key 'a' is not;"],
        'a nested collection that is not a list' => [new In\Struct('obj_polygon', ['name' => 'p', 'vertices' => [2 => ['x' => 1, 'y' => 2, 'label' => null]]]), "Bind 'i', attribute VERTICES: a Collection is a list"],
        // @phpstan-ignore argument.type (deliberately the wrong shape)
        'an indexed string key' => [new In\Indexed('obj_pkg.t_number_map', ['a' => 1]), "Bind 'i': an Associative array has int keys, but key 'a' is a string; INDEX BY VARCHAR2 is not supported yet."],
        'an indexed key beyond 32 bits' => [new In\Indexed('obj_pkg.t_number_map', [2147483648 => 1]), "Bind 'i': key 2147483648 is outside the 32-bit range of an Associative array's keys (INDEX BY PLS_INTEGER)."],
        'an unknown struct key' => [new In\Struct('obj_point', ['x' => 1, 'y' => 2, 'label' => null, 'z' => 1]), "Bind 'i': {schema}.OBJ_POINT has no attribute 'z'; its attributes are X, Y, LABEL."],
        'a missing struct key' => [new In\Struct('obj_point', ['x' => 1]), "Bind 'i': the value has no key for attributes Y, LABEL of {schema}.OBJ_POINT; give every attribute, null for a NULL one."],
        'struct keys differing only in case' => [new In\Struct('obj_point', ['x' => 1, 'y' => 2, 'label' => null, 'X' => 1]), "Bind 'i': keys 'x' and 'X' differ only in case and name the same attribute; keep one of them."],
        // @phpstan-ignore argument.type (deliberately the wrong shape)
        'a list as a struct' => [new In\Struct('obj_point', [1, 2, null]), "Bind 'i': an Object is keyed by attribute name, but key 0 is an int (is the array a list?)."],
        'a struct of a collection type' => [new In\Struct('obj_number_list', ['x' => 1]), "Bind 'i': {schema}.OBJ_NUMBER_LIST is a Collection type (nested table or VARRAY), not an Object type; use Collection, not Struct."],
        'a collection of an object type' => [new In\Collection('obj_point', []), "Bind 'i': {schema}.OBJ_POINT is an Object type, not a Collection type (nested table or VARRAY); use Struct, not Collection."],
        'a collection of an associative array type' => [new In\Collection('obj_pkg.t_number_map', []), "Bind 'i': {schema}.OBJ_PKG.T_NUMBER_MAP is an Associative array type (INDEX BY PLS_INTEGER), not a Collection type (nested table or VARRAY); use Indexed, not Collection."],
        'an indexed of a nested table type' => [new In\Indexed('obj_number_list', []), "Bind 'i': {schema}.OBJ_NUMBER_LIST is a Collection type (nested table or VARRAY), not an Associative array type (INDEX BY PLS_INTEGER); use Collection, not Indexed."],
        'an invalid type name' => [new In\Struct('fx point', ['x' => 1, 'y' => 2, 'label' => null]), "Bind 'i': the type name 'fx point' is not valid: each dot-separated part must be an identifier (a letter, then letters, digits, _, $ or #) or a double-quoted name, of at most 128 bytes."],
        'a type name with four parts' => [new In\Struct('a.b.c.d', ['x' => 1, 'y' => 2, 'label' => null]), "Bind 'i': the type name 'a.b.c.d' has 4 parts; a type name has at most 3: schema.package.type."],
        'text for a number' => [new In\Struct('obj_point', ['x' => 'one', 'y' => 2, 'label' => null]), "Bind 'i', attribute X: a NUMBER takes a decimal literal with '.', such as '12.30', as text."],
        'an array for a number' => [new In\Struct('obj_point', ['x' => [], 'y' => 2, 'label' => null]), "Bind 'i', attribute X: a NUMBER holds an int, a float or a decimal string or null, not array."],
        'nan for a number' => [new In\Collection('obj_number_list', [\NAN]), "Bind 'i', element 0: this float is outside NUMBER's range (NaN, INF, or beyond 1e-130..1e126)."],
        'a string too long' => [new In\Struct('obj_point', ['x' => 1, 'y' => 2, 'label' => str_repeat('x', 31)]), "Bind 'i': cannot store a value of 31 bytes (the maximum is 30) in attribute LABEL of type VARCHAR2(30)"],
        'an int for a varchar2 element' => [new In\Collection('obj_string_varray', [1]), "Bind 'i', element 0: a VARCHAR2(100) holds a string or null, not int."],
        'a string for a date' => [
            new In\Struct('obj_all_scalars', ['C_CHAR' => null, 'C_NCHAR' => null, 'C_VARCHAR' => null, 'C_NVARCHAR' => null, 'C_RAW' => null, 'C_NUMBER' => null, 'C_FLOAT' => null, 'C_DOUBLE' => null, 'C_BOOLEAN' => null, 'C_DATE' => 'today', 'C_TS' => null, 'C_TSTZ' => null, 'C_TSLTZ' => null, 'C_IDS' => null, 'C_IYM' => null]),
            "Bind 'i', attribute C_DATE: the text is not a DATE as TemporalMode::String writes it, such as '2026-03-01 10:00:00'.",
        ],
        'a nested object of the wrong shape' => [new In\Struct('obj_polygon', ['name' => 'p', 'vertices' => [1]]), "Bind 'i', attribute VERTICES, element 0: the value must be an array keyed by attribute name or null."],
    ]);

    it('should not be able to bind a float attribute beyond binary_float', function (): void {
        $session = session();

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_all_scalars', ['C_CHAR' => null, 'C_NCHAR' => null, 'C_VARCHAR' => null, 'C_NVARCHAR' => null, 'C_RAW' => null, 'C_NUMBER' => null, 'C_FLOAT' => 1e300, 'C_DOUBLE' => null, 'C_BOOLEAN' => null, 'C_DATE' => null, 'C_TS' => null, 'C_TSTZ' => null, 'C_TSLTZ' => null, 'C_IDS' => null, 'C_IYM' => null]), 'o' => new Out\Number()], $this->options()))
            ->toThrow(UsageException::class, "Bind 'i', attribute C_FLOAT: this float is outside BINARY_FLOAT's range (beyond ±3.4e38).")
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    });

    it('should not be able to bind an interval day to second attribute with too many hours', function (): void {
        $session = session();
        $interval = new DateInterval('PT0S');
        $interval->h = intdiv(\PHP_INT_MAX, 1000);

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_all_scalars', ['C_CHAR' => null, 'C_NCHAR' => null, 'C_VARCHAR' => null, 'C_NVARCHAR' => null, 'C_RAW' => null, 'C_NUMBER' => null, 'C_FLOAT' => null, 'C_DOUBLE' => null, 'C_BOOLEAN' => null, 'C_DATE' => null, 'C_TS' => null, 'C_TSTZ' => null, 'C_TSLTZ' => null, 'C_IDS' => $interval, 'C_IYM' => null]), 'o' => new Out\Number()], $this->options()))
            ->toThrow(UsageException::class, "Bind 'i', attribute C_IDS: the interval has too many days for an INTERVAL DAY TO SECOND.")
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    });

    it('should not be able to bind an interval day to second attribute of a billion days', function (): void {
        $session = session();
        $interval = new DateInterval('PT0S');
        $interval->d = 1_000_000_000;

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_all_scalars', ['C_CHAR' => null, 'C_NCHAR' => null, 'C_VARCHAR' => null, 'C_NVARCHAR' => null, 'C_RAW' => null, 'C_NUMBER' => null, 'C_FLOAT' => null, 'C_DOUBLE' => null, 'C_BOOLEAN' => null, 'C_DATE' => null, 'C_TS' => null, 'C_TSTZ' => null, 'C_TSLTZ' => null, 'C_IDS' => $interval, 'C_IYM' => null]), 'o' => new Out\Number()], $this->options()))
            ->toThrow(UsageException::class, "Bind 'i', attribute C_IDS: the interval has too many days for an INTERVAL DAY TO SECOND.")
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    });

    it('should not be able to bind an interval year to month attribute with too many years', function (): void {
        $session = session();
        $interval = new DateInterval('PT0S');
        $interval->y = intdiv(\PHP_INT_MAX, 6);

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_all_scalars', ['C_CHAR' => null, 'C_NCHAR' => null, 'C_VARCHAR' => null, 'C_NVARCHAR' => null, 'C_RAW' => null, 'C_NUMBER' => null, 'C_FLOAT' => null, 'C_DOUBLE' => null, 'C_BOOLEAN' => null, 'C_DATE' => null, 'C_TS' => null, 'C_TSTZ' => null, 'C_TSLTZ' => null, 'C_IDS' => null, 'C_IYM' => $interval]), 'o' => new Out\Number()], $this->options()))
            ->toThrow(UsageException::class, "Bind 'i', attribute C_IYM: the interval has too many years for an INTERVAL YEAR TO MONTH.")
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    });
});

describe('type names', function (): void {
    it('should be able to resolve a type name under oracle identifier rules', function (string $name): void {
        $session = session();
        $schema = $this->value($session, "select sys_context('userenv', 'current_schema') from dual");
        assert(\is_string($schema));
        $resolved = str_replace('{schema}', strtolower($schema), $name);

        $values = $session->execute('begin :o := :i; end;', ['i' => new In\Struct($resolved, ['X' => 1, 'Y' => 2, 'LABEL' => 'a']), 'o' => new Out\Struct($resolved)], $this->options())->outValues();

        expect($values['o'])->toBe([['X' => 1, 'Y' => 2, 'LABEL' => 'a']]);
    })->with([
        'a lowercase name' => ['obj_point'],
        'an uppercase name' => ['OBJ_POINT'],
        'a quoted name' => ['"OBJ_POINT"'],
        'a mixed case name' => ['Obj_Point'],
        'a schema-qualified name' => ['{schema}.obj_point'],
        'a synonym' => ['obj_point_alias'],
    ]);

    it('should be able to resolve a quoted mixed case type name', function (): void {
        $values = session()->execute('begin :o := :i; end;', ['i' => new In\Struct('"OBJ_Mixed_Point"', ['x' => 1, 'y' => 2]), 'o' => new Out\Struct('"OBJ_Mixed_Point"')], $this->options())->outValues();

        expect($values['o'])->toBe([['x' => 1, 'Y' => 2]]);
    });

    it('should be able to resolve a package record type', function (): void {
        $values = session()->execute('begin :r := :r; end;', ['r' => new InOut\Struct('obj_kinds.t_record', ['id' => -7, 'name' => 'r', 'flag' => true])], $this->options())->outValues();

        expect($values['r'])->toBe([['ID' => -7, 'NAME' => 'r', 'FLAG' => true]]);
    });

    it('should be able to resolve a package nested table type', function (): void {
        $values = session()->execute('begin :n := :n; end;', ['n' => new InOut\Collection('obj_kinds.t_numbers', [1, 2])], $this->options())->outValues();

        expect($values['n'])->toBe([[1, 2]]);
    });

    it('should not be able to resolve an unknown type', function (string $unknown): void {
        $session = session();

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct($unknown, null), 'o' => new Out\Number()], $this->options()))
            ->toThrow(function (QueryException $queryException): void {
                expect($queryException->getMessage())->toStartWith("Bind 'i': the type ")
                    ->toEndWith(' does not exist, or this user cannot see it.');
            });
    })->with([
        'a quoted name written unquoted' => ['obj_mixed_point'],
        'a missing type' => ['obj_no_such_type'],
        'a missing package type' => ['obj_pkg.no_such_type'],
    ]);
});

describe('types altered elsewhere', function (): void {
    beforeEach(function (): void {
        schema()->run('create type obj_evolving as object (a number)');
    });

    it('should not be able to bind a type altered since the session described it', function (): void {
        $session = session();
        $this->value($session, 'select obj_evolving(1) from dual');
        schema()->run('alter type obj_evolving add attribute (b varchar2(10)) cascade');

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_evolving', ['a' => 2]), 'o' => new Out\Struct('obj_evolving')], $this->options()))
            ->toThrow(function (QueryException $queryException): void {
                expect($queryException::class)->toBe(QueryException::class)
                    ->and($queryException->getCode())->toBe(3101);
            });
    });

    it('should not be able to bind an attribute added since the session described the type', function (): void {
        $session = session();
        $this->value($session, 'select obj_evolving(1) from dual');
        schema()->run('alter type obj_evolving add attribute (b varchar2(10)) cascade');

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_evolving', ['a' => 3, 'b' => 'x']), 'o' => new Out\Struct('obj_evolving')], $this->options()))
            ->toThrow(function (UsageException $usageException): void {
                expect($usageException->getCode())->toBe(0);
            });
    });

    it('should not be able to read a type altered since the session described it', function (): void {
        $session = session();
        $this->value($session, 'select obj_evolving(1) from dual');
        schema()->run('alter type obj_evolving add attribute (b varchar2(10)) cascade');

        expect(fn (): mixed => $this->value($session, "select obj_evolving(4, 'y') from dual"))
            ->toThrow(function (QueryException $queryException): void {
                expect($queryException::class)->toBe(QueryException::class)
                    ->and($queryException->getCode())->toBe(0)
                    ->and($queryException->getMessage())->toContain('OBJ_EVOLVING has changed since this connection described it');
            })
            ->and(fn (): mixed => $this->value($session, "select obj_evolving(4, 'y') from dual"))
            ->toThrow(function (QueryException $queryException): void {
                expect($queryException::class)->toBe(QueryException::class)
                    ->and($queryException->getCode())->toBe(0);
            })
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    });

    it('should be able to read a type altered before the session opened', function (): void {
        $this->value(session(), 'select obj_evolving(1) from dual');
        schema()->run('alter type obj_evolving add attribute (b varchar2(10)) cascade');

        $value = $this->value(session(), "select obj_evolving(5, 'z') from dual");

        expect($value)->toBe(['A' => 5, 'B' => 'z']);
    });

    it('should be able to bind a type altered before the session opened', function (): void {
        $this->value(session(), 'select obj_evolving(1) from dual');
        schema()->run('alter type obj_evolving add attribute (b varchar2(10)) cascade');

        $values = session()->execute('declare v obj_evolving := :i; begin :o := v.a || v.b; end;', ['i' => new In\Struct('obj_evolving', ['a' => 6, 'b' => 'w']), 'o' => new Out\Varchar()], $this->options())->outValues();

        expect($values['o'])->toBe(['6w']);
    });

    it('should be able to read back a type altered before the session opened', function (): void {
        $this->value(session(), 'select obj_evolving(1) from dual');
        schema()->run('alter type obj_evolving add attribute (b varchar2(10)) cascade');

        $values = session()->execute("begin :o := obj_evolving(7, 'v'); end;", ['o' => new Out\Struct('obj_evolving')], $this->options())->outValues();

        expect($values['o'])->toBe([['A' => 7, 'B' => 'v']]);
    });
});

describe('unsupported attributes', function (): void {
    it('should not be able to read an attribute of a type v1 does not map', function (string $value, string $named): void {
        $session = session();

        expect(fn (): array => $this->rows($session, "select $value as v from dual"))
            ->toThrow(UnsupportedException::class, $named)
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    })->with([
        'a clob' => ["obj_lob_holder(1, to_clob('x'), null, null)", 'CLOB'],
        'an nclob' => ["obj_lob_holder(1, null, to_nclob('x'), null)", 'NCLOB'],
        'a blob' => ["obj_lob_holder(1, null, null, to_blob(hextoraw('00')))", 'BLOB'],
        'an xmltype' => ["obj_xml_holder(1, sys.xmltype('<a/>'))", 'XMLTYPE'],
        'a ref' => ['obj_ref_holder(1, null)', 'TDS type code 9'],
        'a bfile' => ['obj_bfile_holder(1, null)', 'TDS type code 31'],
        'a region-named timestamp with time zone' => ["obj_tstz_holder(timestamp '2026-03-01 10:00:00 America/Sao_Paulo')", 'time zone region'],
    ]);

    it('should not be able to bind a lob value in an attribute', function (array $holder, string $attribute): void {
        /** @var array<string, mixed> $holder */
        $session = session();

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_lob_holder', $holder), 'o' => new Out\Struct('obj_lob_holder')], $this->options()))
            ->toThrow(function (UnsupportedException $unsupportedException) use ($attribute): void {
                expect($unsupportedException->getMessage())->toStartWith("Bind 'i', attribute $attribute: ")
                    ->toEndWith(' values in an Object or Collection are not supported yet.');
            });
    })->with([
        'a clob' => [['id' => 1, 'doc' => 'x', 'ndoc' => null, 'bin' => null], 'DOC'],
        'an nclob' => [['id' => 1, 'doc' => null, 'ndoc' => 'x', 'bin' => null], 'NDOC'],
        'a blob' => [['id' => 1, 'doc' => null, 'ndoc' => null, 'bin' => "\x00"], 'BIN'],
    ]);

    it('should not be able to bind a type with a ref or bfile attribute', function (string $type): void {
        $session = session();

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct($type, null), 'o' => new Out\Number()], $this->options()))
            ->toThrow(function (UnsupportedException $unsupportedException): void {
                expect($unsupportedException->getMessage())->toStartWith("Bind 'i': TDS type code");
            });
    })->with(['obj_ref_holder', 'obj_bfile_holder']);

    it('should be able to bind and read null lob attributes', function (): void {
        $values = session()->execute(
            'begin :o := :i; end;',
            ['i' => new In\Struct('obj_lob_holder', ['id' => 1, 'doc' => null, 'ndoc' => null, 'bin' => null]), 'o' => new Out\Struct('obj_lob_holder')],
            $this->options(),
        )->outValues();

        expect($values['o'])->toBe([['ID' => 1, 'DOC' => null, 'NDOC' => null, 'BIN' => null]]);
    });
});

describe('inheritance', function (): void {
    it('should be able to read a supertype instance in a supertype column', function (): void {
        $rows = $this->rows(session(), 'select animal from obj_animals where id = 1');

        expect($rows)->toBe([['ANIMAL' => ['NAME' => 'cat']]]);
    });

    it('should not be able to read a subtype instance', function (): void {
        $session = session();

        expect(fn (): array => $this->rows($session, 'select animal from obj_animals where id = 2'))
            ->toThrow(UnsupportedException::class, 'OBJ_ANIMAL holds an instance of an object subtype');
    });

    it('should not be able to bind a subtype instance', function (): void {
        $session = session();

        expect(fn (): Response => $session->execute('begin :o := :i; end;', ['i' => new In\Struct('obj_dog', ['name' => 'rex', 'breed' => 'lab']), 'o' => new Out\Number()], $this->options()))
            ->toThrow(function (UnsupportedException $unsupportedException): void {
                expect($unsupportedException->getMessage())->toStartWith("Bind 'i': ")
                    ->toContain('OBJ_DOG holds an instance of an object subtype');
            });
    });
});

describe('nested collections', function (): void {
    it('should be able to bind a collection of collections in and out', function (): void {
        $values = session()->execute(
            'begin :o := :i; end;',
            ['i' => new In\Collection('obj_number_matrix', [[1, 2], [], null, [null]]), 'o' => new Out\Collection('obj_number_matrix')],
            $this->options(),
        )->outValues();

        expect($values['o'])->toBe([[[1, 2], [], null, [null]]]);
    });

    it('should be able to bind an associative array of objects in and out', function (): void {
        $values = session()->execute(
            'begin :o := :i; end;',
            ['i' => new In\Indexed('obj_kinds.t_point_map', [5 => ['x' => 1, 'y' => 2, 'label' => null], -1 => null]), 'o' => new Out\Indexed('obj_kinds.t_point_map')],
            $this->options(),
        )->outValues();

        expect($values['o'])->toBe([[-1 => null, 5 => ['X' => 1, 'Y' => 2, 'LABEL' => null]]]);
    });

    it('should not be able to bind an index by varchar2', function (Bindable $bind): void {
        $session = session();

        expect(fn (): Response => $session->execute('begin :o := obj_kinds.string_map; end;', ['o' => $bind], $this->options()))
            ->toThrow(function (Exception $exception): void {
                expect($exception)->toBeInstanceOf(OracleException::class)
                    ->and($exception->getMessage())->toContain('INDEX BY VARCHAR2');
            });
    })->with([
        // @phpstan-ignore argument.type (deliberately string keys)
        'an in indexed with string keys' => [new In\Indexed('obj_kinds.t_string_map', ['a' => 'x'])],
        'an in indexed with int keys' => [new In\Indexed('obj_kinds.t_string_map', [1 => 'x'])],
        'an out indexed' => [new Out\Indexed('obj_kinds.t_string_map')],
        'an out collection' => [new Out\Collection('obj_kinds.t_string_map')],
    ]);
});
