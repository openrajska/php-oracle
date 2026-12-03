<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Connection\SessionTest;

use Rajska\Oracle\Database\Exceptions\TimeoutException;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use Rajska\Oracle\Database\Tracing;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table session_rows (id number(10) primary key)');
    schema()->run('insert into session_rows (id) select level from dual connect by level <= 10000');
    schema()->run(<<<'SQL'
        create procedure session_sleep(p_seconds number) is
        begin
            dbms_session.sleep(p_seconds);
        end;
        SQL);
});

describe('session settings', function (): void {
    it('replaces the whole tracing the session reports', function (): void {
        $connection = connect(tracing: new Tracing(module: 'billing', action: 'close month'));

        $connection->trace(new Tracing(module: 'reports', clientIdentifier: 'user-42'));

        expect($connection->select(<<<'SQL'
            select sys_context('userenv', 'module') module,
                   sys_context('userenv', 'action') action,
                   sys_context('userenv', 'client_identifier') client_identifier
              from dual
            SQL)->first())->toBe(['MODULE' => 'reports', 'ACTION' => null, 'CLIENT_IDENTIFIER' => 'user-42']);
    });

    it('lets an execution override the config call timeout', function (): void {
        $connection = connect(callTimeout: 0.5);

        expect(fn (): Execution => $connection->run('begin session_sleep(1); end;', [], new Options(timeout: 5)))
            ->not->toThrow(TimeoutException::class);
    });

    it('applies the config call timeout again after an execution overrode it', function (): void {
        $connection = connect(callTimeout: 0.5);
        $connection->run('begin session_sleep(1); end;', [], new Options(timeout: 5));

        expect(fn (): mixed => $connection->select('select count(*) from session_rows a, session_rows b')->value())
            ->toThrow(TimeoutException::class);
    });

    it('uses the call timeout of its own config on a new acquire', function (): void {
        $first = connect(standalone: false, maxConnections: 1, connectTimeout: 30.061, callTimeout: 5);
        $first->run('begin session_sleep(1); end;');
        $first->close();

        expect(fn (): mixed => connect(standalone: false, maxConnections: 1, connectTimeout: 30.061, callTimeout: 0.5)->select('select count(*) from session_rows a, session_rows b')->value())
            ->toThrow(TimeoutException::class);
    });
});
