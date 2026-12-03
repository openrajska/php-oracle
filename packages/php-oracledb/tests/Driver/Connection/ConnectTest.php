<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Connection\ConnectTest;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\Driver\ExtensionManager;
use Rajska\Oracle\Database\Exceptions\ConfigurationException;
use Rajska\Oracle\Database\Exceptions\ConnectionException;
use Rajska\Oracle\Database\Exceptions\UniqueViolationException;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use ReflectionClass;
use RuntimeException;
use WeakMap;

uses(TestCase::class);

beforeEach(function (): void {
    $this->tnsAdmin = getenv('TNS_ADMIN');
    $this->directories = [];
});

afterEach(function (): void {
    putenv($this->tnsAdmin === false ? 'TNS_ADMIN' : "TNS_ADMIN=$this->tnsAdmin");

    /** @var list<string> $directories */
    $directories = $this->directories;
    foreach ($directories as $directory) {
        foreach (glob("$directory/*") ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});

dataset('pooled or standalone', ['pooled' => [false], 'standalone' => [true]]);

describe('connecting', function (): void {
    beforeEach(function (): void {
        schema()->run('create table drcp_rows (id number(10) primary key, code varchar2(10))');
    });

    it('should be able to connect through an easy connect string', function (): void {
        $connection = session(dsn: $this->config()->dsn);

        expect($this->value($connection, 'select 1 from dual'))->toBe(1);
    });

    it('should be able to connect through a descriptor', function (): void {
        $dsn = descriptor($this->config()->dsn);

        $connection = session(dsn: $dsn);

        expect($this->value($connection, 'select 1 from dual'))->toBe(1);
    });

    it('should be able to connect through a tns alias from the config dir', function (): void {
        $configDir = tnsnames(['rajska_test' => descriptor($this->config()->dsn)]);

        $connection = session(dsn: 'rajska_test', configDir: $configDir);

        expect($this->value($connection, 'select 1 from dual'))->toBe(1);
    });

    it('should be able to connect through a tns alias from tns admin', function (): void {
        putenv('TNS_ADMIN=' . tnsnames(['other, RAJSKA_TEST' => $this->config()->dsn]));

        $connection = session(dsn: 'rajska_test');

        expect($this->value($connection, 'select 1 from dual'))->toBe(1);
    });

    it('gives up within the connect timeout on an unroutable host', function (bool $standalone): void {
        $started = microtime(true);

        expect(fn (): Session => session(dsn: '192.0.2.1:1521/FREEPDB1', connectTimeout: 1.5, standalone: $standalone))
            ->toThrow(function (ConnectionException $exception) use ($started): void {
                expect($exception->getCode())->toBe(12170)
                    ->and($exception->getMessage())->toContain('connectTimeout of 1500 ms')
                    ->and(microtime(true) - $started)->toBeGreaterThanOrEqual(1.4)->toBeLessThan(4.0);
            });
    })->with('pooled or standalone');

    it('gives up within the connect timeout on a listener that never answers', function (bool $standalone): void {
        $listener = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No local listener.');
        $dsn = stream_socket_get_name($listener, false) . '/FREEPDB1';
        $started = microtime(true);

        expect(fn (): Session => session(dsn: $dsn, connectTimeout: 1.5, standalone: $standalone))
            ->toThrow(function (ConnectionException $exception) use ($started): void {
                expect($exception->getCode())->toBe(12170)
                    ->and($exception->getMessage())->toContain('connectTimeout of 1500 ms')
                    ->and(microtime(true) - $started)->toBeGreaterThanOrEqual(1.4)->toBeLessThan(4.0);
            });
    })->with('pooled or standalone');

    it('should be able to connect as the proxy client', function (bool $standalone): void {
        $user = strtoupper($this->config()->user);

        $connection = session(proxyUser: "{$user}_CLIENT", standalone: $standalone, connectTimeout: $this->ownPool()['connectTimeout']);

        expect($this->rows(
            $connection,
            "select sys_context('userenv', 'session_user') as session_user, sys_context('userenv', 'proxy_user') as proxy_user from dual",
        ))->toBe([['SESSION_USER' => "{$user}_CLIENT", 'PROXY_USER' => $user]]);
    })->with('pooled or standalone');

    it('reports a unique violation through drcp with no ora 03301 line and no bound value', function (): void {
        $connection = session(dsn: $this->config()->dsn . ':pooled', connectTimeout: $this->ownPool()['connectTimeout']);
        $connection->execute('insert into drcp_rows (id, code) values (:id, :code)', ['id' => 41, 'code' => 'DRCP41a'], $this->options(autocommit: false));

        expect(fn (): mixed => $connection->execute('insert into drcp_rows (id, code) values (:id, :code)', ['id' => 41, 'code' => 'DRCP41b'], $this->options(autocommit: false)))
            ->toThrow(function (UniqueViolationException $exception): void {
                expect($exception->getMessage())->toStartWith('ORA-00001')
                    ->not->toContain('ORA-03301')
                    ->not->toContain('DRCP41');
            });
    });
});

describe('connect strings', function (): void {
    it('should not be able to connect with easy connect plus parameters, before any network io', function (string $parameters, string $instead): void {
        $started = microtime(true);

        expect(fn (): Session => session(dsn: "192.0.2.1:1521/FREEPDB1$parameters"))
            ->toThrow(function (ConfigurationException $exception) use ($started, $instead): void {
                expect($exception->getMessage())->toContain('Easy Connect Plus')->toContain($instead)
                    ->and(microtime(true) - $started)->toBeLessThan(1.0);
            });
    })->with([
        ['?transport_connect_timeout=5', 'connectTimeout'],
        ['?connect_timeout=5', 'connectTimeout'],
        ['?wallet_location=/tmp', 'walletLocation'],
        ['?pool_connection_class=MINE', 'drcpConnectionClass'],
        ['?pool_purity=self', 'no purity setting'],
        ['?ssl_server_dn_match=on', 'host name'],
        ['?expire_time=1', 'ConnectionConfig fields'],
    ]);

    it('should not be able to connect with a descriptor key the backend would ignore, before any network io', function (string $setting, string $key, string $instead): void {
        $started = microtime(true);

        expect(fn (): Session => session(dsn: "(DESCRIPTION=$setting(ADDRESS=(PROTOCOL=TCP)(HOST=192.0.2.1)(PORT=1521))(CONNECT_DATA=(SERVICE_NAME=FREEPDB1)))"))
            ->toThrow(function (ConfigurationException $exception) use ($started, $key, $instead): void {
                expect($exception->getMessage())->toContain("The dsn sets $key")->toContain($instead)
                    ->and(microtime(true) - $started)->toBeLessThan(1.0);
            });
    })->with([
        ['(SECURITY=(WALLET_LOCATION=/tmp))', 'WALLET_LOCATION', 'walletLocation'],
        ['(SECURITY=(ssl_server_dn_match = yes))', 'SSL_SERVER_DN_MATCH', 'host name'],
        ['(SECURITY=(SSL_SERVER_CERT_DN="CN=oracle"))', 'SSL_SERVER_CERT_DN', 'host name'],
        ['(CONNECT_DATA=(POOL_PURITY=SELF))', 'POOL_PURITY', 'no purity setting'],
        ['(TRANSPORT_CONNECT_TIMEOUT=5)', 'TRANSPORT_CONNECT_TIMEOUT', 'connectTimeout'],
    ]);

    it('should not be able to connect through a tns alias from the config dir whose descriptor sets a rejected key, before any network io', function (): void {
        $configDir = tnsnames(['nowhere_timeout' => '(DESCRIPTION=(TRANSPORT_CONNECT_TIMEOUT=5)(ADDRESS=(PROTOCOL=TCP)(HOST=192.0.2.1)(PORT=1521))(CONNECT_DATA=(SERVICE_NAME=FREEPDB1)))']);
        $started = microtime(true);

        expect(fn (): Session => session(dsn: 'nowhere_timeout', configDir: $configDir))
            ->toThrow(function (ConfigurationException $exception) use ($started, $configDir): void {
                expect($exception->getMessage())->toContain("The TNS alias 'nowhere_timeout' (in $configDir/tnsnames.ora) sets TRANSPORT_CONNECT_TIMEOUT")
                    ->and(microtime(true) - $started)->toBeLessThan(1.0);
            });
    });

    it('should not be able to connect through a tns alias from tns admin whose entry has easy connect plus parameters, before any network io', function (): void {
        putenv('TNS_ADMIN=' . tnsnames(['nowhere_plus' => '192.0.2.1:1521/FREEPDB1?transport_connect_timeout=5']));
        $started = microtime(true);

        expect(fn (): Session => session(dsn: 'NOWHERE_PLUS'))
            ->toThrow(function (ConfigurationException $exception) use ($started): void {
                expect($exception->getMessage())->toContain('Easy Connect Plus')
                    ->and(microtime(true) - $started)->toBeLessThan(1.0);
            });
    });
});

describe('extension versions', function (): void {
    it('should not be able to connect without the extension, saying how to install it', function (): void {
        expect(fn (): Session => new ExtensionManager(false)->connect($this->config()))
            ->toThrow(ConfigurationException::class, 'The oracledb extension is not loaded. Install it with `pie install openrajska/php-oracledb-ext`, then check it is enabled for this SAPI');
    });

    it('should not be able to connect with an extension older than the range, telling you to upgrade the extension', function (string $version): void {
        expect(fn (): Session => new ExtensionManager($version)->connect($this->config()))
            ->toThrow(function (ConfigurationException $exception) use ($version): void {
                expect($exception->getMessage())->toBe(
                    "oracledb {$version} is loaded, but openrajska/php-oracledb needs >= 0.1.0, < 0.2.0. "
                    . 'Upgrade the extension with `pie install openrajska/php-oracledb-ext:^0.1`.',
                );
            });
    })->with(['0.0.9', '0.1.0-beta.1']);

    it('should not be able to connect with an extension newer than the range, telling you to upgrade Core or install a compatible extension', function (string $version): void {
        expect(fn (): Session => new ExtensionManager($version)->connect($this->config()))
            ->toThrow(function (ConfigurationException $exception) use ($version): void {
                expect($exception->getMessage())->toBe(
                    "oracledb {$version} is loaded, but openrajska/php-oracledb needs >= 0.1.0, < 0.2.0. "
                    . 'Upgrade openrajska/php-oracledb to a release that supports it, '
                    . 'or install a compatible extension with `pie install openrajska/php-oracledb-ext:^0.1`.',
                );
            });
    })->with(['0.2.0', '0.2.0-beta.1', '1.0.0']);

    it('should be able to connect with an extension inside the range', function (string $version): void {
        $session = new ExtensionManager($version)->connect($this->config(standalone: true));

        expect($session->serverVersion())->not->toBeEmpty();
    })->with(['0.1.0', '0.1.17']);
});

describe('tls', function (): void {
    it('should be able to connect through a private ca with its pem wallet', function (bool $standalone): void {
        $dsn = variable('ORACLE_TLS_CONNECT_STRING');

        $connection = session(dsn: $dsn, walletLocation: wallet('ca'), standalone: $standalone, connectTimeout: $this->ownPool()['connectTimeout']);

        expect($this->value($connection, "select sys_context('userenv', 'network_protocol') from dual"))->toBe('tcps');
    })->with('pooled or standalone');

    it('should be able to connect over mtls with a plain client key', function (bool $standalone): void {
        $dsn = variable('ORACLE_MTLS_CONNECT_STRING');

        $connection = session(dsn: $dsn, walletLocation: wallet('mtls'), standalone: $standalone, connectTimeout: $this->ownPool()['connectTimeout']);

        expect($this->value($connection, "select sys_context('userenv', 'network_protocol') from dual"))->toBe('tcps');
    })->with('pooled or standalone');

    it('should be able to connect over mtls with an encrypted client key', function (bool $standalone): void {
        $dsn = variable('ORACLE_MTLS_CONNECT_STRING');

        $connection = session(
            dsn: $dsn,
            walletLocation: wallet('mtls-encrypted'),
            walletPassword: 'rajska_wallet1',
            standalone: $standalone,
            connectTimeout: $this->ownPool()['connectTimeout'],
        );

        expect($this->value($connection, "select sys_context('userenv', 'network_protocol') from dual"))->toBe('tcps');
    })->with('pooled or standalone');

    it('should not be able to connect to a server signed by a root it was not given', function (): void {
        $dsn = variable('ORACLE_TLS_CONNECT_STRING');

        expect(fn (): Session => session(dsn: $dsn))->toThrow(ConnectionException::class, 'UnknownIssuer');
    });

    it('should not be able to connect to a host name the certificate does not name', function (): void {
        $dsn = variable('ORACLE_TLS_CONNECT_STRING');
        $host = (string) parse_url($dsn, PHP_URL_HOST);
        $address = gethostbyname($host);
        // The certificate names 127.0.0.1; any other loopback address reaches
        // the same listener on Linux.
        $unnamed = str_replace($host, $address === '127.0.0.1' ? '127.0.0.2' : $address, $dsn);

        expect(fn (): Session => session(dsn: $unnamed, walletLocation: wallet('ca')))->toThrow(ConnectionException::class, 'certificate not valid for name');
    });

    it('should not be able to use a wallet that is not pem, saying how to convert it', function (string $wallet): void {
        $started = microtime(true);

        expect(fn (): Session => session(dsn: 'tcps://192.0.2.1:1521/FREEPDB1', walletLocation: wallet($wallet)))
            ->toThrow(function (ConfigurationException $exception) use ($started): void {
                expect($exception->getMessage())->toContain('has no ewallet.pem')->toContain('openssl pkcs12 -in')->toContain('-out ')
                    ->and(microtime(true) - $started)->toBeLessThan(1.0);
            });
    })->with(['sso', 'p12']);

    it('should not be able to use a wallet location without any wallet', function (): void {
        $started = microtime(true);

        expect(fn (): Session => session(dsn: 'tcps://192.0.2.1:1521/FREEPDB1', walletLocation: __DIR__))
            ->toThrow(function (ConfigurationException $exception) use ($started): void {
                expect($exception->getMessage())->toContain('No ewallet.pem')
                    ->and(microtime(true) - $started)->toBeLessThan(1.0);
            });
    });

    it('should not be able to open a wallet with a wrong password, and shows no secret', function (): void {
        $config = $this->config(
            dsn: variable('ORACLE_MTLS_CONNECT_STRING'),
            walletLocation: wallet('mtls-encrypted'),
            walletPassword: 'Wa11et-zq32secret',
            password: 'Pa55-zq32secret',
            standalone: true,
        );

        expect(fn (): Session => $this->driver()->connect($config))
            ->toThrow(function (ConfigurationException $exception): void {
                expect(strtolower($exception->getMessage()))->toContain('wallet')
                    ->and([$exception->getMessage(), (string) $exception, $exception->getTraceAsString()])->each->not->toContain('zq32secret');
            });
    });
});

describe('secrets', function (): void {
    it('never shows a secret in a dump of the config', function (): void {
        $config = $this->config(password: 'Pa55-zq32secret', walletPassword: 'Wa11et-zq32secret', standalone: true);

        ob_start();
        var_dump($config);
        $dumped = ob_get_clean() . print_r($config, true);

        expect($dumped)->toContain('SensitiveParameterValue')->toContain($config->user)->not->toContain('zq32secret');
    });

    it('never shows a secret when the server refuses the password', function (): void {
        $config = $this->config(password: 'Pa55-zq32secret', walletPassword: 'Wa11et-zq32secret', standalone: true);

        expect(fn (): Session => $this->driver()->connect($config))
            ->toThrow(function (ConnectionException $exception): void {
                expect($exception->getCode())->toBe(1017)
                    ->and([$exception->getMessage(), (string) $exception, $exception->getTraceAsString()])->each->not->toContain('zq32secret');
            });
    });

    it('holds the password of a config while the config lives', function (): void {
        $config = $this->config(password: 'Pa55-held', standalone: true);

        expect(fn (): Session => $this->driver()->connect($config))->toThrow(ConnectionException::class)
            ->and(adapterHolds('Pa55-held'))->toBeTrue();
    });

    it('forgets the password of a config once the config is gone', function (): void {
        expect(fn (): Session => $this->driver()->connect($this->config(password: 'Pa55-forgotten', standalone: true)))->toThrow(ConnectionException::class)
            ->and(adapterHolds('Pa55-forgotten'))->toBeFalse();
    });
});

function adapterHolds(string $secret): bool
{
    $holds = static function (mixed $value) use (&$holds, $secret): bool {
        if ($value === $secret) {
            return true;
        }
        if (\is_array($value) || $value instanceof WeakMap) {
            foreach ($value as $element) {
                if ($holds($element)) {
                    return true;
                }
            }
        }

        return false;
    };

    return $holds(new ReflectionClass(ExtensionManager::class)->getStaticProperties());
}

/**
 * A new directory holding a tnsnames.ora with these entries.
 *
 * @param array<string, string> $entries
 */
function tnsnames(array $entries): string
{
    $directory = sys_get_temp_dir() . '/rajska-tns-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $test = test();
    $test->directories = [...$test->directories, $directory];

    $text = "# Written by ConnectTest.\n";
    foreach ($entries as $names => $value) {
        $text .= "$names =\n  $value\n\n";
    }
    file_put_contents("$directory/tnsnames.ora", $text);

    return $directory;
}

/**
 * A connect target from the environment; the test is skipped when it is not
 * set.
 */
function variable(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        PHPUnitTestCase::markTestSkipped("Set $name to run this test.");
    }

    return $value;
}

/**
 * A client wallet directory of fixtures/tls/client: ca, mtls,
 * mtls-encrypted, p12 or sso.
 */
function wallet(string $name): string
{
    $path = \dirname(__DIR__, 5) . '/fixtures/tls/client/' . $name;
    if (! is_dir($path)) {
        throw new RuntimeException("No client wallet at $path.");
    }

    return $path;
}

/**
 * The same target as an Easy Connect string such as `oracle:1521/FREEPDB1`,
 * as a full descriptor.
 */
function descriptor(string $easyConnect): string
{
    if (preg_match('~^([^:/]+)(?::(\d+))?/([\w.]+)$~', $easyConnect, $m) !== 1) {
        throw new RuntimeException("Not a plain Easy Connect string: $easyConnect");
    }

    return \sprintf(
        '(DESCRIPTION=(ADDRESS=(PROTOCOL=TCP)(HOST=%s)(PORT=%d))(CONNECT_DATA=(SERVICE_NAME=%s)))',
        $m[1],
        $m[2] !== '' ? (int) $m[2] : 1521,
        $m[3],
    );
}
