<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Values\JsonAndVectorTest;

use ArrayObject;
use DateTimeImmutable;
use DateTimeZone;
use JsonSerializable;
use Override;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\DataType\SparseVector;
use Rajska\Oracle\Database\DataType\VectorFormat;
use Rajska\Oracle\Database\Exceptions\UnsupportedException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\TemporalMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run(<<<'SQL'
        create table jv_vectors (
            id number(10) primary key,
            v32 vector(3, float32),
            v64 vector(3, float64),
            v8 vector(3, int8),
            vbin vector(16, binary),
            s32 vector(10, float32, sparse),
            s64 vector(10, float64, sparse),
            s8 vector(10, int8, sparse),
            flex vector(*, *)
        )
        SQL);
    schema()->run(<<<'SQL'
        insert into jv_vectors values (
            1,
            vector('[1.5, -2.25, 0.1]', 3, float32),
            vector('[1.5, -2.25, 0.1]', 3, float64),
            vector('[1, -2, 127]', 3, int8),
            vector('[1, 255]', 16, binary),
            vector('[10, [1, 5], [1.5, 0.1]]', 10, float32, sparse),
            vector('[10, [1, 5], [1.5, 0.1]]', 10, float64, sparse),
            vector('[10, [0, 9], [-128, 127]]', 10, int8, sparse),
            vector('[1, 2, 3, 4]', 4, float64)
        )
        SQL);
    schema()->run('insert into jv_vectors (id) values (2)');
    schema()->run(<<<'SQL'
        create global temporary table jv_rows (
            id number(10),
            v32 vector(3, float32),
            s32 vector(10, float32, sparse),
            doc json
        ) on commit delete rows
        SQL);
    // Its documents carry an OSON id (_id).
    schema()->run('create json collection table jv_docs');
    schema()->run(<<<'SQL'
        insert into jv_docs values ('{"name": "first"}')
        SQL);
});

describe('json columns', function (): void {
    it('should be able to read json like json_decode with exact numbers', function (): void {
        $row = $this->rows(session(), <<<'SQL'
            select json('{"list": [1, 2.5, {"deep": null}], "yes": true, "no": false,
                          "text": "héllo", "big": 12345678901234567890, "half": 0.5,
                          "empty": [], "nothing": {}, "1": "numeric key"}') doc,
                   json('5') scalar, json('"x"') text, cast(null as json) nothing
              from dual
            SQL)[0];

        expect($this->sortedKeys($row))->toBe([
            'DOC' => [
                1 => 'numeric key',
                'big' => '12345678901234567890',
                'empty' => [],
                'half' => '0.5',
                'list' => [1, '2.5', ['deep' => null]],
                'no' => false,
                'nothing' => [],
                'text' => 'héllo',
                'yes' => true,
            ],
            'NOTHING' => null,
            'SCALAR' => 5,
            'TEXT' => 'x',
        ]);
    });

    it('should be able to read json numbers as floats under the float mapping and keep big integers exact', function (): void {
        $options = $this->options(values: new ValueMapping(numbers: NumberMode::Float));

        $doc = $this->rows(session(), <<<'SQL'
            select json('{"list": [1, 2.5, {"deep": null}], "big": 12345678901234567890, "half": 0.5}') doc from dual
            SQL, options: $options)[0]['DOC'];

        expect($this->sortedKeys($doc))->toBe(['big' => '12345678901234567890', 'half' => 0.5, 'list' => [1, 2.5, ['deep' => null]]]);
    });

    it('should be able to read extended scalars like their column types', function (): void {
        $doc = inTimeZone('America/Sao_Paulo', fn (): mixed => $this->value(session(), <<<'SQL'
            select json_object(
                     'ts' value timestamp '2026-03-01 10:00:00.123456789',
                     'tz' value timestamp '2026-03-01 10:00:00.5 +05:45',
                     'ds' value interval '1 2:3:4.5' day to second,
                     'ym' value interval '1-2' year to month,
                     'bytes' value hextoraw('00FF'),
                     'bd' value to_binary_double(0.1),
                     'bf' value to_binary_float(0.1),
                     'v' value vector('[1.5, -2]', 2, float32)
                     returning json) doc
              from dual
            SQL));

        $sorted = $this->sortedKeys($doc);
        assert(\is_array($sorted));
        expect(array_map(temporalText(...), $sorted))->toBe([
            'bd' => 0.1,
            'bf' => 0.1,
            'bytes' => "\x00\xff",
            'ds' => '+0Y0M1DT2H3M4S.500000',
            'ts' => '+2026-03-01 10:00:00.123456 America/Sao_Paulo',
            'tz' => '+2026-03-01 10:00:00.500000 +05:45',
            'v' => [1.5, -2.0],
            'ym' => '+1Y2M0DT0H0M0S.000000',
        ]);
    });

    it('should be able to read a sparse vector inside json', function (): void {
        $doc = $this->value(session(), <<<'SQL'
            select json_object('sparse' value vector('[10, [1, 5], [1.5, 0.1]]', 10, float32, sparse) returning json) doc from dual
            SQL);

        expect($doc)->toEqual(['sparse' => new SparseVector(10, [1 => 1.5, 5 => 0.1])]);
    });

    it('should be able to read temporals inside json as text under the string mapping', function (): void {
        $options = $this->options(values: new ValueMapping(temporals: TemporalMode::String));

        $doc = $this->rows(session(), <<<'SQL'
            select json_object(
                     'ts' value timestamp '2026-03-01 10:00:00.123456789',
                     'tz' value timestamp '2026-03-01 10:00:00.5 +05:45'
                     returning json) doc
              from dual
            SQL, options: $options)[0]['DOC'];

        expect($this->sortedKeys($doc))->toBe(['ts' => '2026-03-01 10:00:00.123456789', 'tz' => '2026-03-01 10:00:00.500000000 +05:45']);
    });

    it('should not be able to read a document that holds an oson id', function (): void {
        $session = session();

        expect(fn (): array => $this->rows($session, 'select data from jv_docs'))->toThrow(UnsupportedException::class, 'OSON id')
            ->and($this->rows($session, "select json_value(data, '$.name') name from jv_docs"))->toBe([['NAME' => 'first']]);
    });
});

describe('vector columns', function (): void {
    it('should be able to read dense vectors as lists', function (): void {
        $rows = $this->rows(session(), 'select v32, v64, v8, vbin, flex from jv_vectors where id = 1');

        expect($rows)->toBe([[
            'V32' => [1.5, -2.25, 0.1],
            'V64' => [1.5, -2.25, 0.1],
            'V8' => [1, -2, 127],
            'VBIN' => [1, 255],
            'FLEX' => [1.0, 2.0, 3.0, 4.0],
        ]]);
    });

    it('should be able to read sparse vectors', function (): void {
        $row = $this->rows(session(), 'select s32, s64, s8 from jv_vectors where id = 1')[0];

        assert($row['S8'] instanceof SparseVector);
        expect($row)->toEqual([
            'S32' => new SparseVector(10, [1 => 1.5, 5 => 0.1]),
            'S64' => new SparseVector(10, [1 => 1.5, 5 => 0.1]),
            'S8' => new SparseVector(10, [0 => -128, 9 => 127]),
        ])
            ->and($row['S8']->values)->toBe([0 => -128, 9 => 127]);
    });

    it('should be able to read null vectors as null', function (): void {
        $rows = $this->rows(session(), 'select v32, v64, v8, vbin, s32, s64, s8, flex from jv_vectors where id = 2');

        expect($rows)->toBe([['V32' => null, 'V64' => null, 'V8' => null, 'VBIN' => null, 'S32' => null, 'S64' => null, 'S8' => null, 'FLEX' => null]]);
    });

    it('should be able to describe dimensions, format and sparseness', function (): void {
        $cursor = $this->cursor(session(), 'select v32, v64, v8, vbin, s32, s8, flex from jv_vectors');

        $columns = $cursor->columns();

        expect($columns)->toBe([
            ['name' => 'V32', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 3, 'vectorFormat' => 'float32', 'sparse' => false],
            ['name' => 'V64', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 3, 'vectorFormat' => 'float64', 'sparse' => false],
            ['name' => 'V8', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 3, 'vectorFormat' => 'int8', 'sparse' => false],
            ['name' => 'VBIN', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 16, 'vectorFormat' => 'binary', 'sparse' => false],
            ['name' => 'S32', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 10, 'vectorFormat' => 'float32', 'sparse' => true],
            ['name' => 'S8', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 10, 'vectorFormat' => 'int8', 'sparse' => true],
            ['name' => 'FLEX', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ]);
    });
});

describe('json binds', function (): void {
    it('should be able to store each kind of input as json', function (mixed $input, mixed $expected): void {
        $read = inTimeZone('America/Sao_Paulo', function () use ($input): mixed {
            $session = session();
            $session->execute('insert into jv_rows (id, doc) values (1, :doc)', ['doc' => new In\Json($input)], $this->options(autocommit: false));

            return $this->value($session, 'select doc from jv_rows');
        });

        expect(temporalText($this->sortedKeys($read)))->toBe($expected);
    })->with([
        'an associative array' => [['name' => 'Ada', 'tags' => ['x', 'y'], 'deep' => ['k' => null]], ['deep' => ['k' => null], 'name' => 'Ada', 'tags' => ['x', 'y']]],
        'a list' => [[1, 'two', true, null, [3]], [1, 'two', true, null, [3]]],
        'an empty list' => [[], []],
        'a plain object' => [(object) ['a' => 1, 'b' => (object) []], ['a' => 1, 'b' => []]],
        'a json serializable object' => [new class implements JsonSerializable {
            #[Override]
            public function jsonSerialize(): mixed
            {
                return ['kind' => 'serialized', 'nested' => new ArrayObject()];
            }
        }, ['kind' => 'serialized', 'nested' => []]],
        'an object with public properties' => [new class {
            public int $visible = 1;

            protected int $hidden = 2;
        }, ['visible' => 1]],
        'a backed enum' => [[RowShape::Assoc], ['assoc']],
        'a float' => [0.1, '0.1'],
        'floats inside' => [['x' => 0.1, 'y' => -2.5e-7], ['x' => '0.1', 'y' => '-0.00000025']],
        'an int' => [\PHP_INT_MAX, \PHP_INT_MAX],
        'a string' => ['héllo', 'héllo'],
        'a date' => [new DateTimeImmutable('2026-03-01 10:00:00.5', new DateTimeZone('Asia/Tokyo')), '+2026-03-01 10:00:00.500000 America/Sao_Paulo'],
        'null' => [null, null],
    ]);

    it('should not be able to build a json bind from what json cannot hold', function (mixed $value): void {
        expect(fn (): In\Json => new In\Json($value))->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toStartWith('A JSON bind');
        });
    })->with([
        'nan' => [\NAN],
        'an infinity inside' => [[\INF]],
        'a resource' => [fopen('php://memory', 'r')],
        'values nested deeper than 512 levels' => [array_reduce(range(1, 513), static fn (array $nested): array => [$nested], [])],
    ]);

    it('should not be able to bind json whose text is not utf8', function (): void {
        expect(fn (): mixed => session()->execute('select :doc from dual', ['doc' => new In\Json(['bytes' => "\xff"])], $this->options()))
            ->toThrow(UsageException::class, "Bind 'doc': JSON text must be valid UTF-8");
    });
});

describe('vector binds', function (): void {
    it('should be able to fill a float32 column from a float64 bind', function (): void {
        $session = session();

        $session->execute(
            'insert into jv_rows (id, v32, s32) values (1, :dense, :sparse)',
            ['dense' => new In\Vector([1.5, -2, 0.1]), 'sparse' => new In\Vector(new SparseVector(10, [5 => 0.1, 1 => 1.5]))],
            $this->options(autocommit: false),
        );

        $row = $this->rows($session, 'select v32, s32 from jv_rows', options: $this->options(autocommit: false))[0];
        expect($row['V32'])->toBe([1.5, -2.0, 0.1])
            ->and($row['S32'])->toEqual(new SparseVector(10, [1 => 1.5, 5 => 0.1]));
    });

    it('should be able to read a dense vector back as bound in each format', function (In\Vector $bind, mixed $expected): void {
        $read = $this->value(session(), 'select :v v from dual', ['v' => $bind]);

        expect($read)->toBe($expected);
    })->with([
        'a float64 vector' => [new In\Vector([1.5, -2, 0.1]), [1.5, -2.0, 0.1]],
        'a float32 vector' => [new In\Vector([1.5, -2, 0.1], VectorFormat::Float32), [1.5, -2.0, 0.1]],
        'an int8 vector' => [new In\Vector([1, -128, 127], VectorFormat::Int8), [1, -128, 127]],
        'a binary vector' => [new In\Vector([0b10110100, 0, 255], VectorFormat::Binary), [0b10110100, 0, 255]],
        'a null vector' => [new In\Vector(null), null],
    ]);

    it('should be able to read a sparse vector back as bound in each format', function (In\Vector $bind, SparseVector $expected): void {
        $read = $this->value(session(), 'select :v v from dual', ['v' => $bind]);

        assert($read instanceof SparseVector);
        expect($read)->toEqual($expected)
            ->and($read->values)->toBe($expected->values);
    })->with([
        'a float64 vector' => [new In\Vector(new SparseVector(10, [9 => -0.5, 0 => 2])), new SparseVector(10, [0 => 2.0, 9 => -0.5])],
        'a float32 vector' => [new In\Vector(new SparseVector(3, [1 => 0.1]), VectorFormat::Float32), new SparseVector(3, [1 => 0.1])],
        'an int8 vector' => [new In\Vector(new SparseVector(4, [3 => -7]), VectorFormat::Int8), new SparseVector(4, [3 => -7])],
    ]);

    it('should not be able to bind a vector its format cannot hold', function (In\Vector $bind, string $message): void {
        expect(fn (): mixed => session()->execute('select :v from dual', ['v' => $bind], $this->options()))
            ->toThrow(UsageException::class, "Bind 'v': $message");
    })->with([
        'an empty list' => [new In\Vector([]), 'a dense VECTOR is a non-empty list of numbers'],
        // @phpstan-ignore argument.type (the mistake is the point)
        'an array that is not a list' => [new In\Vector([1 => 1.0]), 'a dense VECTOR is a non-empty list of numbers'],
        // @phpstan-ignore argument.type (the mistake is the point)
        'a value that is not a number' => [new In\Vector(['1']), 'a FLOAT64 VECTOR holds finite ints and floats'],
        'nan' => [new In\Vector([\NAN]), 'a FLOAT64 VECTOR holds finite ints and floats'],
        'a value beyond float32' => [new In\Vector([1e39], VectorFormat::Float32), 'a FLOAT32 VECTOR holds ints and floats within FLOAT32'],
        'a value beyond int8' => [new In\Vector([128], VectorFormat::Int8), 'an INT8 VECTOR holds ints from -128 to 127'],
        'a float in int8' => [new In\Vector([1.5], VectorFormat::Int8), 'an INT8 VECTOR holds ints from -128 to 127'],
        'a value beyond a byte' => [new In\Vector([256], VectorFormat::Binary), 'a BINARY VECTOR holds bytes'],
        'a sparse binary vector' => [new In\Vector(new SparseVector(8, [0 => 1]), VectorFormat::Binary), 'a sparse VECTOR cannot be BINARY'],
    ]);

    it('should not be able to build a sparse vector with wrong dimensions or positions', function (int $dimensions, array $values): void {
        expect(fn (): SparseVector => new SparseVector($dimensions, $values))->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toStartWith('A SparseVector');
        });
    })->with([
        'no dimensions' => [0, []],
        'a position past the dimensions' => [3, [3 => 1.0]],
        'a negative position' => [3, [-1 => 1.0]],
        'a string position' => [3, ['a' => 1.0]],
        'a value that is not a number' => [3, [0 => '1']],
    ]);
});

describe('json and vectors in plsql', function (): void {
    it('should be able to bind json in, out and in out', function (): void {
        $execution = session()->execute(
            "declare
                   procedure j(i in json, o out json, io in out json) is
                   begin
                     o := i;
                     -- Dynamic: PL/SQL's own SQL parser lacks json_transform.
                     execute immediate q'~select json_transform(:io, set '$.added' = 1) from dual~' into io using io;
                   end;
                 begin
                   j(:ji, :jo, :jio);
                   j(null, :jnull, :jionull);
                 end;",
            ['ji' => new In\Json(['a' => [1, 2]]), 'jo' => new Out\Json(), 'jio' => new InOut\Json(['b' => true]), 'jnull' => new Out\Json(), 'jionull' => new InOut\Json(null)],
            $this->options(),
        );

        expect($this->sortedKeys($execution->outValues()))->toBe([
            'jio' => [['added' => 1, 'b' => true]],
            'jionull' => [null],
            'jnull' => [null],
            'jo' => [['a' => [1, 2]]],
        ]);
    });

    it('should be able to bind vectors in, out and in out', function (): void {
        $execution = session()->execute(
            "declare
                   procedure v(i in vector, o out vector, io in out vector) is
                   begin
                     o := i;
                     if io is not null then
                       io := to_vector('[10, [2], [4.5]]', 10, float64, sparse);
                     end if;
                   end;
                 begin
                   v(:vi, :vo, :vio);
                   v(null, :vnull, :vionull);
                 end;",
            ['vi' => new In\Vector([1, 2], VectorFormat::Int8), 'vo' => new Out\Vector(), 'vio' => new InOut\Vector([0.5]), 'vnull' => new Out\Vector(), 'vionull' => new InOut\Vector(null)],
            $this->options(),
        );

        $values = $execution->outValues();
        expect($values['vo'])->toBe([[1, 2]])
            ->and($values['vnull'])->toBe([null])
            ->and($values['vionull'])->toBe([null])
            ->and($values['vio'])->toEqual([new SparseVector(10, [2 => 4.5])]);
    });

    it('should be able to read json and vectors back from returning into', function (): void {
        $execution = session()->execute(
            'insert into jv_rows (id, v32, s32, doc) values (1, :v, :s, :d) returning v32, s32, doc into :rv, :rs, :rd',
            [
                'v' => new In\Vector([1, 2, 3]), 's' => new In\Vector(new SparseVector(10, [4 => 0.5])), 'd' => new In\Json(['a' => 1]),
                'rv' => new Out\Vector(), 'rs' => new Out\Vector(), 'rd' => new Out\Json(),
            ],
            $this->options(autocommit: false),
        );

        $values = $execution->outValues();
        expect($values['rv'])->toBe([[1.0, 2.0, 3.0]])
            ->and($values['rd'])->toBe([['a' => 1]])
            ->and($values['rs'])->toEqual([new SparseVector(10, [4 => 0.5])]);
    });

    it('should be able to follow the value mapping for json out values', function (ValueMapping $mapping, array $expected): void {
        $doc = inTimeZone('UTC', fn (): mixed => session()->execute(
            // Dynamic: PL/SQL's own SQL turns the TIMESTAMP into text.
            <<<'SQL'
                declare
                  j json;
                begin
                  execute immediate q'~select json_object('half' value 0.5, 'ts' value timestamp '2026-03-01 10:00:00.123456789' returning json) from dual~' into j;
                  :doc := j;
                end;
                SQL,
            ['doc' => new Out\Json()],
            $this->options(values: $mapping),
        )->outValues()['doc'][0]);

        $sorted = $this->sortedKeys($doc);
        assert(\is_array($sorted));
        expect(array_map(temporalText(...), $sorted))->toBe($expected);
    })->with([
        'the default mapping' => [new ValueMapping(), ['half' => '0.5', 'ts' => '+2026-03-01 10:00:00.123456 UTC']],
        'float numbers and string temporals' => [new ValueMapping(numbers: NumberMode::Float, temporals: TemporalMode::String), ['half' => 0.5, 'ts' => '2026-03-01 10:00:00.123456789']],
    ]);
});
