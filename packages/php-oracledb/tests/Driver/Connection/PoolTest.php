<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Connection\PoolTest;

use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\Exceptions\ConnectionException;
use Rajska\Oracle\Database\Exceptions\PoolExhaustedException;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use Rajska\Oracle\Database\Tracing;

uses(TestCase::class);

describe('pools', function (): void {
    it('should not be able to connect when every session is held, naming the acquire timeout', function (): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        session(...$fields);

        expect(fn (): Session => session(...$fields))->toThrow(function (PoolExhaustedException $exception): void {
            expect($exception->getCode())->toBe(0)
                ->and($exception->getMessage())->toContain('acquireTimeout')
                ->and($exception->sql())->toBeNull();
        });
    });

    it('shares one pool between configs that differ only outside the pool key', function (string $field, mixed $value): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        session(...$fields);

        expect(fn (): Session => session(...[$field => $value] + $fields))->toThrow(PoolExhaustedException::class);
    })->with([
        ['values', new ValueMapping(numbers: NumberMode::Float)],
        ['rowShape', RowShape::List],
        ['keyCase', KeyCase::Lower],
        ['tracing', new Tracing(module: 'another module')],
        ['callTimeout', 30],
        ['fetchSize', 7],
    ]);

    it('opens another pool for another field of the pool key', function (string $field, int $value): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        $sid = $this->sid(session(...$fields));

        $other = session(...[$field => $value] + $fields);

        expect($this->sid($other))->not->toBe($sid);
    })->with([
        ['statementCacheSize', 7],
        ['pingInterval', 30],
    ]);

    it('opens another pool for another password', function (): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        session(...$fields)->close();

        // The first Pool's Session is free: a shared Pool would hand it over,
        // while a Pool of its own logs on and fails.
        expect(fn (): Session => session(...['password' => 'not-the-password'] + $fields))
            ->toThrow(function (ConnectionException $exception): void {
                expect($exception->getCode())->toBe(1017);
            });
    });
});
