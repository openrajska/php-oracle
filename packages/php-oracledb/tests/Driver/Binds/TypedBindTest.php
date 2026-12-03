<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Binds\TypedBindTest;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Locator;
use Rajska\Oracle\Database\Contracts\Driver\Response;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\LobMode;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\TemporalMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table typed_items (id number(10) primary key, name varchar2(100) not null, price number(10, 2) not null)');
    schema()->run("insert into typed_items values (1, 'Item 0001', 1.25)");
    schema()->run("insert into typed_items values (2, 'Item 0002', 2.5)");
    schema()->run('create global temporary table typed_rows (id number(10), name varchar2(4000)) on commit delete rows');
});

describe('scalar binds', function (): void {
    it('should be able to bind each class in, out and in out through its plsql type', function (string $plsql, array $binds, array $values): void {
        /** @var array<string, mixed> $binds */
        $execution = session()->execute(
            "declare
                   procedure p(i in $plsql, o out $plsql, io in out $plsql) is
                   begin
                     o := i;
                     io := io;
                   end;
                 begin
                   p(:i, :o, :io);
                 end;",
            $binds,
            $this->options(),
        );

        expect($execution->outValues())->toBe($values);
    })->with([
        ['varchar2', fn (): array => ['i' => new In\Varchar('héllo'), 'o' => new Out\Varchar(), 'io' => new InOut\Varchar('a')], ['o' => ['héllo'], 'io' => ['a']]],
        // An unconstrained CHAR parameter takes its length from the bind: the
        // largest buffer, 32767 bytes (16383 UTF-16 code units for NCHAR).
        ['char', fn (): array => ['i' => new In\Char('AB'), 'o' => new Out\Char(), 'io' => new InOut\Char('x')], ['o' => [str_pad('AB', 32767)], 'io' => [str_pad('x', 32767)]]],
        ['nvarchar2', fn (): array => ['i' => new In\NVarchar('çã日😀'), 'o' => new Out\NVarchar(), 'io' => new InOut\NVarchar('é')], ['o' => ['çã日😀'], 'io' => ['é']]],
        ['nchar', fn (): array => ['i' => new In\NChar('ç日😀'), 'o' => new Out\NChar(), 'io' => new InOut\NChar('é')], ['o' => ['ç日😀' . str_repeat(' ', 16383 - 4)], 'io' => ['é' . str_repeat(' ', 16383 - 1)]]],
        ['number', fn (): array => ['i' => new In\Number('12.30'), 'o' => new Out\Number(), 'io' => new InOut\Number(41)], ['o' => ['12.3'], 'io' => [41]]],
        ['number', fn (): array => ['i' => new In\Number(0.1), 'o' => new Out\Number(), 'io' => new InOut\Number(0.5)], ['o' => ['0.1'], 'io' => ['0.5']]],
        ['binary_float', fn (): array => ['i' => new In\BinaryFloat(0.1), 'o' => new Out\BinaryFloat(), 'io' => new InOut\BinaryFloat(1.5)], ['o' => [0.1], 'io' => [1.5]]],
        ['binary_float', fn (): array => ['i' => new In\BinaryFloat(\INF), 'o' => new Out\BinaryFloat(), 'io' => new InOut\BinaryFloat(-\INF)], ['o' => [\INF], 'io' => [-\INF]]],
        ['binary_double', fn (): array => ['i' => new In\BinaryDouble(0.1), 'o' => new Out\BinaryDouble(), 'io' => new InOut\BinaryDouble(2)], ['o' => [0.1], 'io' => [2.0]]],
        ['binary_double', fn (): array => ['i' => new In\BinaryDouble(\INF), 'o' => new Out\BinaryDouble(), 'io' => new InOut\BinaryDouble(-\INF)], ['o' => [\INF], 'io' => [-\INF]]],
        ['pls_integer', fn (): array => ['i' => new In\PlsInteger(-2147483648), 'o' => new Out\PlsInteger(), 'io' => new InOut\PlsInteger(41)], ['o' => [-2147483648], 'io' => [41]]],
        ['boolean', fn (): array => ['i' => new In\Boolean(true), 'o' => new Out\Boolean(), 'io' => new InOut\Boolean(false)], ['o' => [true], 'io' => [false]]],
        ['raw', fn (): array => ['i' => new In\Raw("\x00\xff\x80"), 'o' => new Out\Raw(), 'io' => new InOut\Raw("\x01")], ['o' => ["\x00\xff\x80"], 'io' => ["\x01"]]],
    ]);

    it('should be able to bind nan in, out and in out through its plsql type', function (string $plsql, array $binds): void {
        /** @var array<string, mixed> $binds */
        $values = session()->execute(
            "declare
                   procedure p(i in $plsql, o out $plsql, io in out $plsql) is
                   begin
                     o := i;
                     io := io;
                   end;
                 begin
                   p(:i, :o, :io);
                 end;",
            $binds,
            $this->options(),
        )->outValues();

        expect($values['o'][0])->toBeNan()
            ->and($values['io'][0])->toBeNan();
    })->with([
        ['binary_float', fn (): array => ['i' => new In\BinaryFloat(\NAN), 'o' => new Out\BinaryFloat(), 'io' => new InOut\BinaryFloat(\NAN)]],
        ['binary_double', fn (): array => ['i' => new In\BinaryDouble(\NAN), 'o' => new Out\BinaryDouble(), 'io' => new InOut\BinaryDouble(\NAN)]],
    ]);

    it('should be able to bind null for each class', function (string $plsql, array $binds): void {
        /** @var array<string, mixed> $binds */
        $execution = session()->execute(
            "declare
                   procedure p(i in $plsql, o out $plsql, io in out $plsql) is
                   begin
                     o := i;
                   end;
                 begin
                   p(:i, :o, :io);
                 end;",
            $binds,
            $this->options(),
        );

        expect($execution->outValues())->toBe(['o' => [null], 'io' => [null]]);
    })->with([
        ['varchar2', fn (): array => ['i' => new In\Varchar(null), 'o' => new Out\Varchar(), 'io' => new InOut\Varchar(null)]],
        ['char', fn (): array => ['i' => new In\Char(null), 'o' => new Out\Char(), 'io' => new InOut\Char(null)]],
        ['nvarchar2', fn (): array => ['i' => new In\NVarchar(null), 'o' => new Out\NVarchar(), 'io' => new InOut\NVarchar(null)]],
        ['nchar', fn (): array => ['i' => new In\NChar(null), 'o' => new Out\NChar(), 'io' => new InOut\NChar(null)]],
        ['number', fn (): array => ['i' => new In\Number(null), 'o' => new Out\Number(), 'io' => new InOut\Number(null)]],
        ['binary_float', fn (): array => ['i' => new In\BinaryFloat(null), 'o' => new Out\BinaryFloat(), 'io' => new InOut\BinaryFloat(null)]],
        ['binary_double', fn (): array => ['i' => new In\BinaryDouble(null), 'o' => new Out\BinaryDouble(), 'io' => new InOut\BinaryDouble(null)]],
        ['pls_integer', fn (): array => ['i' => new In\PlsInteger(null), 'o' => new Out\PlsInteger(), 'io' => new InOut\PlsInteger(null)]],
        ['boolean', fn (): array => ['i' => new In\Boolean(null), 'o' => new Out\Boolean(), 'io' => new InOut\Boolean(null)]],
        ['raw', fn (): array => ['i' => new In\Raw(null), 'o' => new Out\Raw(), 'io' => new InOut\Raw(null)]],
        ['rowid', fn (): array => ['i' => new In\Rowid(null), 'o' => new Out\Rowid(), 'io' => new InOut\Rowid(null)]],
        ['date', fn (): array => ['i' => new In\Date(null), 'o' => new Out\Date(), 'io' => new InOut\Date(null)]],
        ['timestamp', fn (): array => ['i' => new In\Timestamp(null), 'o' => new Out\Timestamp(), 'io' => new InOut\Timestamp(null)]],
        ['timestamp with time zone', fn (): array => ['i' => new In\TimestampTz(null), 'o' => new Out\TimestampTz(), 'io' => new InOut\TimestampTz(null)]],
        ['timestamp with local time zone', fn (): array => ['i' => new In\TimestampLtz(null), 'o' => new Out\TimestampLtz(), 'io' => new InOut\TimestampLtz(null)]],
        ['interval day to second', fn (): array => ['i' => new In\IntervalDs(null), 'o' => new Out\IntervalDs(), 'io' => new InOut\IntervalDs(null)]],
        ['interval year to month', fn (): array => ['i' => new In\IntervalYm(null), 'o' => new Out\IntervalYm(), 'io' => new InOut\IntervalYm(null)]],
    ]);

    it('should be able to bind a rowid in, out and in out', function (): void {
        $connection = session();
        $rowid = $this->value($connection, 'select rowidtochar(rowid) from typed_items where id = 1');
        assert(\is_string($rowid));

        $execution = $connection->execute(
            'declare
                   procedure p(i in rowid, o out rowid, io in out rowid) is
                   begin
                     select name into :name from typed_items where rowid = i;
                     o := i;
                     io := io;
                   end;
                 begin
                   p(:i, :o, :io);
                 end;',
            ['i' => new In\Rowid($rowid), 'o' => new Out\Rowid(), 'io' => new InOut\Rowid($rowid), 'name' => new Out\Varchar()],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['o' => [$rowid], 'io' => [$rowid], 'name' => ['Item 0001']]);
    });

    it('should be able to bind a number string as a number under any nls', function (): void {
        $connection = session();
        $connection->execute("alter session set nls_numeric_characters = ',.'", [], $this->options());

        $dump = $this->value($connection, 'select dump(:v) from dual', ['v' => new In\Number('12.30')]);

        expect($dump)->toBe('Typ=2 Len=3: 193,13,31');
    });

    it('should be able to keep a number string exact under any nls', function (string $number, string $read): void {
        $connection = session();
        $connection->execute("alter session set nls_numeric_characters = ',.'", [], $this->options());

        $readBack = $this->value($connection, 'select :v from dual', ['v' => new In\Number($number)]);

        expect($readBack)->toBe($read);
    })->with([
        ['-.50', '-0.5'],
        ['12345678901234567890.123456789', '12345678901234567890.123456789'],
    ]);

    it('should not be able to build a binary float bind beyond the binary float range', function (string $class, float $float): void {
        expect(fn (): object => new $class($float))
            ->toThrow(UsageException::class, 'A BINARY_FLOAT bind takes floats up to ±3.4e38, NaN and ±INF; bind a larger one with In\BinaryDouble.');
    })->with([
        [In\BinaryFloat::class, 1e300],
        [InOut\BinaryFloat::class, -1e300],
    ]);

    it('should not be able to bind a varchar of bytes that are not utf8', function (): void {
        expect(fn (): Response => session()->execute('begin :v := :v; end;', ['v' => new In\Varchar("\xff")], $this->options()))
            ->toThrow(function (UsageException $thrown): void {
                expect($thrown->getMessage())->toContain("Bind 'v'")
                    ->toContain('bind binary data with In\Raw or In\Blob');
            });
    });
});

describe('temporal binds', function (): void {
    it('should be able to bind each temporal class in, out and in out through its plsql type', function (string $plsql, array $binds, array $values): void {
        $connection = session();

        /** @var array<string, mixed> $binds */
        $execution = inTimeZone('America/Sao_Paulo', fn (): Response => $connection->execute(
            "declare
                   procedure p(i in $plsql, o out $plsql, io in out $plsql) is
                   begin
                     o := i;
                     io := io;
                   end;
                 begin
                   p(:i, :o, :io);
                 end;",
            $binds,
            $this->options(),
        ));

        [$out] = $execution->outValues()['o'];
        [$inOut] = $execution->outValues()['io'];
        expect([temporalText($out), temporalText($inOut)])->toBe($values);
    })->with([
        [
            'date',
            fn (): array => ['i' => new In\Date(new DateTimeImmutable('2026-03-01 10:00:00.123456', new DateTimeZone('Asia/Kathmandu'))), 'o' => new Out\Date(), 'io' => new InOut\Date(new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('Asia/Kathmandu')))],
            ['+2026-03-01 10:00:00.000000 America/Sao_Paulo', '+2026-03-02 10:00:00.000000 America/Sao_Paulo'],
        ],
        [
            'timestamp',
            fn (): array => ['i' => new In\Timestamp(new DateTimeImmutable('2026-03-01 10:00:00.123456', new DateTimeZone('Asia/Kathmandu'))), 'o' => new Out\Timestamp(), 'io' => new InOut\Timestamp(new DateTimeImmutable('2026-03-01 10:00:00.623456', new DateTimeZone('Asia/Kathmandu')))],
            ['+2026-03-01 10:00:00.123456 America/Sao_Paulo', '+2026-03-01 10:00:00.623456 America/Sao_Paulo'],
        ],
        [
            'timestamp with time zone',
            fn (): array => ['i' => new In\TimestampTz(new DateTimeImmutable('2026-03-01 10:00:00.123456', new DateTimeZone('Asia/Kathmandu'))), 'o' => new Out\TimestampTz(), 'io' => new InOut\TimestampTz(new DateTimeImmutable('2026-03-01 11:00:00.123456', new DateTimeZone('Asia/Kathmandu')))],
            ['+2026-03-01 10:00:00.123456 +05:45', '+2026-03-01 11:00:00.123456 +05:45'],
        ],
        // 10:00 at +05:45 is 04:15 UTC, 01:15 in São Paulo.
        [
            'timestamp with local time zone',
            fn (): array => ['i' => new In\TimestampLtz(new DateTimeImmutable('2026-03-01 10:00:00.123456', new DateTimeZone('Asia/Kathmandu'))), 'o' => new Out\TimestampLtz(), 'io' => new InOut\TimestampLtz(new DateTimeImmutable('2026-03-01 11:00:00.123456', new DateTimeZone('Asia/Kathmandu')))],
            ['+2026-03-01 01:15:00.123456 America/Sao_Paulo', '+2026-03-01 02:15:00.123456 America/Sao_Paulo'],
        ],
        [
            'interval day to second',
            fn (): array => ['i' => new In\IntervalDs(interval(d: 3, h: 4, i: 5, s: 6, f: 0.789)), 'o' => new Out\IntervalDs(), 'io' => new InOut\IntervalDs(interval(d: 6, h: 8, i: 10, s: 13, f: 0.578))],
            ['+0Y0M3DT4H5M6S.789000', '+0Y0M6DT8H10M13S.578000'],
        ],
        [
            'interval day to second',
            fn (): array => ['i' => new In\IntervalDs(interval(h: 36, invert: true)), 'o' => new Out\IntervalDs(), 'io' => new InOut\IntervalDs(interval(h: 36))],
            ['-0Y0M1DT12H0M0S.000000', '+0Y0M1DT12H0M0S.000000'],
        ],
        [
            'interval year to month',
            fn (): array => ['i' => new In\IntervalYm(new DateInterval('P2Y5M')), 'o' => new Out\IntervalYm(), 'io' => new InOut\IntervalYm(new DateInterval('P1Y11M'))],
            ['+2Y5M0DT0H0M0S.000000', '+1Y11M0DT0H0M0S.000000'],
        ],
        [
            'interval year to month',
            fn (): array => ['i' => new In\IntervalYm(interval(m: 14, invert: true)), 'o' => new Out\IntervalYm(), 'io' => new InOut\IntervalYm(interval(m: 14, invert: true))],
            ['-1Y2M0DT0H0M0S.000000', '-1Y2M0DT0H0M0S.000000'],
        ],
    ]);

    it('stores the wall clock for wall clock types and the instant for zoned types', function (): void {
        $connection = session();
        $tokyo = new DateTimeImmutable('2026-03-01 10:00:00.123456', new DateTimeZone('Asia/Tokyo'));

        $execution = inTimeZone('America/Sao_Paulo', fn (): Response => $connection->execute(
            "declare
                   d date := :d;
                   t timestamp(9) := :t;
                   tz timestamp(9) with time zone := :tz;
                   ltz timestamp(9) with local time zone := :ltz;
                   f varchar2(40) := 'YYYY-MM-DD HH24:MI:SS.FF6';
                 begin
                   :d_out := to_char(cast(d as timestamp), f);
                   :t_out := to_char(t, f);
                   :tz_out := to_char(sys_extract_utc(tz), f);
                   :ltz_out := to_char(sys_extract_utc(ltz), f);
                 end;",
            [
                'd' => new In\Date($tokyo), 't' => new In\Timestamp($tokyo),
                'tz' => new In\TimestampTz($tokyo), 'ltz' => new In\TimestampLtz($tokyo),
                'd_out' => new Out\Varchar(), 't_out' => new Out\Varchar(),
                'tz_out' => new Out\Varchar(), 'ltz_out' => new Out\Varchar(),
            ],
            $this->options(),
        ));

        expect($execution->outValues())->toBe([
            'd_out' => ['2026-03-01 10:00:00.000000'],
            't_out' => ['2026-03-01 10:00:00.123456'],
            'tz_out' => ['2026-03-01 01:00:00.123456'],
            'ltz_out' => ['2026-03-01 01:00:00.123456'],
        ]);
    });

    it('should not be able to build an interval bind from an incompatible date interval', function (string $class, DateInterval $interval, string $message): void {
        expect(fn (): object => new $class($interval))->toThrow(UsageException::class, $message);
    })->with([
        [In\IntervalDs::class, new DateInterval('P1Y'), 'An INTERVAL DAY TO SECOND bind takes days and smaller units'],
        [InOut\IntervalDs::class, new DateInterval('P1M2D'), 'An INTERVAL DAY TO SECOND bind takes days and smaller units'],
        [In\IntervalYm::class, new DateInterval('P1Y1D'), 'An INTERVAL YEAR TO MONTH bind takes years and months only'],
        [InOut\IntervalYm::class, new DateInterval('PT1S'), 'An INTERVAL YEAR TO MONTH bind takes years and months only'],
        [In\IntervalYm::class, interval(y: 1, f: 0.5), 'An INTERVAL YEAR TO MONTH bind takes years and months only'],
    ]);

    it('should not be able to build an interval bind too large for its type', function (string $class, DateInterval $interval, string $message): void {
        expect(fn (): object => new $class($interval))->toThrow(UsageException::class, $message);
    })->with([
        [In\IntervalDs::class, interval(d: 1_000_000_000), 'An INTERVAL DAY TO SECOND bind takes at most 999999999 days, but the DateInterval adds up to more.'],
        [In\IntervalDs::class, interval(d: \PHP_INT_MAX), 'An INTERVAL DAY TO SECOND bind takes at most 999999999 days, but the DateInterval adds up to more.'],
        [In\IntervalDs::class, interval(h: intdiv(\PHP_INT_MAX, 1000)), 'An INTERVAL DAY TO SECOND bind takes at most 999999999 days, but the DateInterval adds up to more.'],
        [InOut\IntervalDs::class, interval(i: \PHP_INT_MAX), 'An INTERVAL DAY TO SECOND bind takes at most 999999999 days, but the DateInterval adds up to more.'],
        [In\IntervalDs::class, interval(s: \PHP_INT_MAX), 'An INTERVAL DAY TO SECOND bind takes at most 999999999 days, but the DateInterval adds up to more.'],
        [InOut\IntervalYm::class, interval(y: 1_000_000_000), 'An INTERVAL YEAR TO MONTH bind takes at most 999999999 years, but the DateInterval adds up to more.'],
        [In\IntervalYm::class, interval(y: intdiv(\PHP_INT_MAX, 6)), 'An INTERVAL YEAR TO MONTH bind takes at most 999999999 years, but the DateInterval adds up to more.'],
        [InOut\IntervalYm::class, interval(y: \PHP_INT_MAX), 'An INTERVAL YEAR TO MONTH bind takes at most 999999999 years, but the DateInterval adds up to more.'],
    ]);

    it('should be able to bind the largest interval of each type', function (In\IntervalDs | In\IntervalYm $bind, string $text): void {
        $read = $this->value(session(), 'select to_char(:v) from dual', ['v' => $bind]);

        expect($read)->toBe($text);
    })->with([
        [fn (): In\IntervalDs => new In\IntervalDs(interval(d: 999_999_999)), '+999999999 00:00:00.000000000'],
        [fn (): In\IntervalYm => new In\IntervalYm(interval(y: -999_999_999)), '-999999999-00'],
    ]);
});

describe('returning into', function (): void {
    it('should be able to return the one row of an insert', function (): void {
        $execution = session()->execute(
            'insert into typed_rows (id, name) values (:id, :name) returning id, name into :rid, :rname',
            ['id' => 7, 'name' => 'seven', 'rid' => new Out\Number(), 'rname' => new Out\Varchar()],
            $this->options(),
        );

        expect($execution->rowCount())->toBe(1)
            ->and($execution->outValues())->toBe(['rid' => [7], 'rname' => ['seven']]);
    });

    it('should be able to return every row of an update', function (): void {
        $execution = session()->execute(
            'update typed_items set price = price where id in (1, 2) returning id, name into :id, :name',
            ['id' => new Out\Number(), 'name' => new Out\Varchar()],
            $this->options(),
        );

        expect($execution->outValues()['id'])->toEqualCanonicalizing([1, 2])
            ->and($execution->outValues()['name'])->toEqualCanonicalizing(['Item 0001', 'Item 0002']);
    });

    it('should be able to return no row from an update that matches none', function (): void {
        $execution = session()->execute(
            'update typed_items set price = price where id < 0 returning id into :id',
            ['id' => new Out\Number()],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['id' => []]);
    });

    it('should be able to return the longest sql varchar2', function (): void {
        $execution = session()->execute(
            "update typed_items set price = price where id = 1 returning rpad('x', 4000, 'x') into :name",
            ['name' => new Out\Varchar()],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['name' => [str_repeat('x', 4000)]]);
    });
});

describe('varchar sizes', function (): void {
    it('should be able to hold 32767 bytes in a varchar out', function (): void {
        $execution = session()->execute(
            "begin
                   :ascii := rpad('a', 32767, 'a');
                   :multibyte := rpad(unistr('\\00e7'), 16383, unistr('\\00e7'));
                 end;",
            ['ascii' => new Out\Varchar(), 'multibyte' => new Out\Varchar()],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['ascii' => [str_repeat('a', 32767)], 'multibyte' => [str_repeat('ç', 16383)]]);
    });

    it('should be able to grow a varchar in out to 32767 bytes', function (): void {
        $execution = session()->execute(
            "begin
                   :from_null := rpad(nvl(:from_null, 'b'), 32767, 'b');
                   :from_a := rpad(:from_a, 32767, 'b');
                 end;",
            ['from_null' => new InOut\Varchar(null), 'from_a' => new InOut\Varchar('a')],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['from_null' => [str_repeat('b', 32767)], 'from_a' => ['a' . str_repeat('b', 32766)]]);
    });
});

describe('char and national text', function (): void {
    it('should be able to match a blank padded char only with a char bind', function (mixed $bind, int $matches): void {
        $count = $this->value(session(), "select count(*) from (select cast('AB' as char(5)) code from dual) where code = :code", ['code' => $bind]);

        expect($count)->toBe($matches);
    })->with([
        [new In\Char('AB'), 1],
        ['AB', 0],
        [new In\Varchar('AB'), 0],
    ]);

    it('should be able to keep the padding of a char out', function (): void {
        $execution = session()->execute(
            "declare c char(5) := 'AB'; n nchar(4) := n'\u{e7}'; begin :c := c; :n := n; end;",
            ['c' => new Out\Char(), 'n' => new Out\NChar()],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['c' => ['AB   '], 'n' => ['ç   ']]);
    });

    it('should be able to bind multibyte national text', function (string $text, string $class): void {
        $read = $this->value(session(), 'select :v from dual', ['v' => new $class($text)]);

        expect($read)->toBe($text);
    })->with(['ç', '日本', '😀', 'ç日😀'])->with([In\NVarchar::class, In\NChar::class]);

    it('should be able to bind national text in the national character set', function (string $text, string $class): void {
        $dump = $this->value(session(), 'select dump(:v, 1016) from dual', ['v' => new $class($text)]);

        expect($dump)->toBeString()
            ->toContain('CharacterSet=AL16UTF16');
    })->with(['ç', '日本', '😀', 'ç日😀'])->with([In\NVarchar::class, In\NChar::class]);

    it('should be able to carry multibyte text in nvarchar out and in out', function (string $text): void {
        $execution = session()->execute(
            'begin :o := :i; :io := :io || :i; end;',
            ['i' => new In\NVarchar($text), 'o' => new Out\NVarchar(), 'io' => new InOut\NVarchar($text)],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['o' => [$text], 'io' => [$text . $text]]);
    })->with(['ç', '日本', '😀', 'ç日😀']);
});

describe('out values', function (): void {
    it('should be able to keep the case the user wrote in out value keys', function (): void {
        $execution = session()->execute(
            'begin :TOTAL := 1; :name := 2; :Mixed := 3; end;',
            ['total' => new Out\Number(), 'NAME' => new Out\Number(), 'mIxEd' => new InOut\Number(0)],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['total' => [1], 'NAME' => [2], 'mIxEd' => [3]]);
    });

    it('should be able to read out values of each scalar type', function (): void {
        $execution = session()->execute(
            "begin
                   :pls := 7; :bf := 0.1f; :bd := 0.1d; :flag := true; :bytes := hextoraw('00ff'); :text := 'a';
                 end;",
            [
                'pls' => new Out\PlsInteger(), 'bf' => new Out\BinaryFloat(), 'bd' => new Out\BinaryDouble(),
                'flag' => new Out\Boolean(), 'bytes' => new Out\Raw(), 'text' => new Out\Varchar(),
            ],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['pls' => [7], 'bf' => [0.1], 'bd' => [0.1], 'flag' => [true], 'bytes' => ["\x00\xff"], 'text' => ['a']]);
    });

    it('should be able to read number out values as the number mode maps them', function (NumberMode $numbers, array $values): void {
        $execution = session()->execute(
            'begin :fraction := 12.5; :integral := 5; :huge := 1e30; :io := :io + 0.25; end;',
            ['fraction' => new Out\Number(), 'integral' => new Out\Number(), 'huge' => new Out\Number(), 'io' => new InOut\Number(1)],
            $this->options(values: new ValueMapping(numbers: $numbers)),
        );

        expect($execution->outValues())->toBe($values);
    })->with([
        [NumberMode::Exact, ['fraction' => ['12.5'], 'integral' => [5], 'huge' => ['1000000000000000000000000000000'], 'io' => ['1.25']]],
        [NumberMode::Float, ['fraction' => [12.5], 'integral' => [5], 'huge' => ['1000000000000000000000000000000'], 'io' => [1.25]]],
    ]);

    it('should be able to read temporal out values as strings', function (): void {
        $connection = session();

        $execution = inTimeZone('America/Sao_Paulo', fn (): Response => $connection->execute(
            "begin
                   :d := date '2026-03-01' + 1/24; :ts := timestamp '2026-03-01 10:00:00.123456789';
                   :tz := timestamp '2026-03-01 10:00:00.5 +05:45';
                   :ltz := cast(timestamp '2026-03-01 13:00:00 +00:00' as timestamp with local time zone);
                   :d_io := :d_io + 1; :ltz_io := :ltz_io;
                 end;",
            [
                'd' => new Out\Date(), 'ts' => new Out\Timestamp(), 'tz' => new Out\TimestampTz(), 'ltz' => new Out\TimestampLtz(),
                // These travel as TIMESTAMP and TSTZ, and come back as the type
                // declared.
                'd_io' => new InOut\Date(new DateTimeImmutable('2026-03-01 10:00:00.5')),
                'ltz_io' => new InOut\TimestampLtz(new DateTimeImmutable('2026-03-01 13:00:00', new DateTimeZone('UTC'))),
            ],
            $this->options(values: new ValueMapping(temporals: TemporalMode::String)),
        ));

        expect($execution->outValues())->toBe([
            'd' => ['2026-03-01 01:00:00'],
            'ts' => ['2026-03-01 10:00:00.123456789'],
            'tz' => ['2026-03-01 10:00:00.500000000 +05:45'],
            'ltz' => ['2026-03-01 10:00:00.000000000 -03:00'],
            'd_io' => ['2026-03-02 10:00:00'],
            'ltz_io' => ['2026-03-01 10:00:00.000000000 -03:00'],
        ]);
    });

    it('should be able to read temporal out values as objects', function (): void {
        $connection = session();

        $execution = inTimeZone('America/Sao_Paulo', fn (): Response => $connection->execute(
            "begin
                   :d := date '2026-03-01' + 1/24; :ts := timestamp '2026-03-01 10:00:00.123456789';
                   :tz := timestamp '2026-03-01 10:00:00.5 +05:45';
                   :ltz := cast(timestamp '2026-03-01 13:00:00 +00:00' as timestamp with local time zone);
                   :d_io := :d_io + 1; :ltz_io := :ltz_io;
                 end;",
            [
                'd' => new Out\Date(), 'ts' => new Out\Timestamp(), 'tz' => new Out\TimestampTz(), 'ltz' => new Out\TimestampLtz(),
                'd_io' => new InOut\Date(new DateTimeImmutable('2026-03-01 10:00:00.5')),
                'ltz_io' => new InOut\TimestampLtz(new DateTimeImmutable('2026-03-01 13:00:00', new DateTimeZone('UTC'))),
            ],
            $this->options(values: new ValueMapping(temporals: TemporalMode::Object)),
        ));

        ['d' => [$date], 'ts' => [$timestamp], 'tz' => [$zoned], 'ltz' => [$local], 'd_io' => [$dateInOut], 'ltz_io' => [$localInOut]] = $execution->outValues();
        expect(temporalText($date))->toBe('+2026-03-01 01:00:00.000000 America/Sao_Paulo')
            ->and(temporalText($timestamp))->toBe('+2026-03-01 10:00:00.123456 America/Sao_Paulo')
            ->and(temporalText($zoned))->toBe('+2026-03-01 10:00:00.500000 +05:45')
            ->and(temporalText($local))->toBe('+2026-03-01 10:00:00.000000 America/Sao_Paulo')
            ->and(temporalText($dateInOut))->toBe('+2026-03-02 10:00:00.000000 America/Sao_Paulo')
            ->and(temporalText($localInOut))->toBe('+2026-03-01 10:00:00.000000 America/Sao_Paulo');
    });

    it('should be able to read interval out values in either temporal mode', function (TemporalMode $temporals): void {
        $execution = session()->execute(
            "begin :ds := interval '1 02:03:04.5' day to second; :ym := interval '1-2' year to month; end;",
            ['ds' => new Out\IntervalDs(), 'ym' => new Out\IntervalYm()],
            $this->options(values: new ValueMapping(temporals: $temporals)),
        );

        ['ds' => [$dayToSecond], 'ym' => [$yearToMonth]] = $execution->outValues();
        expect(temporalText($dayToSecond))->toBe('+0Y0M1DT2H3M4S.500000')
            ->and(temporalText($yearToMonth))->toBe('+1Y2M0DT0H0M0S.000000');
    })->with([TemporalMode::Object, TemporalMode::String]);

    it('should be able to read a lob out value as a locator', function (): void {
        $execution = session()->execute("begin :lob := to_clob('a'); end;", ['lob' => new Out\Clob()], $this->options());

        [$lob] = $execution->outValues()['lob'];
        assert($lob instanceof Locator);
        expect($lob->readChunk())->toBe('a');
    });

    it('should be able to read a lob out value inline', function (): void {
        $execution = session()->execute(
            "begin :lob := to_clob('a'); end;",
            ['lob' => new Out\Clob()],
            $this->options(values: new ValueMapping(lobs: LobMode::Inline)),
        );

        expect($execution->outValues())->toBe(['lob' => ['a']]);
    });
});

/**
 * A `DateInterval` with the fields given, beyond what an interval spec can
 * write.
 */
function interval(int $y = 0, int $m = 0, int $d = 0, int $h = 0, int $i = 0, int $s = 0, float $f = 0.0, bool $invert = false): DateInterval
{
    $interval = new DateInterval('PT0S');
    $interval->y = $y;
    $interval->m = $m;
    $interval->d = $d;
    $interval->h = $h;
    $interval->i = $i;
    $interval->s = $s;
    $interval->f = $f;
    $interval->invert = $invert ? 1 : 0;

    return $interval;
}
