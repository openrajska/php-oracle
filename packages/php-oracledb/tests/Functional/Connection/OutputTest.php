<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Connection\OutputTest;

use Rajska\Oracle\Database\Exceptions\ConnectionLostException;
use Rajska\Oracle\Database\Oracle;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use Throwable;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table output_rows (id number(10) primary key, note varchar2(100))');
});

describe('dbms output', function (): void {
    it('should be able to read every line in order', function (): void {
        $connection = connect();
        $connection->enableOutput();
        $connection->run("begin for i in 1 .. 2500 loop dbms_output.put_line('line ' || i); end loop; end;");

        $lines = $connection->output();

        expect($lines)->toBe(array_map(static fn (int $i): string => "line $i", range(1, 2500)));
    });

    it('reads nothing once every line was read', function (): void {
        $connection = connect();
        $connection->enableOutput();
        $connection->run("begin dbms_output.put_line('read'); end;");
        $connection->output();

        $lines = $connection->output();

        expect($lines)->toBeEmpty();
    });

    it('should be able to read every line unchanged', function (): void {
        $connection = connect();
        $connection->enableOutput();
        $connection->run(<<<'SQL'
            begin
              dbms_output.put_line(rpad('x', 32767, 'x'));
              dbms_output.put_line('');
              dbms_output.put_line('  padded  ');
              dbms_output.put_line('ação €');
              dbms_output.put('in ');
              dbms_output.put('parts');
              dbms_output.new_line;
            end;
            SQL);

        $lines = $connection->output();

        expect($lines)->toBe([str_repeat('x', 32767), '', '  padded  ', 'ação €', 'in parts']);
    });

    it('reads nothing when output was never enabled', function (): void {
        $connection = connect();
        $connection->run("begin dbms_output.put_line('lost'); end;");

        $lines = $connection->output();

        expect($lines)->toBeEmpty();
    });

    it('reads nothing once output is disabled', function (): void {
        $connection = connect();
        $connection->enableOutput();
        $connection->run("begin dbms_output.put_line('unread'); end;");
        $connection->disableOutput();
        $connection->run("begin dbms_output.put_line('lost'); end;");

        $lines = $connection->output();

        expect($lines)->toBeEmpty();
    });

    it('should be able to read output enabled through raw sql', function (): void {
        $connection = connect();
        $connection->run("begin dbms_output.enable(null); dbms_output.put_line('raw'); end;");

        $lines = $connection->output();

        expect($lines)->toBe(['raw']);
    });

    it('starts from an empty buffer when output is enabled', function (): void {
        $connection = connect();
        $connection->run("begin dbms_output.enable(null); dbms_output.put_line('before'); end;");

        $connection->enableOutput();

        expect($connection->output())->toBeEmpty();
    });

    it('never commits an open transaction', function (string $method): void {
        schema()->run("insert into output_rows (id, note) values (1, 'committed')");
        $connection = connect();
        $connection->begin();
        $connection->run("update output_rows set note = 'uncommitted' where id = 1");

        $connection->$method();

        expect(otherSession()->select('select note from output_rows where id = 1')->value())->toBe('committed')
            ->and(locked('output_rows', 1))->toBeTrue();
    })->with(['enableOutput', 'output', 'disableOutput']);
});

describe('releasing the session', function (): void {
    it('gives the next user none of the unread output when the connection closes', function (): void {
        $first = connect(standalone: false, maxConnections: 1, connectTimeout: 30.062);
        $session = $first->select("select sys_context('userenv', 'sessionid') from dual")->value();
        $first->enableOutput();
        $first->run("begin dbms_output.put_line('secret of A'); end;");

        $first->close();

        $second = connect(standalone: false, maxConnections: 1, connectTimeout: 30.062);
        expect($second->select("select sys_context('userenv', 'sessionid') from dual")->value())->toBe($session, "B has A's Session.")
            ->and($second->output())->toBeEmpty();
    });

    it('gives the next user none of the unread output when the connection is dropped', function (): void {
        $first = Oracle::connect($this->config(standalone: false, maxConnections: 1, connectTimeout: 30.062));
        $session = $first->select("select sys_context('userenv', 'sessionid') from dual")->value();
        $first->enableOutput();
        $first->run("begin dbms_output.put_line('secret of A'); end;");

        unset($first);

        $second = connect(standalone: false, maxConnections: 1, connectTimeout: 30.062);
        expect($second->select("select sys_context('userenv', 'sessionid') from dual")->value())->toBe($session, "B has A's Session.")
            ->and($second->output())->toBeEmpty();
    });

    it('gives the next user none of the unread output when the connection is dropped before its cursor', function (): void {
        $first = Oracle::connect($this->config(standalone: false, maxConnections: 1, connectTimeout: 30.062));
        $session = $first->select("select sys_context('userenv', 'sessionid') from dual")->value();
        $cursor = $first->select('select level n from dual connect by level <= 3', [], new Options(fetchSize: 1));
        $cursor->getIterator()->current();
        $first->enableOutput();
        $first->run("begin dbms_output.put_line('secret of A'); end;");

        unset($first, $cursor);

        $second = connect(standalone: false, maxConnections: 1, connectTimeout: 30.062);
        expect($second->select("select sys_context('userenv', 'sessionid') from dual")->value())->toBe($session, "B has A's Session.")
            ->and($second->output())->toBeEmpty();
    });

    it('keeps the cursor readable when its connection with output on is dropped', function (): void {
        $connection = Oracle::connect($this->config(standalone: false, maxConnections: 1, connectTimeout: 30.062));
        $cursor = $connection->select('select level n from dual connect by level <= 3', [], new Options(fetchSize: 1));
        $cursor->getIterator()->current();
        $connection->enableOutput();
        unset($connection);

        $rest = $cursor->all();

        expect($rest)->toBe([['N' => 2], ['N' => 3]]);
    });

    it('leaves output enabled through raw sql with the session', function (): void {
        $first = connect(standalone: false, maxConnections: 1, connectTimeout: 30.062);
        $first->run("begin dbms_output.disable; dbms_output.enable(null); dbms_output.put_line('left by A'); end;");

        $first->close();

        expect(connect(standalone: false, maxConnections: 1, connectTimeout: 30.062)->output())->toBe(['left by A']);
    });

    it('rolls the open transaction back when the connection closes', function (): void {
        schema()->run("insert into output_rows (id, note) values (1, 'committed')");
        $connection = connect(standalone: false);
        $connection->begin();
        $connection->run("update output_rows set note = 'uncommitted' where id = 1");
        $connection->enableOutput();

        $connection->close();

        expect(otherSession()->select('select note from output_rows where id = 1')->value())->toBe('committed')
            ->and(locked('output_rows', 1))->toBeFalse();
    });

    it('rolls the open transaction back when the connection is dropped', function (): void {
        schema()->run("insert into output_rows (id, note) values (1, 'committed')");
        $connection = Oracle::connect($this->config());
        $connection->begin();
        $connection->run("update output_rows set note = 'uncommitted' where id = 1");
        $connection->enableOutput();

        unset($connection);

        expect(otherSession()->select('select note from output_rows where id = 1')->value())->toBe('committed')
            ->and(locked('output_rows', 1))->toBeFalse();
    });
});

describe('killed sessions', function (): void {
    it('should not be able to read output', function (): void {
        $connection = connect();
        $connection->enableOutput();
        kill($this->sid($connection));

        expect(fn (): array => $connection->output())->toThrow(ConnectionLostException::class);
    });

    it('should be able to close a connection with output on', function (): void {
        $connection = connect();
        $connection->enableOutput();
        kill($this->sid($connection));

        expect(fn () => $connection->close())->not->toThrow(Throwable::class);
    });

    it('should be able to drop a connection with output on', function (): void {
        $connection = Oracle::connect($this->config(standalone: true));
        $connection->enableOutput();
        kill($this->sid($connection));

        expect(function () use (&$connection): void {
            $connection = null;
        })->not->toThrow(Throwable::class);
    });
});
