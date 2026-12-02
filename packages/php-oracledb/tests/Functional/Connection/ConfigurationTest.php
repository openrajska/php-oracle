<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Connection\ConfigurationTest;

use Rajska\Oracle\Database\ConnectionConfig;
use Rajska\Oracle\Database\Exceptions\ConfigurationException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

/**
 * @return iterable<string, array{string, float|int}>
 */
dataset('invalidOptions', function () {
    yield 'fetchSize 0' => ['fetchSize', 0];
    yield 'fetchSize -1' => ['fetchSize', -1];
    yield 'fetchSize 100001' => ['fetchSize', 100_001];
    yield 'timeout 0' => ['timeout', 0];
    yield 'timeout -0.5' => ['timeout', -0.5];
    yield 'timeout NAN' => ['timeout', NAN];
    yield 'timeout INF' => ['timeout', INF];
});

/**
 * @return iterable<string, array{string, float|int}>
 */
dataset('invalidConfigs', function () {
    yield 'fetchSize 0' => ['fetchSize', 0];
    yield 'fetchSize -1' => ['fetchSize', -1];
    yield 'fetchSize 100001' => ['fetchSize', 100_001];
    yield 'callTimeout 0' => ['callTimeout', 0];
    yield 'callTimeout INF' => ['callTimeout', INF];
    yield 'connectTimeout 0' => ['connectTimeout', 0];
    yield 'connectTimeout -1' => ['connectTimeout', -1];
    yield 'acquireTimeout 0' => ['acquireTimeout', 0];
    yield 'acquireTimeout NAN' => ['acquireTimeout', NAN];
    yield 'maxConnections 0' => ['maxConnections', 0];
    yield 'maxConnections -1' => ['maxConnections', -1];
    yield 'statementCacheSize -1' => ['statementCacheSize', -1];
});

describe('the ping interval', function (): void {
    it('should be able to leave the ping interval at 60 seconds', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p');

        expect($config->pingInterval)->toBe(60);
    });

    it('should be able to set the ping interval in seconds', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', pingInterval: 0.5);

        expect($config->pingInterval)->toBe(0.5);
    });

    it('should not be able to set a ping interval that is not a positive number of seconds', function (float | int $seconds, string $message): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', pingInterval: $seconds))
            ->toThrow(ConfigurationException::class, $message);
    })->with([
        'zero' => [0, 'ConnectionConfig: pingInterval must be a positive number of seconds, got 0.'],
        'a negative' => [-1, 'ConnectionConfig: pingInterval must be a positive number of seconds, got -1.'],
        'not a number' => [NAN, 'ConnectionConfig: pingInterval must be a positive number of seconds, got NAN.'],
        'infinity' => [INF, 'ConnectionConfig: pingInterval must be a positive number of seconds, got INF.'],
    ]);
});

describe('validation', function (): void {
    it('rejects an invalid execute option with usage exception', function (string $field, float | int $value): void {
        // @phpstan-ignore argument.type (the named field goes through as given)
        $build = fn (): Options => new Options(...[$field => $value]);

        expect($build)->toThrow(UsageException::class, $field);
    })->with('invalidOptions');

    it('rejects an invalid connection config value with configuration exception', function (string $field, float | int $value): void {
        // @phpstan-ignore argument.type (the named field goes through as given)
        $build = fn (): ConnectionConfig => new ConnectionConfig(...['dsn' => 'localhost/FREEPDB1', 'user' => 'u', 'password' => 'p', $field => $value]);

        expect($build)->toThrow(ConfigurationException::class, $field);
    })->with('invalidConfigs');

    it('accepts the smallest valid values', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', connectTimeout: 0.5, maxConnections: 1, acquireTimeout: 2, statementCacheSize: 0, callTimeout: 1.5, fetchSize: 1);

        $options = new Options(fetchSize: 1, timeout: 0.25);

        expect([$config->connectTimeout, $config->maxConnections, $config->acquireTimeout, $config->statementCacheSize, $config->callTimeout, $config->fetchSize])->toBe([0.5, 1, 2, 0, 1.5, 1])
            ->and([$options->fetchSize, $options->timeout])->toBe([1, 0.25]);
    });

    it('accepts the largest fetch size', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', fetchSize: 100_000);

        $options = new Options(fetchSize: 100_000);

        expect([$config->fetchSize, $options->fetchSize])->toBe([100_000, 100_000]);
    });

    it('validates a connection config without the extension', function (): void {
        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';
        $code = <<<'PHP'
            require $argv[1];
            $fields = ['dsn' => 'localhost/FREEPDB1', 'user' => 'u', 'password' => 'p'];
            $messages = [];
            foreach ([['maxConnections' => 0], ['statementCacheSize' => -1], ['connectTimeout' => 0]] as $invalid) {
                try {
                    new Rajska\Oracle\Database\ConnectionConfig(...$fields, ...$invalid);
                    $messages[] = 'accepted';
                } catch (Rajska\Oracle\Database\Exceptions\ConfigurationException $e) {
                    $messages[] = $e->getMessage();
                }
            }
            echo json_encode(['loaded' => extension_loaded('oracledb'), 'messages' => $messages]);
            PHP;

        $process = proc_open([\PHP_BINARY, '-n', '-r', $code, '--', $autoload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        assert(\is_resource($process));
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        expect(proc_close($process))->toBe(0, $output . $errors);
        /** @var array{loaded: bool, messages: list<string>} $result */
        $result = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        expect($result['loaded'])->toBeFalse()
            ->and($result['messages'])->toBe([
                'ConnectionConfig: maxConnections must be at least 1, got 0.',
                'ConnectionConfig: statementCacheSize must be 0 (no Statement cache) or more, got -1.',
                'ConnectionConfig: connectTimeout must be a positive number of seconds, got 0.',
            ]);
    });
});
