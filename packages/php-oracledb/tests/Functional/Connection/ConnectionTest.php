<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Connection\ConnectionTest;

use Closure;
use DateTimeImmutable;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Exceptions\ConnectionException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Oracle;
use Rajska\Oracle\Database\Statement\ArrayDml;
use Rajska\Oracle\Database\Statement\Cursor;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use Rajska\Oracle\Database\Tracing;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table connection_items (id number(10) primary key, name varchar2(100) not null)');
    schema()->run("insert into connection_items (id, name) select level, 'Item ' || level from dual connect by level <= 3");

    $this->connection = $this->connect();
});

/**
 * Every verb of a Connection.
 *
 * @return iterable<string, array{Closure(Connection): mixed}>
 */
dataset('verbs', function () {
    yield 'run()' => [static fn (Connection $c): Execution => $c->run('select 1 from dual')];
    yield 'select()' => [static fn (Connection $c): Cursor => $c->select('select 1 from dual')];
    yield 'procedure()' => [static fn (Connection $c): Execution => $c->procedure('dbms_output.disable')];
    yield 'function()' => [static fn (Connection $c): DateTimeImmutable | string | null => $c->function('sysdate')->date()];
    yield 'runMany()' => [static fn (Connection $c): ArrayDml => $c->runMany('insert into connection_items (id, name) values (:id, :name)', [])];
    yield 'begin()' => [static fn (Connection $c) => $c->begin()];
    yield 'commit()' => [static fn (Connection $c) => $c->commit()];
    yield 'rollback()' => [static fn (Connection $c) => $c->rollback()];
    yield 'transaction()' => [static fn (Connection $c) => $c->transaction(static fn (): null => null)];
    yield 'trace()' => [static fn (Connection $c) => $c->trace(new Tracing(module: 'm'))];
    yield 'serverVersion()' => [static fn (Connection $c): string => $c->serverVersion()];
    yield 'enableOutput()' => [static fn (Connection $c) => $c->enableOutput()];
    yield 'output()' => [static fn (Connection $c): array => $c->output()];
    yield 'disableOutput()' => [static fn (Connection $c) => $c->disableOutput()];
});

describe('running statements', function (): void {
    it('reads null as the value of an empty result', function (): void {
        $value = $this->connection->select('select id from connection_items where id = :id', ['id' => -1])->value();

        expect($value)->toBeNull();
    });

    it('returns how many rows a dml statement changed', function (): void {
        $execution = $this->connection->run('update connection_items set name = name where id <= :last', ['last' => 3]);

        expect($execution->affected())->toBe(3);
    });

    it('counts no changed rows for a query', function (): void {
        $execution = $this->connection->run('select id from connection_items');

        expect($execution->affected())->toBe(0);
    });

    it('throws usage exception when the selected statement is not a query', function (): void {
        $select = fn () => $this->connection->select('update connection_items set name = name where id = 1');

        expect($select)->toThrow(UsageException::class);
    });
});

describe('connecting', function (): void {
    it('throws connection exception with code 1017 for a wrong password', function (): void {
        $connect = fn (): Connection => Oracle::connect($this->config(password: 'not-the-password'));

        expect($connect)->toThrow(function (ConnectionException $connectionException): void {
            expect($connectionException->getCode())->toBe(1017)
                ->and($connectionException->getMessage())->toStartWith('ORA-01017');
        });
    });

    it('should be able to give the server version in five parts', function (): void {
        $version = connect()->serverVersion();

        expect($version)->toMatch('/^\d+\.\d+\.\d+\.\d+\.\d+$/');
    });
});

describe('closing the connection', function (): void {
    it('throws usage exception for every verb after close', function (Closure $verb): void {
        $this->connection->close();

        $call = fn () => $verb($this->connection);

        expect($call)->toThrow(UsageException::class, 'The Connection is closed.');
    })->with('verbs');

    it('carries the sql of a statement refused after close', function (): void {
        $this->connection->close();

        $run = fn () => $this->connection->run('select 1 from dual');

        expect($run)->toThrow(function (UsageException $usageException): void {
            expect($usageException->sql())->toBe('select 1 from dual');
        });
    });

    it('closes a second time without error', function (): void {
        $this->connection->close();

        $this->connection->close();

        expect(fn () => $this->connection->run('select 1 from dual'))->toThrow(UsageException::class, 'The Connection is closed.');
    });
});
