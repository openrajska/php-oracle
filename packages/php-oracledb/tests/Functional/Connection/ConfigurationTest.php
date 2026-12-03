<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Connection\ConfigurationTest;

use Rajska\Oracle\Database\ConnectionConfig;
use Rajska\Oracle\Database\Exceptions\ConfigurationException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

describe('the connection config', function (): void {
    it('should be able to leave the ping interval at 60 seconds', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p');

        expect($config->pingInterval)->toBe(60);
    });

    it('should be able to set the ping interval in seconds', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', pingInterval: 0.5);

        expect($config->pingInterval)->toBe(0.5);
    });

    it('should be able to set the smallest valid values', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', connectTimeout: 0.5, maxConnections: 1, acquireTimeout: 2, statementCacheSize: 0, callTimeout: 1.5, fetchSize: 1);

        expect($config)->toMatchObject(['connectTimeout' => 0.5, 'maxConnections' => 1, 'acquireTimeout' => 2, 'statementCacheSize' => 0, 'callTimeout' => 1.5, 'fetchSize' => 1]);
    });

    it('should be able to set the largest fetch size', function (): void {
        $config = new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', fetchSize: 100_000);

        expect($config->fetchSize)->toBe(100_000);
    });

    it('should not be able to set a ping interval that is not a positive number of seconds', function (float | int $seconds, string $message): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', pingInterval: $seconds))
            ->toThrow(ConfigurationException::class, $message);
    })->with([
        [0, 'ConnectionConfig: pingInterval must be a positive number of seconds, got 0.'],
        [-1, 'ConnectionConfig: pingInterval must be a positive number of seconds, got -1.'],
        [NAN, 'ConnectionConfig: pingInterval must be a positive number of seconds, got NAN.'],
        [INF, 'ConnectionConfig: pingInterval must be a positive number of seconds, got INF.'],
    ]);

    it('should not be able to set a connect timeout that is not a positive number of seconds', function (float | int $seconds, string $message): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', connectTimeout: $seconds))
            ->toThrow(ConfigurationException::class, $message);
    })->with([
        [0, 'ConnectionConfig: connectTimeout must be a positive number of seconds, got 0.'],
        [-1, 'ConnectionConfig: connectTimeout must be a positive number of seconds, got -1.'],
    ]);

    it('should not be able to set an acquire timeout that is not a positive number of seconds', function (float | int $seconds, string $message): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', acquireTimeout: $seconds))
            ->toThrow(ConfigurationException::class, $message);
    })->with([
        [0, 'ConnectionConfig: acquireTimeout must be a positive number of seconds, got 0.'],
        [NAN, 'ConnectionConfig: acquireTimeout must be a positive number of seconds, got NAN.'],
    ]);

    it('should not be able to set a call timeout that is not a positive number of seconds', function (float | int $seconds, string $message): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', callTimeout: $seconds))
            ->toThrow(ConfigurationException::class, $message);
    })->with([
        [0, 'ConnectionConfig: callTimeout must be a positive number of seconds or null, got 0.'],
        [INF, 'ConnectionConfig: callTimeout must be a positive number of seconds or null, got INF.'],
    ]);

    it('should not be able to set a fetch size outside 1 to 100000', function (int $size, string $message): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', fetchSize: $size))
            ->toThrow(ConfigurationException::class, $message);
    })->with([
        [0, 'ConnectionConfig: fetchSize must be between 1 and 100000, got 0.'],
        [-1, 'ConnectionConfig: fetchSize must be between 1 and 100000, got -1.'],
        [100_001, 'ConnectionConfig: fetchSize must be between 1 and 100000, got 100001.'],
    ]);

    it('should not be able to set fewer than one connection', function (int $connections, string $message): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', maxConnections: $connections))
            ->toThrow(ConfigurationException::class, $message);
    })->with([
        [0, 'ConnectionConfig: maxConnections must be at least 1, got 0.'],
        [-1, 'ConnectionConfig: maxConnections must be at least 1, got -1.'],
    ]);

    it('should not be able to set a negative statement cache size', function (): void {
        expect(fn (): ConnectionConfig => new ConnectionConfig('localhost/FREEPDB1', 'u', 'p', statementCacheSize: -1))
            ->toThrow(ConfigurationException::class, 'ConnectionConfig: statementCacheSize must be 0 (no Statement cache) or more, got -1.');
    });
});

describe('statement options', function (): void {
    it('should be able to set the smallest valid values', function (): void {
        $options = new Options(fetchSize: 1, timeout: 0.25);

        expect($options)->toMatchObject(['fetchSize' => 1, 'timeout' => 0.25]);
    });

    it('should be able to set the largest fetch size', function (): void {
        $options = new Options(fetchSize: 100_000);

        expect($options->fetchSize)->toBe(100_000);
    });

    it('should not be able to set a fetch size outside 1 to 100000', function (int $size, string $message): void {
        expect(fn (): Options => new Options(fetchSize: $size))->toThrow(UsageException::class, $message);
    })->with([
        [0, 'Options: fetchSize must be between 1 and 100000, got 0.'],
        [-1, 'Options: fetchSize must be between 1 and 100000, got -1.'],
        [100_001, 'Options: fetchSize must be between 1 and 100000, got 100001.'],
    ]);

    it('should not be able to set a timeout that is not a positive number of seconds', function (float | int $seconds, string $message): void {
        expect(fn (): Options => new Options(timeout: $seconds))->toThrow(UsageException::class, $message);
    })->with([
        [0, 'Options: timeout must be a positive number of seconds or null, got 0.'],
        [-0.5, 'Options: timeout must be a positive number of seconds or null, got -0.5.'],
        [NAN, 'Options: timeout must be a positive number of seconds or null, got NAN.'],
        [INF, 'Options: timeout must be a positive number of seconds or null, got INF.'],
    ]);
});
