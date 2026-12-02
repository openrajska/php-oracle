<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database;

use Rajska\Oracle\Database\Exceptions\ConfigurationException;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Everything `Oracle::connect()` needs. It needs no Extension to build, and
 * it validates in pure PHP. Durations are in seconds.
 */
final readonly class ConnectionConfig
{
    /**
     * @param string $dsn an Easy Connect string, a (DESCRIPTION=…) descriptor or a TNS alias
     * @param ?string $walletLocation the directory holding ewallet.pem
     * @param ?string $configDir where tnsnames.ora lives; else $TNS_ADMIN
     * @param float|int $connectTimeout seconds
     * @param int $maxConnections the Pool's ceiling, >= 1
     * @param float|int $acquireTimeout seconds
     * @param float|int $pingInterval seconds a pooled Session may sit idle before an acquire pings it
     * @param int $statementCacheSize 0 disables the Statement cache
     * @param float|int|null $callTimeout seconds per Round trip; null = no limit
     * @param int $fetchSize rows per Round trip, 1 to Options::MAX_FETCH_SIZE
     *
     * @throws ConfigurationException for a fetchSize outside 1 to Options::MAX_FETCH_SIZE, a maxConnections below 1, a negative statementCacheSize or a timeout or pingInterval that is not a positive number of seconds
     */
    public function __construct(
        public string $dsn,
        public string $user,
        #[SensitiveParameter]
        public string $password,
        public string | null $proxyUser = null,
        public string | null $walletLocation = null,
        #[SensitiveParameter]
        public string | null $walletPassword = null,
        public string | null $configDir = null,
        public float | int $connectTimeout = 20,
        public string | null $drcpConnectionClass = null,
        public int $maxConnections = 16,
        public float | int $acquireTimeout = 5,
        public float | int $pingInterval = 60,
        public int $statementCacheSize = 20,
        public bool $standalone = false,
        public Tracing $tracing = new Tracing(),
        public float | int | null $callTimeout = null,
        public int $fetchSize = 100,
        public ValueMapping $values = new ValueMapping(),
        public RowShape $rowShape = RowShape::Assoc,
        public KeyCase $keyCase = KeyCase::Native,
    ) {
        if ($fetchSize < 1 || $fetchSize > Options::MAX_FETCH_SIZE) {
            throw new ConfigurationException('ConnectionConfig: fetchSize must be between 1 and ' . Options::MAX_FETCH_SIZE . ", got $fetchSize.");
        }
        if ($maxConnections < 1) {
            throw new ConfigurationException("ConnectionConfig: maxConnections must be at least 1, got $maxConnections.");
        }
        if ($statementCacheSize < 0) {
            throw new ConfigurationException("ConnectionConfig: statementCacheSize must be 0 (no Statement cache) or more, got $statementCacheSize.");
        }
        foreach (['connectTimeout' => $connectTimeout, 'acquireTimeout' => $acquireTimeout, 'pingInterval' => $pingInterval, 'callTimeout' => $callTimeout] as $field => $seconds) {
            if ($seconds !== null && (! ($seconds > 0) || ! is_finite($seconds))) {
                $or = $field === 'callTimeout' ? ' or null' : '';
                throw new ConfigurationException("ConnectionConfig: $field must be a positive number of seconds$or, got $seconds.");
            }
        }
    }

    /**
     * What `var_dump()` and `print_r()` show: every field, with `password`
     * and `walletPassword` as `SensitiveParameterValue`s, as PHP shows
     * sensitive arguments in a trace.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        /** @var array<string, mixed> $fields */
        $fields = get_object_vars($this);
        $fields['password'] = new SensitiveParameterValue($this->password);
        if ($this->walletPassword !== null) {
            $fields['walletPassword'] = new SensitiveParameterValue($this->walletPassword);
        }

        return $fields;
    }
}
