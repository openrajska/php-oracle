<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Connection\TransactionTest;

use DomainException;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Exceptions\ConnectionException;
use Rajska\Oracle\Database\Exceptions\ConnectionLostException;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Oracle;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use RuntimeException;
use Throwable;
use TypeError;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run(<<<'SQL'
        create table tx_rows (
            id number(10) primary key,
            qty number(10) default 0 check (qty >= 0) deferrable initially deferred,
            note varchar2(100)
        )
        SQL);
    schema()->run(<<<'SQL'
        create procedure add_tx_row(p_id number) is
        begin
            insert into tx_rows (id) values (p_id);
        end;
        SQL);
    schema()->run(<<<'SQL'
        create function add_tx_row_count(p_id number) return number is
            l_count number;
        begin
            insert into tx_rows (id) values (p_id);
            select count(*) into l_count from tx_rows;
            return l_count;
        end;
        SQL);
});

describe('autocommit', function (): void {
    it('commits each statement at once', function (string $sql): void {
        connect()->run($sql);

        expect('tx_rows')->toHaveRowCount(1);
    })->with(['insert into tx_rows (id) values (1)', 'begin add_tx_row(1); end;']);

    it('commits a procedure at once', function (): void {
        connect()->procedure('add_tx_row', ['p_id' => 1]);

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('commits a function at once', function (): void {
        connect()->function('add_tx_row_count', ['p_id' => 1])->number();

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('keeps no lock after a select for update', function (): void {
        schema()->run('insert into tx_rows (id) values (1)');

        connect()->select('select id from tx_rows where id = 1 for update')->all();

        expect(locked('tx_rows', 1))->toBeFalse();
    });

    it('goes back to autocommit after a commit', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->commit();

        $connection->run('insert into tx_rows (id) values (1)');

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('goes back to autocommit after a rollback', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->rollback();

        $connection->run('insert into tx_rows (id) values (1)');

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('goes back to autocommit after a transaction in a closure', function (): void {
        $connection = connect();
        $connection->transaction(static fn (): null => null);

        $connection->run('insert into tx_rows (id) values (1)');

        expect('tx_rows')->toHaveRowCount(1);
    });
});

describe('begin, commit and rollback', function (): void {
    it('keeps each statement inside the transaction', function (string $sql): void {
        $connection = connect();
        $connection->begin();

        $connection->run($sql);

        expect('tx_rows')->toHaveRowCount(0);
    })->with(['insert into tx_rows (id) values (1)', 'begin add_tx_row(1); end;']);

    it('keeps a procedure inside the transaction', function (): void {
        $connection = connect();
        $connection->begin();

        $connection->procedure('add_tx_row', ['p_id' => 1]);

        expect('tx_rows')->toHaveRowCount(0);
    });

    it('keeps a function inside the transaction', function (): void {
        $connection = connect();
        $connection->begin();

        $connection->function('add_tx_row_count', ['p_id' => 1])->number();

        expect('tx_rows')->toHaveRowCount(0);
    });

    it('shows the work to other sessions once it commits', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->run('insert into tx_rows (id) values (1)');

        $connection->commit();

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('undoes the work when it rolls back', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->run('insert into tx_rows (id) values (1)');
        $connection->procedure('add_tx_row', ['p_id' => 2]);

        $connection->rollback();

        expect($connection->select('select count(*) from tx_rows')->value())->toBe(0);
    });

    it('keeps the lock of a select for update', function (): void {
        schema()->run('insert into tx_rows (id) values (1)');
        $connection = connect();
        $connection->begin();

        $connection->select('select id from tx_rows where id = 1 for update')->all();

        expect(locked('tx_rows', 1))->toBeTrue();
    });

    it('runs a function in the transaction open when its result is read', function (): void {
        $connection = connect();
        $pending = $connection->function('add_tx_row_count', ['p_id' => 1]);
        $connection->begin();

        $pending->number();

        expect('tx_rows')->toHaveRowCount(0);
    });

    it('undoes only the work after a savepoint', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->run('insert into tx_rows (id) values (1)');
        $connection->run('savepoint before_two');
        $connection->run('insert into tx_rows (id) values (2)');
        $connection->run('rollback to savepoint before_two');

        $connection->commit();

        expect(otherSession()->select('select id from tx_rows')->all())->toBe([['ID' => 1]]);
    });

    it('reports a session lost in a transaction as lost, not as a failure to connect', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->run('insert into tx_rows (id) values (1)');
        kill($this->sid($connection));

        expect(fn (): Execution => $connection->run('insert into tx_rows (id) values (2)'))->toThrow(function (ConnectionLostException $lost): void {
            expect($lost)->not->toBeInstanceOf(ConnectionException::class);
        });
    });
});

describe('misusing a transaction', function (): void {
    it('should not be able to commit outside a transaction', function (): void {
        expect(fn () => connect()->commit())
            ->toThrow(UsageException::class, 'There is no transaction to commit: call begin() first. Outside a transaction, every statement commits on its own.');
    });

    it('should not be able to roll back outside a transaction', function (): void {
        expect(fn () => connect()->rollback())
            ->toThrow(UsageException::class, 'There is no transaction to roll back: call begin() first. Outside a transaction, every statement commits on its own.');
    });

    it('should not be able to begin inside a transaction', function (): void {
        $connection = connect();
        $connection->begin();

        expect(fn () => $connection->begin())
            ->toThrow(UsageException::class, "Transactions do not nest, and one is already open. Use run('SAVEPOINT name') for a savepoint.");
    });

    it('should not be able to run a transaction in a closure inside a transaction', function (): void {
        $connection = connect();
        $connection->begin();

        expect(fn (): mixed => $connection->transaction(static fn (): null => null))
            ->toThrow(UsageException::class, "Transactions do not nest, and one is already open. Use run('SAVEPOINT name') for a savepoint.");
    });

    it('should not be able to begin inside a transaction in a closure', function (): void {
        expect(fn () => connect()->transaction(static fn (Connection $connection) => $connection->begin()))
            ->toThrow(UsageException::class, "Transactions do not nest, and one is already open. Use run('SAVEPOINT name') for a savepoint.");
    });

    it('should not be able to run a transaction in a closure inside another', function (): void {
        expect(fn (): mixed => connect()->transaction(static fn (Connection $connection): mixed => $connection->transaction(static fn (): null => null)))
            ->toThrow(UsageException::class, "Transactions do not nest, and one is already open. Use run('SAVEPOINT name') for a savepoint.");
    });

    it('should not be able to end a transaction in a closure from inside it', function (string $end, string $message): void {
        expect(fn (): mixed => connect()->transaction(static fn (Connection $connection): mixed => $connection->$end()))
            ->toThrow(UsageException::class, $message);
    })->with([
        ['commit', 'commit() inside transaction(): the transaction commits when the closure returns and rolls back when it throws.'],
        ['rollback', 'rollback() inside transaction(): the transaction commits when the closure returns and rolls back when it throws.'],
    ]);

    it('leaves the connection in autocommit after a misused commit', function (): void {
        $connection = connect();
        expect(fn () => $connection->commit())->toThrow(UsageException::class);

        $connection->run('insert into tx_rows (id) values (1)');

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('leaves the transaction open after a misused begin', function (): void {
        $connection = connect();
        $connection->begin();

        expect(fn () => $connection->begin())->toThrow(UsageException::class);

        $connection->run('insert into tx_rows (id) values (1)');

        expect('tx_rows')->toHaveRowCount(0);
    });
});

describe('transactions in a closure', function (): void {
    it('should be able to give back the value the closure returns', function (): void {
        $result = connect()->transaction(static fn (): string => 'done');

        expect($result)->toBe('done');
    });

    it('commits when the closure returns', function (): void {
        connect()->transaction(static function (Connection $connection): void {
            $connection->run('insert into tx_rows (id) values (1)');
        });

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('keeps the work from other sessions while the closure runs', function (): void {
        $inside = null;

        connect()->transaction(static function (Connection $connection) use (&$inside): void {
            $connection->run('insert into tx_rows (id) values (1)');
            $inside = otherSession()->select('select count(*) from tx_rows')->value();
        });

        expect($inside)->toBe(0);
    });

    it('rethrows whatever the closure throws', function (Throwable $thrown): void {
        expect(fn (): mixed => connect()->transaction(static fn (): never => throw $thrown))->toThrow($thrown)
            ->and($thrown->getPrevious())->toBeNull();
    })->with([new DomainException('the closure failed'), new TypeError('the closure failed')]);

    it('rolls back when the closure throws', function (): void {
        $connection = connect();

        expect(fn (): mixed => $connection->transaction(static function (Connection $connection): never {
            $connection->run('insert into tx_rows (id) values (1)');

            throw new DomainException('the closure failed');
        }))->toThrow(DomainException::class)
            ->and($connection->select('select count(*) from tx_rows')->value())->toBe(0);
    });

    it('chains a failed rollback as previous of the rethrown exception', function (): void {
        $connection = connect();
        $thrown = new DomainException('the closure failed');

        expect(fn (): mixed => $connection->transaction(function (Connection $connection) use ($thrown): never {
            $connection->run('insert into tx_rows (id) values (1)');
            kill($this->sid($connection));

            throw $thrown;
        }))->toThrow(function (DomainException $caught) use ($thrown): void {
            expect($caught)->toBe($thrown)
                ->and($caught->getPrevious())->toBeInstanceOf(ConnectionLostException::class);
        })
            ->and('tx_rows')->toHaveRowCount(0);
    });

    it('chains a failed rollback at the end of an existing previous chain', function (): void {
        $connection = connect();
        $cause = new RuntimeException('the cause');
        $thrown = new DomainException('the closure failed', 0, $cause);

        expect(fn (): mixed => $connection->transaction(function (Connection $connection) use ($thrown): never {
            $connection->run('insert into tx_rows (id) values (1)');
            kill($this->sid($connection));

            throw $thrown;
        }))->toThrow(function (DomainException $caught) use ($thrown, $cause): void {
            expect($caught)->toBe($thrown)
                ->and($caught->getPrevious())->toBe($cause)
                ->and($cause->getPrevious())->toBeInstanceOf(ConnectionLostException::class);
        });
    });

    it('rethrows with nothing chained when the closure closes the connection', function (): void {
        $thrown = new DomainException('the closure failed');

        expect(fn (): mixed => connect()->transaction(static function (Connection $connection) use ($thrown): never {
            $connection->run('insert into tx_rows (id) values (1)');
            $connection->close();

            throw $thrown;
        }))->toThrow(function (DomainException $caught) use ($thrown): void {
            expect($caught)->toBe($thrown)
                ->and($caught->getPrevious())->toBeNull();
        })
            ->and('tx_rows')->toHaveRowCount(0);
    });
});

describe('refused commits', function (): void {
    it('should not be able to commit a transaction the server refuses', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->run('insert into tx_rows (id) values (1)');
        $connection->run('insert into tx_rows (id, qty) values (2, -1)');

        expect(fn () => $connection->commit())->toThrow(function (QueryException $queryException): void {
            expect($queryException->getCode())->toBe(2091);
        })
            ->and('tx_rows')->toHaveRowCount(0);
    });

    it('should not be able to commit a transaction in a closure the server refuses', function (): void {
        expect(fn () => connect()->transaction(static function (Connection $connection): void {
            $connection->run('insert into tx_rows (id) values (1)');
            $connection->run('insert into tx_rows (id, qty) values (2, -1)');
        }))->toThrow(function (QueryException $queryException): void {
            expect($queryException->getCode())->toBe(2091);
        })
            ->and('tx_rows')->toHaveRowCount(0);
    });

    it('goes back to autocommit after a refused commit', function (): void {
        $connection = connect();
        $connection->begin();
        $connection->run('insert into tx_rows (id, qty) values (2, -1)');

        expect(fn () => $connection->commit())->toThrow(QueryException::class);

        $connection->run('insert into tx_rows (id) values (3)');

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('goes back to autocommit after a refused commit of a transaction in a closure', function (): void {
        $connection = connect();
        expect(fn () => $connection->transaction(static function (Connection $connection): void {
            $connection->run('insert into tx_rows (id, qty) values (2, -1)');
        }))->toThrow(QueryException::class);

        $connection->run('insert into tx_rows (id) values (3)');

        expect('tx_rows')->toHaveRowCount(1);
    });
});

describe('closing the connection', function (): void {
    it('rolls back an open transaction', function (): void {
        schema()->run("insert into tx_rows (id, note) values (1, 'committed')");
        $connection = connect(standalone: false);
        $connection->begin();
        $connection->run("update tx_rows set note = 'changed' where id = 1");

        $connection->close();

        expect(locked('tx_rows', 1))->toBeFalse()
            ->and(otherSession()->select('select note from tx_rows')->value())->toBe('committed');
    });

    it('rolls back an open transaction when the connection is dropped', function (): void {
        schema()->run("insert into tx_rows (id, note) values (1, 'committed')");
        $connection = Oracle::connect($this->config());
        $connection->begin();
        $connection->run("update tx_rows set note = 'changed' where id = 1");

        unset($connection);

        expect(locked('tx_rows', 1))->toBeFalse()
            ->and(otherSession()->select('select note from tx_rows')->value())->toBe('committed');
    });
});
