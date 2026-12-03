<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Connection\SessionTest;

use Rajska\Oracle\Database\Exceptions\ConnectionLostException;
use Rajska\Oracle\Database\Exceptions\TimeoutException;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use Rajska\Oracle\Database\Tracing;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run(<<<'SQL'
        create function session_slow(p_value number, p_seconds number) return number is
        begin
            dbms_session.sleep(p_seconds);
            return p_value;
        end;
        SQL);
    schema()->run('create table session_bulk (id number(10) primary key)');
    schema()->run('insert into session_bulk (id) select level from dual connect by level <= 10000');
});

describe('sessions', function (): void {
    it('should be able to give the server version in five parts, as version full', function (): void {
        $connection = session();

        $version = $connection->serverVersion();

        expect($version)->toMatch('/^\d+\.\d+\.\d+\.\d+\.\d+$/')
            ->toBe($this->value($connection, "select version_full from product_component_version where product like 'Oracle%'"));
    });

    it('should be able to show the tracing of its config in v session after the first round trip', function (): void {
        $connection = session(tracing: new Tracing(module: 'billing', action: 'close month', clientIdentifier: 'user-42', clientInfo: 'worker 7'));

        $sid = $this->sid($connection);

        expect(otherSession()->select('select module, action, client_identifier, client_info from v$session where sid = :sid', ['sid' => $sid])->first())->toBe([
            'MODULE' => 'billing',
            'ACTION' => 'close month',
            'CLIENT_IDENTIFIER' => 'user-42',
            'CLIENT_INFO' => 'worker 7',
        ]);
    });

    it('should be able to keep the fetch size of each execute for its own cursor', function (): void {
        $connection = session();
        $small = $this->cursor($connection, 'select level n from dual connect by level <= 25', [], $this->options(fetchSize: 7));
        $small->fetchBatch();
        $this->cursor($connection, 'select level n from dual connect by level <= 25', [], $this->options(fetchSize: 20))->fetchBatch();

        $batch = $small->fetchBatch();

        expect($batch)->toHaveCount(7);
    });
});

describe('call timeouts', function (): void {
    it('should not be able to run a query over the call timeout', function (): void {
        $connection = session(...$this->ownPool());
        $started = microtime(true);

        expect(fn (): mixed => $connection->execute('select count(*) from session_bulk a, session_bulk b', [], $this->options(timeout: 0.5))->cursor()?->fetchBatch())
            ->toThrow(function (TimeoutException $exception) use ($started): void {
                expect($exception->getCode())->toBe(0)
                    ->and($exception->getMessage())->toBe('Call timeout of 500 ms exceeded.')
                    ->and($exception->sql())->toBe('select count(*) from session_bulk a, session_bulk b')
                    ->and(microtime(true) - $started)->toBeLessThan(5);
            });
    });

    it('keeps the session usable after a query over the call timeout', function (): void {
        $connection = session(...$this->ownPool());

        expect(fn (): mixed => $connection->execute('select count(*) from session_bulk a, session_bulk b', [], $this->options(timeout: 0.5))->cursor()?->fetchBatch())
            ->toThrow(TimeoutException::class)
            ->and($this->value($connection, 'select 1 from dual'))->toBe(1);
    });

    it('should not be able to fetch a batch over the call timeout', function (): void {
        $connection = session(...$this->ownPool(), maxConnections: 2);
        $cursor = $this->cursor(
            $connection,
            'select session_slow(level, case when level > 2 then 1 else 0 end) n from dual connect by level <= 4',
            [],
            $this->options(fetchSize: 1, timeout: 0.5),
        );
        $cursor->fetchBatch();
        $cursor->fetchBatch();

        expect(fn (): array => $cursor->fetchBatch())->toThrow(TimeoutException::class);
    });

    it('should be able to read rows whose round trips each stay under the call timeout', function (): void {
        $connection = session();
        $started = microtime(true);

        $rows = $this->rows($connection, 'select session_slow(level, 0.3) n from dual connect by level <= 6', [], $this->options(fetchSize: 1, timeout: 1));

        expect($rows)->toBe([['N' => 1], ['N' => 2], ['N' => 3], ['N' => 4], ['N' => 5], ['N' => 6]])
            ->and(microtime(true) - $started)->toBeGreaterThan(1.5);
    });

    it('breaks the session when the call timeout runs out during a server sleep', function (): void {
        $connection = session(...$this->ownPool());

        expect(fn (): mixed => $connection->execute('begin dbms_session.sleep(3); end;', [], $this->options(timeout: 0.5)))
            ->toThrow(TimeoutException::class, 'Call timeout of 500 ms exceeded')
            ->and(fn (): mixed => $connection->execute('select 1 from dual', [], $this->options()))
            ->toThrow(ConnectionLostException::class, 'Connection is broken: Call timeout of 500 ms exceeded');
    });
});

describe('killed sessions', function (): void {
    it('should not be able to run a statement, whatever tracing and call timeout it carries', function (): void {
        $connection = session(...$this->ownPool(), maxConnections: 2);
        kill($this->sid($connection));
        $connection->trace(new Tracing(module: 'after the kill'));
        $started = microtime(true);

        expect(fn (): mixed => $connection->execute('select 1 from dual', [], $this->options(timeout: 30)))
            ->toThrow(function (ConnectionLostException $exception) use ($started): void {
                expect(microtime(true) - $started)->toBeLessThan(5);
            });
    });

    it('breaks the session once a statement finds it killed', function (): void {
        $connection = session(...$this->ownPool(), maxConnections: 2);
        kill($this->sid($connection));

        expect(fn (): mixed => $connection->execute('select 1 from dual', [], $this->options()))
            ->toThrow(ConnectionLostException::class)
            ->and(fn () => $connection->trace(new Tracing(module: 'broken')))
            ->toThrow(ConnectionLostException::class, 'Connection is broken: ');
    });
});
