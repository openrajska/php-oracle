<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Connection\ConnectionTest;

use DateTimeImmutable;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Exceptions\ConnectionException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\ArrayDml;
use Rajska\Oracle\Database\Statement\Cursor;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use Rajska\Oracle\Database\Tracing;
use Throwable;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table connection_items (id number(10) primary key, name varchar2(100) not null)');
    schema()->run("insert into connection_items (id, name) select level, 'Item ' || level from dual connect by level <= 3");
});

describe('running statements', function (): void {
    it('should be able to read null as the value of an empty result', function (): void {
        $value = connect()->select('select id from connection_items where id = :id', ['id' => -1])->value();

        expect($value)->toBeNull();
    });

    it('should be able to count the rows a dml statement changed', function (): void {
        $execution = connect()->run('update connection_items set name = name where id <= :last', ['last' => 3]);

        expect($execution->affected())->toBe(3);
    });

    it('counts no changed rows for a query', function (): void {
        $execution = connect()->run('select id from connection_items');

        expect($execution->affected())->toBe(0);
    });

    it('should not be able to select a statement that is not a query', function (): void {
        expect(fn (): Cursor => connect()->select('update connection_items set name = name where id = 1'))
            ->toThrow(UsageException::class, 'select() runs a query, and this statement is not one; run it with run().');
    });
});

describe('opening and closing the connection', function (): void {
    it('should not be able to connect with a wrong password', function (): void {
        expect(fn (): Connection => connect(password: 'not-the-password'))->toThrow(function (ConnectionException $connectionException): void {
            expect($connectionException->getCode())->toBe(1017)
                ->and($connectionException->getMessage())->toStartWith('ORA-01017');
        });
    });

    it('should be able to give the server version in five parts', function (): void {
        $version = connect()->serverVersion();

        expect($version)->toMatch('/^\d+\.\d+\.\d+\.\d+\.\d+$/');
    });

    it('should not be able to call a method after close', function (string $method): void {
        $connection = connect();

        $connection->close();

        expect(fn (): mixed => $connection->$method())->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['begin', 'commit', 'rollback', 'serverVersion', 'enableOutput', 'output', 'disableOutput']);

    it('should not be able to run a statement after close', function (string $method): void {
        $connection = connect();

        $connection->close();

        expect(fn (): mixed => $connection->$method('select 1 from dual'))->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['run', 'select']);

    it('should not be able to call a procedure after close', function (): void {
        $connection = connect();

        $connection->close();

        expect(fn (): Execution => $connection->procedure('dbms_output.disable'))->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to call a function after close', function (): void {
        $connection = connect();

        $connection->close();

        expect(fn (): DateTimeImmutable | string | null => $connection->function('sysdate')->date())->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to run many rows after close', function (): void {
        $connection = connect();

        $connection->close();

        expect(fn (): ArrayDml => $connection->runMany('insert into connection_items (id, name) values (:id, :name)', []))->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to run a transaction in a closure after close', function (): void {
        $connection = connect();

        $connection->close();

        expect(fn (): mixed => $connection->transaction(static fn (): null => null))->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to trace after close', function (): void {
        $connection = connect();

        $connection->close();

        expect(fn () => $connection->trace(new Tracing(module: 'm')))->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('carries the sql of a statement refused after close', function (): void {
        $connection = connect();

        $connection->close();

        expect(fn (): Execution => $connection->run('select 1 from dual'))->toThrow(function (UsageException $usageException): void {
            expect($usageException->sql())->toBe('select 1 from dual');
        });
    });

    it('should be able to close a connection twice', function (): void {
        $connection = connect();
        $connection->close();

        expect(fn () => $connection->close())->not->toThrow(Throwable::class);
    });
});
