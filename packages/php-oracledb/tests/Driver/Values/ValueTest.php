<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Values\ValueTest;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\TemporalMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table value_items (id number(10) primary key)');
    schema()->run('insert into value_items values (1)');
    schema()->run('create table value_iot (id number(10) primary key, label varchar2(10)) organization index');
    schema()->run("insert into value_iot values (1, 'one')");
    schema()->run('create table value_longs (id number(10) primary key, text long)');
    schema()->run("insert into value_longs values (1, 'long text')");
    schema()->run('insert into value_longs values (2, null)');
    schema()->run('create table value_long_raws (id number(10) primary key, bytes long raw)');
    schema()->run("insert into value_long_raws values (1, hextoraw('00FF10'))");
    schema()->run('insert into value_long_raws values (2, null)');
});

dataset('wall clocks', ['-4712-01-01 12:00:00', '-0001-12-31 23:59:59', '0001-01-01 00:00:00', '9999-12-31 23:59:59']);

dataset('date binds', [In\Date::class, In\Timestamp::class]);

describe('numbers', function (): void {
    it('should be able to read a number as an int or its exact text', function (): void {
        $row = $this->rows(session(), <<<'SQL'
            select 1 one, -1 minus_one, 0 zero,
                   9223372036854775807 int_max, -9223372036854775808 int_min,
                   9223372036854775808 two_pow_63, -9223372036854775809 below_int_min,
                   1e30 e30, 12.30 twelve_30, 0.5 half, -0.5 minus_half,
                   1234567890123456789.0123456789012345678 digits_38, 1e-130 tiny,
                   (select count(*) from dual connect by level <= 3) counted,
                   (select sum(level) from dual connect by level <= 3) summed,
                   cast(5 as number) unconstrained
              from dual
            SQL)[0];

        expect($row)->toBe([
            'ONE' => 1,
            'MINUS_ONE' => -1,
            'ZERO' => 0,
            'INT_MAX' => \PHP_INT_MAX,
            'INT_MIN' => \PHP_INT_MIN,
            'TWO_POW_63' => '9223372036854775808',
            'BELOW_INT_MIN' => '-9223372036854775809',
            'E30' => '1000000000000000000000000000000',
            'TWELVE_30' => '12.3',
            'HALF' => '0.5',
            'MINUS_HALF' => '-0.5',
            'DIGITS_38' => '1234567890123456789.0123456789012345678',
            'TINY' => '0.' . str_repeat('0', 129) . '1',
            'COUNTED' => 3,
            'SUMMED' => 6,
            'UNCONSTRAINED' => 5,
        ]);
    });

    it('should be able to read a number that is not whole as a float under the float mapping', function (): void {
        $options = $this->options(values: new ValueMapping(numbers: NumberMode::Float));

        $row = $this->rows(session(), 'select 12.5 half, 5 five, 0.1 tenth, cast(null as number) nothing from dual', options: $options)[0];

        expect($row)->toBe(['HALF' => 12.5, 'FIVE' => 5, 'TENTH' => 0.1, 'NOTHING' => null]);
    });

    it('should be able to read binary float and double columns as floats', function (): void {
        $row = $this->rows(session(), <<<'SQL'
            select to_binary_float(0.1) bf, to_binary_double(0.1) bd,
                   to_binary_float(-12.5) negative_bf, to_binary_double('1e300') huge_bd,
                   binary_float_infinity bf_inf, -binary_double_infinity bd_minus_inf,
                   cast(null as binary_float) no_bf, cast(null as binary_double) no_bd
              from dual
            SQL)[0];

        expect($row)->toBe([
            'BF' => 0.1,
            'BD' => 0.1,
            'NEGATIVE_BF' => -12.5,
            'HUGE_BD' => 1e300,
            'BF_INF' => \INF,
            'BD_MINUS_INF' => -\INF,
            'NO_BF' => null,
            'NO_BD' => null,
        ]);
    });

    it('should be able to read nan from binary float and double columns', function (): void {
        $row = $this->rows(session(), 'select binary_float_nan bf_nan, binary_double_nan bd_nan from dual')[0];

        expect($row['BF_NAN'])->toBeFloat()
            ->toBeNan()
            ->and($row['BD_NAN'])->toBeFloat()
            ->toBeNan();
    });

    it('should be able to bind a binary float or double', function (string $class, float $value, string $text): void {
        $row = $this->rows(session(), 'select to_char(:v) text, :v value from dual', ['v' => new $class($value)])[0];

        expect($row)->toBe(['TEXT' => $text, 'VALUE' => $value]);
    })->with([In\BinaryFloat::class, In\BinaryDouble::class])->with([[1.5, '1.5E+000'], [\INF, 'Inf'], [-\INF, '-Inf']]);

    it('should be able to bind nan as a binary float or double', function (string $class): void {
        $row = $this->rows(session(), 'select to_char(:v) text, :v value from dual', ['v' => new $class(\NAN)])[0];

        expect($row['TEXT'])->toBe('Nan')
            ->and($row['VALUE'])->toBeFloat()
            ->toBeNan();
    })->with([In\BinaryFloat::class, In\BinaryDouble::class]);
});

describe('dates and times', function (): void {
    it('should be able to read a date and a timestamp as the wall clock in the zone of php', function (): void {
        $row = inTimeZone('America/Sao_Paulo', fn (): array => $this->rows(session(), <<<'SQL'
            select date '2026-03-01' + 1/24 + 2/1440 + 3/86400 d,
                   cast(timestamp '2026-03-01 10:00:00' as timestamp(0)) t0,
                   cast(timestamp '2026-03-01 10:00:00.123456' as timestamp(6)) t6,
                   cast(timestamp '2026-03-01 10:00:00.123456789' as timestamp(9)) t9,
                   to_date('-4712-01-01 12:00:00', 'SYYYY-MM-DD HH24:MI:SS') bc4712,
                   to_date('-0001-12-31 23:59:59', 'SYYYY-MM-DD HH24:MI:SS') bc1,
                   to_date('9999-12-31 23:59:59', 'YYYY-MM-DD HH24:MI:SS') last,
                   cast(null as date) no_date, cast(null as timestamp) no_timestamp
              from dual
            SQL)[0]);

        expect(array_map(temporalText(...), $row))->toBe([
            'D' => '+2026-03-01 01:02:03.000000 America/Sao_Paulo',
            'T0' => '+2026-03-01 10:00:00.000000 America/Sao_Paulo',
            'T6' => '+2026-03-01 10:00:00.123456 America/Sao_Paulo',
            'T9' => '+2026-03-01 10:00:00.123456 America/Sao_Paulo',
            'BC4712' => '-4711-01-01 12:00:00.000000 America/Sao_Paulo',
            'BC1' => '+0000-12-31 23:59:59.000000 America/Sao_Paulo',
            'LAST' => '+9999-12-31 23:59:59.000000 America/Sao_Paulo',
            'NO_DATE' => null,
            'NO_TIMESTAMP' => null,
        ]);
    });

    it('should be able to bind a fetched wall clock back as the same date', function (string $text, string $class): void {
        $equal = inTimeZone('America/Sao_Paulo', function () use ($text, $class): mixed {
            $session = session();
            $fetched = $this->value($session, "select to_date('$text', 'SYYYY-MM-DD HH24:MI:SS') from dual");

            return $this->value($session, "select case when :v = to_date('$text', 'SYYYY-MM-DD HH24:MI:SS') then 1 else 0 end from dual", ['v' => new $class($fetched)]);
        });

        expect($equal)->toBe(1);
    })->with('wall clocks')->with('date binds');

    it('should be able to read a bound wall clock back unchanged', function (string $text, string $class): void {
        [$fetched, $readBack] = inTimeZone('America/Sao_Paulo', function () use ($text, $class): array {
            $session = session();
            $fetched = $this->value($session, "select to_date('$text', 'SYYYY-MM-DD HH24:MI:SS') from dual");

            return [$fetched, $this->value($session, 'select :v from dual', ['v' => new $class($fetched)])];
        });

        expect(temporalText($readBack))->toBe(temporalText($fetched));
    })->with('wall clocks')->with('date binds');

    it('should be able to read the offset of a timestamp with time zone', function (): void {
        $row = $this->rows(session(), <<<'SQL'
            select timestamp '2026-03-01 10:00:00.5 -03:00' minus3,
                   timestamp '2026-03-01 10:00:00.123456789 +05:45' plus545,
                   timestamp '2026-03-01 10:00:00 +00:00' zero,
                   timestamp '2026-07-01 10:00:00 America/New_York' region,
                   cast(null as timestamp with time zone) nothing
              from dual
            SQL)[0];

        expect(array_map(temporalText(...), $row))->toBe([
            'MINUS3' => '+2026-03-01 10:00:00.500000 -03:00',
            'PLUS545' => '+2026-03-01 10:00:00.123456 +05:45',
            'ZERO' => '+2026-03-01 10:00:00.000000 +00:00',
            'REGION' => '+2026-07-01 14:00:00.000000 +00:00',
            'NOTHING' => null,
        ]);
    });

    it('should be able to store the offset of a bound date', function (DateTimeInterface $date, string $expected): void {
        $stored = inTimeZone('America/Sao_Paulo', fn (): mixed => $this->value(session(), "select to_char(:v, 'YYYY-MM-DD HH24:MI:SS.FF6 TZH:TZM') from dual", ['v' => new In\TimestampTz($date)]));

        expect($stored)->toBe($expected);
    })->with([
        'a date in kathmandu' => [new DateTimeImmutable('2026-03-01 10:00:00.123456', new DateTimeZone('Asia/Kathmandu')), '2026-03-01 10:00:00.123456 +05:45'],
        'a date in new york in summer' => [new DateTimeImmutable('2026-07-01 10:00:00', new DateTimeZone('America/New_York')), '2026-07-01 10:00:00.000000 -04:00'],
        'a mutable date' => [new DateTime('2026-01-01 10:00:00', new DateTimeZone('America/New_York')), '2026-01-01 10:00:00.000000 -05:00'],
        'a date in utc' => [new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('UTC')), '2026-03-01 10:00:00.000000 +00:00'],
    ]);

    it('should be able to read a bound date back with its offset', function (DateTimeInterface $date, string $expected): void {
        $readBack = inTimeZone('America/Sao_Paulo', fn (): mixed => $this->value(session(), 'select :v from dual', ['v' => new In\TimestampTz($date)]));

        expect(temporalText($readBack))->toBe($expected);
    })->with([
        'a date in kathmandu' => [new DateTimeImmutable('2026-03-01 10:00:00.123456', new DateTimeZone('Asia/Kathmandu')), '+2026-03-01 10:00:00.123456 +05:45'],
        'a date in new york in summer' => [new DateTimeImmutable('2026-07-01 10:00:00', new DateTimeZone('America/New_York')), '+2026-07-01 10:00:00.000000 -04:00'],
        'a mutable date' => [new DateTime('2026-01-01 10:00:00', new DateTimeZone('America/New_York')), '+2026-01-01 10:00:00.000000 -05:00'],
        'a date in utc' => [new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('UTC')), '+2026-03-01 10:00:00.000000 +00:00'],
    ]);

    it('should not be able to bind a date whose offset has seconds with its time zone', function (): void {
        $localMeanTime = new DateTimeImmutable('1890-01-01 00:00:00', new DateTimeZone('America/Sao_Paulo'));

        expect(fn (): mixed => session()->execute('select :v from dual', ['v' => new In\TimestampTz($localMeanTime)], $this->options()))
            ->toThrow(function (UsageException $usageException): void {
                expect($usageException->getMessage())->toContain("Bind 'v'")->toContain('whole minutes');
            });
    });

    it('should be able to bind a date whose offset has seconds as an instant', function (): void {
        $localMeanTime = new DateTimeImmutable('1890-01-01 00:00:00', new DateTimeZone('America/Sao_Paulo'));

        $utc = $this->value(
            session(),
            "select to_char(sys_extract_utc(cast(:v as timestamp with time zone)), 'YYYY-MM-DD HH24:MI:SS') from dual",
            ['v' => new In\TimestampLtz($localMeanTime)],
        );

        expect($utc)->toBe('1890-01-01 03:06:28');
    });

    it('should be able to read a timestamp with local time zone as the instant in the zone of php', function (string $zone, string $expected): void {
        $row = inTimeZone($zone, fn (): array => $this->rows(session(), <<<'SQL'
            select cast(timestamp '2026-03-01 13:00:00.25 +00:00' as timestamp with local time zone) instant,
                   cast(null as timestamp with local time zone) nothing
              from dual
            SQL)[0]);

        expect(array_map(temporalText(...), $row))->toBe(['INSTANT' => $expected, 'NOTHING' => null]);
    })->with([
        ['America/Sao_Paulo', '+2026-03-01 10:00:00.250000 America/Sao_Paulo'],
        ['Asia/Tokyo', '+2026-03-01 22:00:00.250000 Asia/Tokyo'],
    ]);

    it('names the zone of php as the session time zone', function (string $zone): void {
        $sessionZone = inTimeZone($zone, fn (): mixed => $this->value(session(), 'select sessiontimezone from dual'));

        expect($sessionZone)->toBe($zone);
    })->with(['America/New_York', 'UTC']);

    it('should be able to read intervals as date intervals', function (): void {
        $row = $this->rows(session(), <<<'SQL'
            select interval '3 04:05:06.789' day to second ds,
                   interval '-3 04:05:06.123456789' day(2) to second(9) negative_ds,
                   interval '2-5' year to month ym,
                   interval '-2-5' year to month negative_ym,
                   cast(null as interval day to second) no_ds,
                   cast(null as interval year to month) no_ym
              from dual
            SQL)[0];

        expect(array_map(temporalText(...), $row))->toBe([
            'DS' => '+0Y0M3DT4H5M6S.789000',
            'NEGATIVE_DS' => '-0Y0M3DT4H5M6S.123456',
            'YM' => '+2Y5M0DT0H0M0S.000000',
            'NEGATIVE_YM' => '-2Y5M0DT0H0M0S.000000',
            'NO_DS' => null,
            'NO_YM' => null,
        ]);
    });

    it('should be able to read temporals as iso text under the string mapping', function (): void {
        $options = $this->options(values: new ValueMapping(temporals: TemporalMode::String));

        $row = inTimeZone('America/Sao_Paulo', fn (): array => $this->rows(session(), <<<'SQL'
            select date '2026-03-01' + 1/24 d,
                   cast(timestamp '2026-03-01 10:00:00' as timestamp(0)) t0,
                   cast(timestamp '2026-03-01 10:00:00.123456789' as timestamp(9)) t9,
                   timestamp '2026-03-01 10:00:00.5 +05:45' tz,
                   cast(timestamp '2026-03-01 13:00:00.25 +00:00' as timestamp with local time zone) ltz,
                   to_date('-4712-01-01', 'SYYYY-MM-DD') bc,
                   interval '1 02:03:04' day to second ds,
                   cast(null as date) nothing
              from dual
            SQL, options: $options)[0]);

        expect(array_map(temporalText(...), $row))->toBe([
            'D' => '2026-03-01 01:00:00',
            'T0' => '2026-03-01 10:00:00.000000000',
            'T9' => '2026-03-01 10:00:00.123456789',
            'TZ' => '2026-03-01 10:00:00.500000000 +05:45',
            'LTZ' => '2026-03-01 10:00:00.250000000 -03:00',
            'BC' => '-4711-01-01 00:00:00',
            'DS' => '+0Y0M1DT2H3M4S.000000',
            'NOTHING' => null,
        ]);
    });
});

describe('other types', function (): void {
    it('should be able to read char, raw and boolean columns', function (): void {
        $row = $this->rows(session(), <<<'SQL'
            select cast('ab' as char(5)) ch, cast(unistr('\00e7b') as nchar(4)) nch,
                   hextoraw('00FF10') bytes, true yes, false no,
                   cast(null as char(1)) no_ch, cast(null as nchar(1)) no_nch,
                   cast(null as raw(1)) no_bytes, cast(null as boolean) no_flag
              from dual
            SQL)[0];

        expect($row)->toBe([
            'CH' => 'ab   ',
            'NCH' => 'çb  ',
            'BYTES' => "\x00\xff\x10",
            'YES' => true,
            'NO' => false,
            'NO_CH' => null,
            'NO_NCH' => null,
            'NO_BYTES' => null,
            'NO_FLAG' => null,
        ]);
    });

    it('should be able to read a long column as text', function (): void {
        $rows = $this->rows(session(), 'select id, text from value_longs order by id');

        expect($rows)->toBe([['ID' => 1, 'TEXT' => 'long text'], ['ID' => 2, 'TEXT' => null]]);
    });

    it('should be able to read a long raw column as bytes', function (): void {
        $rows = $this->rows(session(), 'select id, bytes from value_long_raws order by id');

        expect($rows)->toBe([['ID' => 1, 'BYTES' => "\x00\xff\x10"], ['ID' => 2, 'BYTES' => null]]);
    });

    it('should be able to read a rowid as its text', function (string $table): void {
        $row = $this->rows(session(), "select rowid rid, cast(rowid as varchar2(4000)) rid_text, cast(null as rowid) no_rid from $table")[0];

        expect($row['RID'])->toBe($row['RID_TEXT'])
            ->and($row['NO_RID'])->toBeNull();
    })->with(['value_items', 'value_iot']);

    it('should be able to bind a rowid to find its row', function (string $table, string $column, int | string $expected): void {
        $session = session();
        $rowid = $this->value($session, "select rowid from $table");
        assert(\is_string($rowid));

        $found = $this->value($session, "select $column from $table where rowid = :r", ['r' => new In\Rowid($rowid)]);

        expect($found)->toBe($expected);
    })->with([
        'a rowid' => ['value_items', 'id', 1],
        'the urowid of an index organized table' => ['value_iot', 'label', 'one'],
    ]);
});

describe('unusual nls settings', function (): void {
    it('gives the same values under the default mapping', function (): void {
        $row = inTimeZone('America/Sao_Paulo', function (): array {
            $session = session();
            $session->execute(<<<'SQL'
                alter session set nls_numeric_characters = ',.' nls_date_format = 'DD/MON/RR HH:MI'
                    nls_timestamp_format = 'DD.MM.YYYY FF3' nls_timestamp_tz_format = 'TZR DD.MM.YYYY'
                    nls_date_language = 'GERMAN' nls_territory = 'GERMANY' nls_language = 'GERMAN'
                SQL, [], $this->options());

            return $this->rows($session, <<<'SQL'
                select 12.5 num, 1e-5 tiny, 123456789 whole, to_binary_float(1.5) bf, to_binary_double(0.1) bd,
                       date '2026-03-01' + 1/24 d,
                       cast(timestamp '2026-03-01 10:00:00.123456789' as timestamp(9)) ts,
                       timestamp '2026-03-01 10:00:00.5 +05:45' tz,
                       cast(timestamp '2026-03-01 13:00:00.25 +00:00' as timestamp with local time zone) ltz,
                       interval '1 02:03:04.5' day to second ds, interval '-2-5' year to month ym,
                       cast('ab' as char(3)) ch, hextoraw('0A') bytes, true flag
                  from dual
                SQL)[0];
        });

        expect(array_map(temporalText(...), $row))->toBe([
            'NUM' => '12.5',
            'TINY' => '0.00001',
            'WHOLE' => 123456789,
            'BF' => 1.5,
            'BD' => 0.1,
            'D' => '+2026-03-01 01:00:00.000000 America/Sao_Paulo',
            'TS' => '+2026-03-01 10:00:00.123456 America/Sao_Paulo',
            'TZ' => '+2026-03-01 10:00:00.500000 +05:45',
            'LTZ' => '+2026-03-01 10:00:00.250000 America/Sao_Paulo',
            'DS' => '+0Y0M1DT2H3M4S.500000',
            'YM' => '-2Y5M0DT0H0M0S.000000',
            'CH' => 'ab ',
            'BYTES' => "\x0a",
            'FLAG' => true,
        ]);
    });

    it('gives the same numbers under the float mapping', function (): void {
        $session = session();
        $session->execute(<<<'SQL'
            alter session set nls_numeric_characters = ',.' nls_date_format = 'DD/MON/RR HH:MI'
                nls_timestamp_format = 'DD.MM.YYYY FF3' nls_timestamp_tz_format = 'TZR DD.MM.YYYY'
                nls_date_language = 'GERMAN' nls_territory = 'GERMANY' nls_language = 'GERMAN'
            SQL, [], $this->options());

        $row = $this->rows($session, 'select 12.5 num, 1e-5 tiny, 123456789 whole from dual', options: $this->options(values: new ValueMapping(numbers: NumberMode::Float)))[0];

        expect($row)->toBe(['NUM' => 12.5, 'TINY' => 1.0E-5, 'WHOLE' => 123456789]);
    });

    it('gives the same iso text under the string mapping', function (): void {
        $options = $this->options(values: new ValueMapping(temporals: TemporalMode::String));

        $row = inTimeZone('America/Sao_Paulo', function () use ($options): array {
            $session = session();
            $session->execute(<<<'SQL'
                alter session set nls_date_format = 'DD/MON/RR HH:MI' nls_timestamp_format = 'DD.MM.YYYY FF3'
                    nls_timestamp_tz_format = 'TZR DD.MM.YYYY' nls_numeric_characters = ',.' nls_date_language = 'GERMAN'
                SQL, [], $this->options());

            return $this->rows($session, <<<'SQL'
                select date '2026-03-01' + 1/24 d,
                       cast(timestamp '2026-03-01 10:00:00' as timestamp(0)) t0,
                       cast(timestamp '2026-03-01 10:00:00.123456789' as timestamp(9)) t9,
                       timestamp '2026-03-01 10:00:00.5 +05:45' tz,
                       cast(timestamp '2026-03-01 13:00:00.25 +00:00' as timestamp with local time zone) ltz,
                       to_date('-4712-01-01', 'SYYYY-MM-DD') bc,
                       interval '1 02:03:04' day to second ds,
                       cast(null as date) nothing
                  from dual
                SQL, options: $options)[0];
        });

        expect(array_map(temporalText(...), $row))->toBe([
            'D' => '2026-03-01 01:00:00',
            'T0' => '2026-03-01 10:00:00.000000000',
            'T9' => '2026-03-01 10:00:00.123456789',
            'TZ' => '2026-03-01 10:00:00.500000000 +05:45',
            'LTZ' => '2026-03-01 10:00:00.250000000 -03:00',
            'BC' => '-4711-01-01 00:00:00',
            'DS' => '+0Y0M1DT2H3M4S.000000',
            'NOTHING' => null,
        ]);
    });
});
