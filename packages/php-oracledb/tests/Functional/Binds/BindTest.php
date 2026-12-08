<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Binds\BindTest;

use DateTimeImmutable;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Exceptions\ArrayDmlFailedException;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\ArrayDml;
use Rajska\Oracle\Database\Statement\Cursor;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table bind_rows (id number(10) primary key, code varchar2(10) not null unique, qty number(10) not null)');
    schema()->run(<<<'SQL'
        create procedure bind_echo(p_value number) is
        begin
            null;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create function bind_number(p_value number) return number is
        begin
            return p_value;
        end;
        SQL);
});

describe('plain binds', function (): void {
    it('should be able to bind plain values by name ignoring case', function (): void {
        $binds = ['id' => 1, 'PRICE' => 0.1, 'flag' => true, 'nothing' => null];

        $matches = connect()->select('select count(*) from dual where :Id = 1 and :price = 0.1 and :flag and :nothing is null', $binds)->value();

        expect($matches)->toBe(1);
    });

    it('should not be able to bind a date by itself', function (): void {
        expect(fn (): Cursor => connect()->select('select :at from dual', ['at' => new DateTimeImmutable()]))
            ->toThrow(UsageException::class, "Bind 'at': a DateTimeInterface does not bind by itself; use In\\Date or In\\Timestamp.");
    });

    it('should not be able to bind a list of values', function (): void {
        // @phpstan-ignore argument.type (a list is the mistake under test)
        expect(fn (): Cursor => connect()->select('select :id from dual', [1]))
            ->toThrow(UsageException::class, "key every value by its placeholder name without ':'");
    });
});

describe('secrets', function (): void {
    it('never shows a value bound to a block the server refuses', function (): void {
        expect(fn (): Execution => connect()->run('begin :n := to_number(:text); end;', ['n' => new Out\Number(), 'text' => 'zq32secret']))
            ->toThrow(function (QueryException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret')
                    ->and((string) $exception)->not->toContain('zq32secret');
            });
    });

    it('never shows the value of a typed bind to a block the server refuses', function (): void {
        expect(fn (): Execution => connect()->run('begin :n := to_number(:text); end;', ['n' => new Out\Number(), 'text' => new In\Varchar('zq32secret')]))
            ->toThrow(function (QueryException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret')
                    ->and((string) $exception)->not->toContain('zq32secret');
            });
    });

    it('never shows a value bound to a block the library refuses', function (): void {
        expect(fn (): Execution => connect()->run('begin :n := to_number(:text); end;', ['n' => new Out\Number(), 'text' => ['zq32secret']]))
            ->toThrow(function (UsageException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret');
            });
    });

    it('never shows a value passed to a procedure the server refuses', function (): void {
        expect(fn (): Execution => connect()->procedure('bind_echo', ['p_value' => 'zq32secret']))
            ->toThrow(function (QueryException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret')
                    ->and((string) $exception)->not->toContain('zq32secret');
            });
    });

    it('never shows a value passed to a procedure the library refuses', function (): void {
        expect(fn (): Execution => connect()->procedure('bind_echo', ['p_value' => ['zq32secret']]))
            ->toThrow(function (UsageException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret');
            });
    });

    it('never shows a value passed to a function the server refuses', function (): void {
        expect(fn (): float | int | string | null => connect()->function('bind_number', ['p_value' => 'zq32secret'])->number())
            ->toThrow(function (QueryException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret')
                    ->and((string) $exception)->not->toContain('zq32secret');
            });
    });

    it('never shows a value passed to a function the library refuses', function (): void {
        expect(fn (): float | int | string | null => connect()->function('bind_number', ['p_value' => ['zq32secret']])->number())
            ->toThrow(function (UsageException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret');
            });
    });

    it('never shows the values of rows the server refuses', function (): void {
        $rows = [['id' => 1, 'code' => 'zq32secret', 'qty' => 1], ['id' => 2, 'code' => 'zq32secret', 'qty' => 1]];

        expect(fn (): ArrayDml => connect()->runMany('insert into bind_rows (id, code, qty) values (:id, :code, :qty)', $rows))
            ->toThrow(function (ArrayDmlFailedException $exception): void {
                [$duplicate] = $exception->rows();

                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret')
                    ->and($duplicate->message)->not->toContain('zq32secret');
            });
    });

    it('never shows the value of a row the library refuses', function (): void {
        $rows = [['id' => 1, 'code' => 'a', 'qty' => 1], ['id' => 2, 'code' => 'b', 'qty' => 'zq32secret']];

        expect(fn (): ArrayDml => connect()->runMany('insert into bind_rows (id, code, qty) values (:id, :code, :qty)', $rows))
            ->toThrow(function (UsageException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret')
                    ->and($exception->sql())->not->toContain('zq32secret');
            });
    });

    it('never shows a number it refuses as a decimal literal', function (string $class): void {
        expect(fn (): object => new $class('1e5zq32secret'))
            ->toThrow(function (UsageException $exception): void {
                expect($exception->getMessage())->not->toContain('zq32secret');
            });
    })->with([In\Number::class, InOut\Number::class]);
});
