<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Binds\BindTest;

use Closure;
use DateTimeImmutable;
use Exception;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\In\Boolean;
use Rajska\Oracle\Database\Binds\In\Number;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\InOut\PlsInteger;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Exceptions\ArrayDmlFailedException;
use Rajska\Oracle\Database\Exceptions\OracleException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\ArrayDml;
use Rajska\Oracle\Database\Statement\Cursor;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use SensitiveParameter;
use Throwable;
use TypeError;

uses(TestCase::class);

const INSERT = 'insert into bind_rows (id, code, qty) values (:id, :code, :qty)';

enum Priority: int
{
    case Low = 1;
    case High = 2;
}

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
        $binds = ['id' => 1, 'PRICE' => 0.1, 'priority' => Priority::High, 'flag' => true, 'nothing' => null];

        $matches = connect()->select(
            'select count(*) from dual where :Id = 1 and :price = 0.1 and :priority = 2 and :flag and :nothing is null',
            $binds,
        )->value();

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
    it('never shows a bound value in an error', function (Closure $failure): void {
        $secret = 'zq32secret';

        expect(fn () => $failure($secret))->toThrow(function (Exception $exception) use ($secret): void {
            expect(everythingShown($exception))->not->toContain($secret);
        });
    })->with([
        'a block the server refuses' => [static fn (#[SensitiveParameter] string $secret): Execution => connect()->run('begin :n := to_number(:text); end;', ['n' => new Out\Number(), 'text' => $secret])],
        'a typed bind the server refuses' => [static fn (#[SensitiveParameter] string $secret): Execution => connect()->run('begin :n := to_number(:text); end;', ['n' => new Out\Number(), 'text' => new In\Varchar($secret)])],
        'a block the library refuses' => [static fn (#[SensitiveParameter] string $secret): Execution => connect()->run('begin :n := :text; end;', ['n' => new Out\Number(), 'text' => [$secret]])],
        'rows the server refuses' => [static fn (#[SensitiveParameter] string $secret): ArrayDml => connect()->runMany(INSERT, [['id' => 1, 'code' => $secret, 'qty' => 1], ['id' => 2, 'code' => $secret, 'qty' => 1]])],
        'a row the library refuses' => [static fn (#[SensitiveParameter] string $secret): ArrayDml => connect()->runMany(INSERT, [['id' => 1, 'code' => 'a', 'qty' => 1], ['id' => 2, 'code' => 'b', 'qty' => $secret]])],
        'a procedure the server refuses' => [static fn (#[SensitiveParameter] string $secret): Execution => connect()->procedure('bind_echo', ['p_value' => $secret])],
        'a procedure the library refuses' => [static fn (#[SensitiveParameter] string $secret): Execution => connect()->procedure('bind_echo', ['p_value' => [$secret]])],
        'a function the server refuses' => [static fn (#[SensitiveParameter] string $secret): float | int | string | null => connect()->function('bind_number', ['p_value' => $secret])->number()],
        'a function the library refuses' => [static fn (#[SensitiveParameter] string $secret): float | int | string | null => connect()->function('bind_number', ['p_value' => [$secret]])->number()],
        'an in number that is not a decimal literal' => [static fn (#[SensitiveParameter] string $secret): Number => new In\Number("1e5$secret")],
        'an in out number that is not a decimal literal' => [static fn (#[SensitiveParameter] string $secret): InOut\Number => new InOut\Number("1e5$secret")],
    ]);

    it('never shows a bound value in a type error', function (Closure $failure): void {
        $secret = 'zq32secret';

        expect(fn () => $failure($secret))->toThrow(function (TypeError $typeError) use ($secret): void {
            expect(everythingShown($typeError))->not->toContain($secret);
        });
    })->with([
        'a text for an in boolean' => [static fn (#[SensitiveParameter] string $secret): Boolean => new In\Boolean($secret)], // @phpstan-ignore argument.type (the mistake is the point)
        'a text for an in out pls integer' => [static fn (#[SensitiveParameter] string $secret): PlsInteger => new InOut\PlsInteger($secret)], // @phpstan-ignore argument.type (the mistake is the point)
    ]);
});

/**
 * What an exception shows: its message and trace with their arguments, its
 * SQL, and the message of every failed row.
 */
function everythingShown(Throwable $thrown): string
{
    $shown = (string) $thrown;
    if ($thrown instanceof OracleException) {
        $shown .= $thrown->sql();
    }
    if ($thrown instanceof ArrayDmlFailedException) {
        foreach ($thrown->rows() as $row) {
            $shown .= $row->message;
        }
    }

    return $shown;
}
