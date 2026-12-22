<?php

declare(strict_types=1);

namespace TriCoreDb;

use TriCoreDb\Exception\AuthenticationException;
use TriCoreDb\Exception\FeatureNotGrantedException;
use TriCoreDb\Exception\InvalidValueException;
use TriCoreDb\Exception\ProtocolException;
use TriCoreDb\Exception\ServerException;
use TriCoreDb\Exception\TriCoreException;
use TriCoreDb\Internal\Enums;
use TriCoreDb\Internal\Json;
use TriCoreDb\Internal\Params;
use TriCoreDb\Internal\Wire;
use TriCoreDb\Protocol\Features;
use TriCoreDb\Protocol\FrameTag;
use TriCoreDb\Protocol\Transport;

/**
 * One connection to a TriCoreDB server over the native `tricore` protocol.
 *
 * A connection is a single request/response stream, and every call blocks
 * until its reply has been read.
 *
 * ```php
 * $db = Client::connect(host: '127.0.0.1', user: 'admin', secret: getenv('TRICORE_SECRET'));
 * $db->execute('INSERT INTO t VALUES (?, ?)', [1, 'ada']);
 * $rows = $db->query('SELECT name FROM t WHERE id = ?', [1]);
 * $db->close();
 * ```
 */
final class Client
{
    use Operations;

    /** The port a TriCoreDB server listens on by default. */
    public const DEFAULT_PORT = 8427;

    /** The database used when a call does not name one. */
    public const DEFAULT_DATABASE = 'main';

    private const CLOSE_TIMEOUT_SECONDS = 2.0;

    /** Following the leader: the longest pause between attempts, in seconds. */
    private const MAX_LEADER_RETRY_DELAY_SECONDS = 2.0;

    /** Following the leader: the connect budget for the new connection, in seconds. */
    private const FOLLOW_CONNECT_TIMEOUT_SECONDS = 3.0;

    private string $database;

    private ?int $requestTimeoutMs = null;

    private int $grantedFeatures = 0;

    private ?string $sessionId = null;

    private ?string $lastRequestId = null;

    private int $requestCounter = 0;

    private string $requestPrefix;

    private bool $transactionOpen = false;

    private bool $followLeader = true;

    private int $leaderRetries = 5;

    private float $leaderRetryDelay = 0.25;

    private string $address = '';

    /** Whether this object closes its transport when it goes away. */
    private bool $ownsTransport = true;

    /**
     * What connect() was given, to open a connection to the leader the same way.
     *
     * @var array{user: ?string, secret: string, connectTimeout: float, readTimeout: ?float, tls: ?TlsOptions, clientName: ?string, features: int}|null
     */
    private ?array $connectOptions = null;

    private function __construct(private Transport $transport, string $database)
    {
        $this->database = $database;
        $this->requestPrefix = sprintf('php-%x-%s', getmypid() ?: 0, bin2hex(random_bytes(4)));
    }

    /**
     * Connect, shake hands and, when a user is given, authenticate.
     *
     * @param string $host Host name or IP address.
     * @param int $port TCP port.
     * @param string|null $user User name; null skips authentication.
     * @param string $secret Password or token, sent as its bytes.
     * @param string $database The database used when a call does not name one.
     * @param float $connectTimeout Seconds covering the TCP connect, TLS, HELLO and AUTH.
     * @param float|null $readTimeout Seconds to wait for each later reply; null waits for as long as the statement runs.
     * @param int|null $requestTimeoutMs A deadline the server applies to every request.
     * @param TlsOptions|null $tls TLS settings, or null for plaintext.
     * @param string|null $clientName How this client names itself in the handshake.
     * @param int $features Capabilities to ask for; see {@see Features}.
     * @param bool $followLeader Send a request the server refused with `not_leader` again: to the leader
     *     the refusal names, over a new connection that replaces this one (same user, secret and TLS
     *     settings, with the leader's host as the certificate name), or, while no leader is known, to the
     *     same node after a pause. Safe because a `not_leader` refusal was applied nowhere; never inside
     *     a session transaction.
     * @param int $leaderRetries How many times a refused request is sent again.
     * @param float $leaderRetryDelay The first pause, in seconds; it doubles up to 2.
     * @throws TriCoreException When the connection, handshake or login fails.
     */
    public static function connect(
        string $host = '127.0.0.1',
        int $port = self::DEFAULT_PORT,
        ?string $user = null,
        string $secret = '',
        string $database = self::DEFAULT_DATABASE,
        float $connectTimeout = 10.0,
        ?float $readTimeout = null,
        ?int $requestTimeoutMs = null,
        ?TlsOptions $tls = null,
        ?string $clientName = null,
        int $features = Features::ALL,
        bool $followLeader = true,
        int $leaderRetries = 5,
        float $leaderRetryDelay = 0.25
    ): self {
        $transport = Transport::open($host, $port, $connectTimeout, $tls);
        $client = new self($transport, $database);
        try {
            $transport->setReadTimeout($connectTimeout > 0 ? $connectTimeout : null);
            $client->handshake($clientName ?? 'tricoredb-php/' . Version::VERSION, $features);
            if ($user !== null) {
                $client->authenticate($user, $secret);
            }
        } catch (\Throwable $e) {
            $transport->close();

            throw $e;
        }
        $client->setReadTimeout($readTimeout);
        $client->setRequestTimeoutMs($requestTimeoutMs);
        $client->setFollowLeader($followLeader);
        $client->setLeaderRetries($leaderRetries);
        $client->setLeaderRetryDelay($leaderRetryDelay);
        $client->address = self::joinAddress($host, $port);
        $client->connectOptions = [
            'user' => $user,
            'secret' => $secret,
            'connectTimeout' => $connectTimeout,
            'readTimeout' => $readTimeout,
            'tls' => $tls,
            'clientName' => $clientName,
            'features' => $features,
        ];

        return $client;
    }

    public function __destruct()
    {
        if ($this->ownsTransport) {
            $this->transport->close();
        }
    }

    /**
     * Whether to send a `not_leader` refusal again, to the leader. On by default;
     * see {@see Client::connect()}.
     */
    public function setFollowLeader(bool $follow): void
    {
        $this->followLeader = $follow;
    }

    /** How many times a refused request is sent again. */
    public function setLeaderRetries(int $retries): void
    {
        if ($retries < 0) {
            throw new InvalidValueException('leader retries must not be negative');
        }
        $this->leaderRetries = $retries;
    }

    /** The first pause, in seconds, before asking again; it doubles up to 2. */
    public function setLeaderRetryDelay(float $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidValueException('the leader retry delay must not be negative');
        }
        $this->leaderRetryDelay = $seconds;
    }

    /** The `host:port` this connection talks to. It changes when the client follows the leader. */
    public function getAddress(): string
    {
        return $this->address;
    }

    // ---- connection state ----------------------------------------------------

    /** The capability bitmap the server granted; see {@see Features}. */
    public function getGrantedFeatures(): int
    {
        return $this->grantedFeatures;
    }

    /** Whether the server granted a capability from {@see Features}. */
    public function hasFeature(int $feature): bool
    {
        return ($this->grantedFeatures & $feature) === $feature;
    }

    /** The session id the server issued, when this connection authenticated. */
    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    /** The id of the most recent request; pass it to {@see Client::cancel()} on another connection. */
    public function getLastRequestId(): ?string
    {
        return $this->lastRequestId;
    }

    /** The database used when a call does not name one. */
    public function getDatabase(): string
    {
        return $this->database;
    }

    /** Change the database used when a call does not name one. */
    public function setDatabase(string $database): void
    {
        $this->database = $database;
    }

    /**
     * Bound each reply by `$seconds`; null waits for as long as the statement runs.
     *
     * When the bound is hit the connection is closed, because the late reply
     * would otherwise be read as the answer to the next request.
     */
    public function setReadTimeout(?float $seconds): void
    {
        $this->transport->setReadTimeout($seconds);
    }

    /** Ask the server to give up on each request after `$milliseconds`; null leaves it to the server. */
    public function setRequestTimeoutMs(?int $milliseconds): void
    {
        if ($milliseconds !== null && $milliseconds <= 0) {
            throw new InvalidValueException('a request timeout must be a positive number of milliseconds');
        }
        $this->requestTimeoutMs = $milliseconds;
    }

    /** Whether this connection can no longer be used. */
    public function isClosed(): bool
    {
        return !$this->transport->isOpen();
    }

    /** Whether a session transaction is open. */
    public function inTransaction(): bool
    {
        return $this->transactionOpen && !$this->isClosed();
    }

    // ---- control frames ------------------------------------------------------

    /**
     * Exchange PING and PONG. This never reaches a module; see
     * {@see Client::adminPing()} for a round trip through the whole pipeline.
     */
    public function ping(): void
    {
        [$tag] = $this->exchange(FrameTag::PING, null);
        if ($tag !== FrameTag::PONG) {
            $this->failStream(sprintf('expected PONG, got %s', FrameTag::name($tag)));
        }
    }

    /**
     * Ask the server to stop one of this principal's running statements.
     *
     * Send this on a **second** connection: the one running the statement is
     * waiting for its reply and cannot carry anything else.
     *
     * @return int How many executions were cancelled; 0 for an id the server does not know.
     */
    public function cancel(string $requestId): int
    {
        [$tag, $body] = $this->exchange(FrameTag::CANCEL, ['request_id' => $requestId]);
        if ($tag === FrameTag::ERROR) {
            throw new ProtocolException(self::errorText($body), self::errorCode($body));
        }
        if ($tag !== FrameTag::CANCEL_OK) {
            $this->failStream(sprintf('expected CANCEL_OK, got %s', FrameTag::name($tag)));
        }

        return is_array($body) && is_int($body['cancelled'] ?? null) ? $body['cancelled'] : 0;
    }

    /** Say goodbye and close the socket. Safe to call more than once; never throws. */
    public function close(): void
    {
        if ($this->isClosed()) {
            return;
        }
        try {
            $this->transport->setReadTimeout(self::CLOSE_TIMEOUT_SECONDS);
            $this->exchange(FrameTag::CLOSE, null);
        } catch (\Throwable) {
            // Leaving politely is best effort; the socket closes either way.
        } finally {
            $this->transport->close();
            $this->transactionOpen = false;
        }
    }

    // ---- requests ------------------------------------------------------------

    /**
     * Send a raw operation, such as `['Cache' => 'Ping']`.
     *
     * @param mixed $op An externally tagged operation.
     * @param string|null $database The database; null uses the connection's.
     * @param string|null $correlationId An id the server echoes into its logs; needs CORRELATION_ID.
     * @param string|null $txn An open document or graph transaction the request runs inside.
     * @return Response Only a response whose status is `ok`.
     * @throws ServerException For any other status.
     */
    public function request(mixed $op, ?string $database = null, ?string $correlationId = null, ?string $txn = null): Response
    {
        $payload = [
            'request_id' => $this->nextRequestId(),
            'database' => $database ?? $this->database,
            'region_hint' => null,
            'op' => $op,
        ];
        if ($correlationId !== null) {
            $this->requireFeature(Features::CORRELATION_ID, 'CORRELATION_ID', 'a correlation id');
            $payload['correlation_id'] = $correlationId;
        }
        if ($this->requestTimeoutMs !== null) {
            $payload['options'] = [
                'cache' => ['mode' => 'disabled'],
                'output' => 'native',
                'consistency' => 'strong_primary',
                'timeout_ms' => $this->requestTimeoutMs,
                'llm' => null,
            ];
        }
        if ($txn !== null) {
            $payload['options'] = ($payload['options'] ?? []) + ['txn' => $txn];
        }
        $pause = $this->leaderRetryDelay;
        for ($retried = 0;; $retried++) {
            $response = $this->sendRequest($payload);
            if ($response->isOk()) {
                return $response;
            }
            // A `not_leader` refusal was applied nowhere, so sending it again cannot
            // apply it twice. A session transaction belongs to this connection.
            if ($response->isRedirect() && $this->followLeader && !$this->transactionOpen
                && $retried < $this->leaderRetries) {
                $hint = $response->getLeaderHint();
                if ($hint !== null && $hint !== $this->address && $this->moveTo($hint)) {
                    continue;
                }
                usleep((int) round($pause * 1_000_000));
                $pause = min(max($pause * 2, 0.001), self::MAX_LEADER_RETRY_DELAY_SECONDS);
                continue;
            }
            $error = ServerException::fromResponse(
                $response,
                $this->transactionOpen,
                $this->followLeader ? $retried : null
            );
            if ($response->isRedirect()) {
                $this->transactionOpen = false;
            }

            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendRequest(array $payload): Response
    {
        [$tag, $body] = $this->exchange(FrameTag::REQUEST, $payload);
        if ($tag === FrameTag::ERROR) {
            throw new ProtocolException(self::errorText($body), self::errorCode($body));
        }
        if ($tag !== FrameTag::RESPONSE) {
            $this->failStream(sprintf('expected RESPONSE, got %s', FrameTag::name($tag)));
        }

        return Response::fromWire($body);
    }

    /**
     * Replace this connection with one to `$target`, opened the way this one was.
     *
     * @return bool False, leaving this connection untouched, when that fails.
     */
    private function moveTo(string $target): bool
    {
        $options = $this->connectOptions;
        $parsed = self::splitAddress($target);
        if ($options === null || $parsed === null) {
            return false;
        }
        [$host, $port] = $parsed;
        $tls = $options['tls'];
        if ($tls !== null) {
            // The leader's certificate is checked against the name the hint gives.
            $tls = new TlsOptions(
                caFile: $tls->caFile,
                serverName: $host,
                dangerAcceptInvalidCerts: $tls->dangerAcceptInvalidCerts,
                clientCertFile: $tls->clientCertFile,
                clientKeyFile: $tls->clientKeyFile
            );
        }
        $budget = $options['connectTimeout'] > 0
            ? min($options['connectTimeout'], self::FOLLOW_CONNECT_TIMEOUT_SECONDS)
            : self::FOLLOW_CONNECT_TIMEOUT_SECONDS;
        try {
            $fresh = self::connect(
                host: $host,
                port: $port,
                user: $options['user'],
                secret: $options['secret'],
                database: $this->database,
                connectTimeout: $budget,
                readTimeout: $options['readTimeout'],
                tls: $tls,
                clientName: $options['clientName'],
                features: $options['features'],
                followLeader: false
            );
        } catch (TriCoreException) {
            return false;
        }
        $old = $this->transport;
        $this->transport = $fresh->transport;
        $fresh->ownsTransport = false;
        $this->sessionId = $fresh->sessionId;
        $this->grantedFeatures = $fresh->grantedFeatures;
        $this->address = $target;
        $old->close();

        return true;
    }

    /**
     * `host:port` or `[v6]:port`, as a `leader_hint` names it.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function splitAddress(string $address): ?array
    {
        if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $address, $m) !== 1
            && preg_match('/^([^:]+):(\d+)$/', $address, $m) !== 1) {
            return null;
        }
        $port = (int) $m[2];

        return $port >= 1 && $port <= 65535 ? [$m[1], $port] : null;
    }

    private static function joinAddress(string $host, int $port): string
    {
        return str_contains($host, ':') ? sprintf('[%s]:%d', $host, $port) : sprintf('%s:%d', $host, $port);
    }

    // ---- SQL -----------------------------------------------------------------

    /**
     * Run a statement that is not a `SELECT`: DDL, `INSERT`, `UPDATE`, `DELETE`,
     * or a whole transaction script.
     *
     * Values in `$params` are bound by the server; this driver never writes them
     * into the statement text.
     *
     * @param list<mixed> $params Values for `?` placeholders.
     * @return Response Use {@see Response::rowsAffected()} for the change count.
     * @throws FeatureNotGrantedException When parameters are given and SERVER_PARAMS was not granted.
     */
    public function execute(string $sql, array $params = [], ?string $database = null): Response
    {
        return $this->request(['Sql' => ['Exec' => $this->sqlBody($sql, $params)]], $database);
    }

    /**
     * Run a `SELECT`. The server refuses a write sent this way.
     *
     * @param list<mixed> $params Values for `?` placeholders.
     */
    public function query(string $sql, array $params = [], ?string $database = null): Rows
    {
        return $this->request(['Sql' => ['Query' => $this->sqlBody($sql, $params)]], $database)->rows('query');
    }

    /**
     * Cache-aside over {@see self::query()}. A hit returns the rows from the
     * cache without running the SQL; a miss runs the query once and stores the
     * result for `$options['ttl_ms']` (required). Only the rows are cached.
     *
     * The key defaults to a length-framed SHA-256 of the SQL, bound params and
     * `$options['scope']`; set `scope` for any query whose result depends on who
     * is asking. `$options['stampede']` turns on stale-while-revalidate with
     * lease-based stampede protection; `$options['force']` recomputes. A cached
     * entry that is not a rows payload is rejected rather than served.
     *
     * @param array<mixed> $params
     * @param array{ttl_ms?: int, namespace?: string, key?: string, scope?: string, force?: bool, stampede?: bool, fresh_ms?: int, owner?: string, lease_ms?: int} $options
     */
    public function queryCached(string $sql, array $params = [], array $options = [], ?string $database = null): Rows
    {
        $ttlMs = $options['ttl_ms'] ?? 0;
        if (!is_int($ttlMs) || $ttlMs <= 0) {
            throw new InvalidValueException('queryCached: options["ttl_ms"] must be a positive number of milliseconds');
        }
        $namespace = (string) ($options['namespace'] ?? 'query_cache');
        $key = (string) ($options['key'] ?? self::queryCacheKey($sql, $params, (string) ($options['scope'] ?? '')));
        $force = (bool) ($options['force'] ?? false);

        if (($options['stampede'] ?? false) && !$force) {
            $owner = (string) ($options['owner'] ?? bin2hex(random_bytes(16)));
            $leaseMs = (int) ($options['lease_ms'] ?? 5000);
            $read = $this->cacheGetFresh($namespace, $key, $owner, $leaseMs, $database);
            $weCompute = ($read['lease'] ?? false) === true || ($read['refresh'] ?? false) === true;
            $value = $read['value'] ?? null;
            if (is_string($value) && !$weCompute) {
                return self::rowsFromCache($value);
            }
            $rows = $this->query($sql, $params, $database);
            if ($weCompute) {
                $freshMs = (int) ($options['fresh_ms'] ?? $ttlMs);
                $this->cacheSetFresh($namespace, $key, self::serializeRows($rows), $freshMs, $ttlMs, $database);
            }

            return $rows;
        }

        if (!$force) {
            $hit = $this->cacheGet($namespace, $key, $database);
            if ($hit !== null) {
                return self::rowsFromCache($hit);
            }
        }
        $rows = $this->query($sql, $params, $database);
        $this->cacheSet($namespace, $key, self::serializeRows($rows), $ttlMs, $database);

        return $rows;
    }

    /**
     * Drop a {@see self::queryCached()} entry, e.g. after a write. Pass the same
     * `$sql`/`$params` (and `key`/`namespace`/`scope`) used to cache it.
     *
     * @param array<mixed> $params
     * @param array{namespace?: string, key?: string, scope?: string} $options
     */
    public function queryCacheInvalidate(string $sql, array $params = [], array $options = [], ?string $database = null): bool
    {
        $namespace = (string) ($options['namespace'] ?? 'query_cache');
        $key = (string) ($options['key'] ?? self::queryCacheKey($sql, $params, (string) ($options['scope'] ?? '')));

        return $this->cacheDelete($namespace, $key, $database);
    }

    /**
     * @param array<mixed> $params
     */
    private static function queryCacheKey(string $sql, array $params, string $scope): string
    {
        $argsJson = $params === [] ? 'null' : (string) json_encode(array_values($params));
        $h = hash_init('sha256');
        foreach ([$sql, $argsJson, $scope] as $part) {
            hash_update($h, pack('N', strlen($part)));
            hash_update($h, $part);
        }

        return hash_final($h);
    }

    private static function serializeRows(Rows $rows): string
    {
        return (string) json_encode(['columns' => $rows->columns, 'rows' => $rows->rows]);
    }

    private static function rowsFromCache(string $value): Rows
    {
        $parsed = json_decode($value, true);
        if (!is_array($parsed) || !is_array($parsed['columns'] ?? null) || !is_array($parsed['rows'] ?? null)) {
            throw new ProtocolException('queryCached: the cached entry is not a rows payload', ErrorCode::PROTOCOL);
        }

        return new Rows(array_values($parsed['columns']), array_values($parsed['rows']));
    }

    /**
     * Open a session transaction on this connection.
     *
     * Needs SESSION_TXN. Without it, send a whole `BEGIN; …; COMMIT` script
     * through {@see Client::execute()} instead.
     *
     * @return array<string, mixed> The server's outcome.
     */
    public function begin(?string $database = null): array
    {
        $this->requireFeature(
            Features::SESSION_TXN,
            'SESSION_TXN',
            'begin/commit/rollback as separate requests (send a whole `BEGIN; ...; COMMIT` script with execute() instead)'
        );

        return $this->transactionControl('BEGIN', $database);
    }

    /**
     * Commit the open transaction.
     *
     * @return array<string, mixed>
     */
    public function commit(?string $database = null): array
    {
        return $this->transactionControl('COMMIT', $database);
    }

    /**
     * Discard the open transaction.
     *
     * @return array<string, mixed>
     */
    public function rollback(?string $database = null): array
    {
        return $this->transactionControl('ROLLBACK', $database);
    }

    /**
     * Begin, call `$work` with this connection, and commit. If `$work` throws,
     * roll back and rethrow the original exception.
     *
     * @template T
     * @param callable(Client): T $work
     * @return T
     */
    public function transaction(callable $work, ?string $database = null): mixed
    {
        $this->begin($database);
        try {
            $result = $work($this);
        } catch (\Throwable $e) {
            if ($this->inTransaction()) {
                try {
                    $this->rollback($database);
                } catch (\Throwable) {
                    // The original failure is the one worth reporting.
                }
            }

            throw $e;
        }
        $this->commit($database);

        return $result;
    }

    // ---- cache ---------------------------------------------------------------
    //
    // Cache values are bytes: any PHP string (or Bytes) goes as it is, and values
    // come back as PHP strings holding the raw bytes.

    /** A liveness check routed through the cache module. */
    public function cachePing(?string $database = null): void
    {
        $this->request(['Cache' => 'Ping'], $database);
    }

    /** Store a value, expiring after `$ttlMs` milliseconds when given. */
    public function cacheSet(string $namespace, string $key, string|Bytes $value, ?int $ttlMs = null, ?string $database = null): void
    {
        $this->cache('Set', self::nk($namespace, $key) + [
            'value' => Wire::argument($value, 'value'),
            'ttl_ms' => $ttlMs,
        ], $database);
    }

    /** Read a value. Null is a miss, which is how a miss is told apart from an empty value. */
    public function cacheGet(string $namespace, string $key, ?string $database = null): ?string
    {
        return $this->cache('Get', self::nk($namespace, $key), $database)->cacheValue('Get');
    }

    /** Store a value only if the key is absent, reporting whether this call stored it. */
    public function cacheSetNx(string $namespace, string $key, string|Bytes $value, ?int $ttlMs = null, ?string $database = null): bool
    {
        $json = $this->cacheJson('SetNx', self::nk($namespace, $key) + [
            'value' => Wire::argument($value, 'value'),
            'ttl_ms' => $ttlMs,
        ], $database);

        return ($json['set'] ?? false) === true;
    }

    /** Delete a key, reporting whether it existed. */
    public function cacheDelete(string $namespace, string $key, ?string $database = null): bool
    {
        return ($this->cacheJson('Delete', self::nk($namespace, $key), $database)['deleted'] ?? false) === true;
    }

    /** Whether a key is present. */
    public function cacheExists(string $namespace, string $key, ?string $database = null): bool
    {
        return ($this->cacheJson('Exists', self::nk($namespace, $key), $database)['exists'] ?? false) === true;
    }

    /** Milliseconds left before a key expires; null when it is missing or never expires. */
    public function cacheTtl(string $namespace, string $key, ?string $database = null): ?int
    {
        $ttl = $this->cacheJson('Ttl', self::nk($namespace, $key), $database)['ttl_ms'] ?? null;

        return is_int($ttl) ? $ttl : null;
    }

    /** Give a key a new expiry; false when there is no such key. */
    public function cacheExpire(string $namespace, string $key, int $ttlMs, ?string $database = null): bool
    {
        return ($this->cacheJson('Expire', self::nk($namespace, $key) + ['ttl_ms' => $ttlMs], $database)['updated'] ?? false) === true;
    }

    /** Remove a key's expiry; false when it had none. */
    public function cachePersist(string $namespace, string $key, ?string $database = null): bool
    {
        return ($this->cacheJson('Persist', self::nk($namespace, $key), $database)['persisted'] ?? false) === true;
    }

    /** Add to a counter, returning its new value. */
    public function cacheIncr(string $namespace, string $key, int $by = 1, ?string $database = null): int
    {
        return self::int($this->cacheJson('Incr', self::nk($namespace, $key) + ['by' => $by], $database), 'value');
    }

    /** Delete every key in a namespace, returning how many went. */
    public function cacheClearNamespace(string $namespace, ?string $database = null): int
    {
        return self::int($this->cacheJson('ClearNamespace', ['namespace' => $namespace], $database), 'cleared');
    }

    /**
     * The live keys in a namespace. `$pattern` is a glob where `*` matches any run of characters.
     *
     * @return list<array<string, mixed>> One entry per key: `key`, and the TTL and size the server reports.
     */
    public function cacheKeys(string $namespace, ?string $pattern = null, ?int $limit = null, ?string $database = null): array
    {
        return self::list($this->cacheJson('Keys', ['namespace' => $namespace, 'pattern' => $pattern, 'limit' => $limit], $database), 'keys');
    }

    /**
     * Push values onto the head of a list, returning its new length.
     *
     * @param list<string|Bytes> $values
     */
    public function cacheLPush(string $namespace, string $key, array $values, ?string $database = null): int
    {
        return self::int($this->cacheJson('LPush', self::nk($namespace, $key) + ['values' => self::byteList($values, 'values')], $database), 'length');
    }

    /**
     * Push values onto the tail of a list, returning its new length.
     *
     * @param list<string|Bytes> $values
     */
    public function cacheRPush(string $namespace, string $key, array $values, ?string $database = null): int
    {
        return self::int($this->cacheJson('RPush', self::nk($namespace, $key) + ['values' => self::byteList($values, 'values')], $database), 'length');
    }

    /** Take a value from the head of a list; null when it is empty. */
    public function cacheLPop(string $namespace, string $key, ?string $database = null): ?string
    {
        return $this->cache('LPop', self::nk($namespace, $key), $database)->cacheValue('LPop');
    }

    /** Take a value from the tail of a list; null when it is empty. */
    public function cacheRPop(string $namespace, string $key, ?string $database = null): ?string
    {
        return $this->cache('RPop', self::nk($namespace, $key), $database)->cacheValue('RPop');
    }

    /**
     * An inclusive slice of a list. Negative indices count from the end.
     *
     * @return list<string>
     */
    public function cacheLRange(string $namespace, string $key, int $start, int $stop, ?string $database = null): array
    {
        $json = $this->cacheJson('LRange', self::nk($namespace, $key) + ['start' => $start, 'stop' => $stop], $database);

        return self::binaries($json['values'] ?? [], 'LRange');
    }

    /** How many values a list holds. */
    public function cacheLLen(string $namespace, string $key, ?string $database = null): int
    {
        return self::int($this->cacheJson('LLen', self::nk($namespace, $key), $database), 'length');
    }

    /** One value of a list by position; null when out of range. */
    public function cacheLIndex(string $namespace, string $key, int $index, ?string $database = null): ?string
    {
        return $this->cache('LIndex', self::nk($namespace, $key) + ['index' => $index], $database)->cacheValue('LIndex');
    }

    /**
     * Add members to a set, returning how many were new.
     *
     * @param list<string|Bytes> $members
     */
    public function cacheSAdd(string $namespace, string $key, array $members, ?string $database = null): int
    {
        return self::int($this->cacheJson('SAdd', self::nk($namespace, $key) + ['members' => self::byteList($members, 'members')], $database), 'added');
    }

    /**
     * Remove members from a set, returning how many were present.
     *
     * @param list<string|Bytes> $members
     */
    public function cacheSRem(string $namespace, string $key, array $members, ?string $database = null): int
    {
        return self::int($this->cacheJson('SRem', self::nk($namespace, $key) + ['members' => self::byteList($members, 'members')], $database), 'removed');
    }

    /** Whether a set holds a member. */
    public function cacheSIsMember(string $namespace, string $key, string|Bytes $member, ?string $database = null): bool
    {
        $json = $this->cacheJson('SIsMember', self::nk($namespace, $key) + ['member' => Wire::argument($member, 'member')], $database);

        return ($json['is_member'] ?? false) === true;
    }

    /** How many members a set holds. */
    public function cacheSCard(string $namespace, string $key, ?string $database = null): int
    {
        return self::int($this->cacheJson('SCard', self::nk($namespace, $key), $database), 'cardinality');
    }

    /**
     * A set's members, in ascending byte order.
     *
     * @return list<string>
     */
    public function cacheSMembers(string $namespace, string $key, ?string $database = null): array
    {
        return self::binaries($this->cacheJson('SMembers', self::nk($namespace, $key), $database)['members'] ?? [], 'SMembers');
    }

    /**
     * Set hash fields, returning how many were created rather than replaced.
     *
     * @param array<array-key, string|Bytes>|list<array{0: string|Bytes, 1: string|Bytes}> $entries
     *        `field => value`, or a list of `[field, value]` pairs for fields PHP would turn into integer keys.
     */
    public function cacheHSet(string $namespace, string $key, array $entries, ?string $database = null): int
    {
        return self::int($this->cacheJson('HSet', self::nk($namespace, $key) + ['entries' => self::pairs($entries, 'entries')], $database), 'created');
    }

    /** One hash field; null when absent. */
    public function cacheHGet(string $namespace, string $key, string|Bytes $field, ?string $database = null): ?string
    {
        return $this->cache('HGet', self::nk($namespace, $key) + ['field' => Wire::argument($field, 'field')], $database)->cacheValue('HGet');
    }

    /**
     * Delete hash fields, returning how many were present.
     *
     * @param list<string|Bytes> $fields
     */
    public function cacheHDel(string $namespace, string $key, array $fields, ?string $database = null): int
    {
        return self::int($this->cacheJson('HDel', self::nk($namespace, $key) + ['fields' => self::byteList($fields, 'fields')], $database), 'deleted');
    }

    /**
     * Every field of a hash, as `[field, value]` byte pairs in ascending field order.
     *
     * Pairs rather than a map, because PHP would turn a numeric field name into an integer key.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function cacheHGetAll(string $namespace, string $key, ?string $database = null): array
    {
        return self::bytePairs($this->cacheJson('HGetAll', self::nk($namespace, $key), $database)['entries'] ?? [], 'HGetAll');
    }

    /** Whether a hash holds a field. */
    public function cacheHExists(string $namespace, string $key, string|Bytes $field, ?string $database = null): bool
    {
        $json = $this->cacheJson('HExists', self::nk($namespace, $key) + ['field' => Wire::argument($field, 'field')], $database);

        return ($json['exists'] ?? false) === true;
    }

    /** How many fields a hash holds. */
    public function cacheHLen(string $namespace, string $key, ?string $database = null): int
    {
        return self::int($this->cacheJson('HLen', self::nk($namespace, $key), $database), 'length');
    }

    /**
     * Append a stream entry, returning its `<ms>-<seq>` id.
     *
     * @param array<array-key, string|Bytes>|list<array{0: string|Bytes, 1: string|Bytes}> $fields
     * @param string|null $id An explicit id; null (or `*`) lets the server choose.
     */
    public function cacheXAdd(string $namespace, string $key, array $fields, ?string $id = null, ?string $database = null): string
    {
        $json = $this->cacheJson('XAdd', self::nk($namespace, $key) + ['id' => $id, 'fields' => self::pairs($fields, 'fields')], $database);
        if (!is_string($json['id'] ?? null)) {
            throw new ProtocolException('XAdd answered without an id', ErrorCode::PROTOCOL);
        }

        return $json['id'];
    }

    /** How many entries a stream holds. */
    public function cacheXLen(string $namespace, string $key, ?string $database = null): int
    {
        return self::int($this->cacheJson('XLen', self::nk($namespace, $key), $database), 'length');
    }

    /**
     * Stream entries between two ids, oldest first. `-` and `+` are the ends.
     *
     * @return list<StreamEntry>
     */
    public function cacheXRange(string $namespace, string $key, string $start = '-', string $end = '+', ?int $count = null, ?string $database = null): array
    {
        return self::streamEntries($this->cacheJson('XRange', self::nk($namespace, $key) + ['start' => $start, 'end' => $end, 'count' => $count], $database));
    }

    /**
     * Entries strictly newer than `$after`. This never blocks.
     *
     * @return list<StreamEntry>
     */
    public function cacheXRead(string $namespace, string $key, string $after = '0-0', ?int $count = null, ?string $database = null): array
    {
        return self::streamEntries($this->cacheJson('XRead', self::nk($namespace, $key) + ['after' => $after, 'count' => $count], $database));
    }

    /**
     * Delete stream entries by id, returning how many went.
     *
     * @param list<string> $ids
     */
    public function cacheXDel(string $namespace, string $key, array $ids, ?string $database = null): int
    {
        return self::int($this->cacheJson('XDel', self::nk($namespace, $key) + ['ids' => array_values($ids)], $database), 'deleted');
    }

    /** Trim a stream to its newest `$maxLen` entries, returning how many were evicted. */
    public function cacheXTrim(string $namespace, string $key, int $maxLen, ?string $database = null): int
    {
        return self::int($this->cacheJson('XTrim', self::nk($namespace, $key) + ['max_len' => $maxLen], $database), 'trimmed');
    }

    // ---- cache: geospatial ---------------------------------------------------

    /**
     * Add or move members in a geo set, returning `['added' => int, 'updated' => int]`.
     *
     * A geo set is an ordinary sorted set keyed by position, so {@see self::cacheZRem()}
     * and {@see self::cacheZCard()} work on it.
     *
     * @param list<array{member: string|Bytes, lon: float, lat: float}> $members
     * @return array{added: int, updated: int}
     */
    public function cacheGeoAdd(string $namespace, string $key, array $members, ?string $database = null): array
    {
        if ($members === []) {
            throw new InvalidValueException('members must not be empty');
        }
        $wire = [];
        foreach ($members as $m) {
            $wire[] = [
                'member' => Wire::argument($m['member'] ?? '', 'member'),
                'lon' => (float) ($m['lon'] ?? 0.0),
                'lat' => (float) ($m['lat'] ?? 0.0),
            ];
        }
        $json = $this->cacheJson('GeoAdd', self::nk($namespace, $key) + ['members' => $wire], $database);

        return ['added' => self::int($json, 'added'), 'updated' => self::int($json, 'updated')];
    }

    /**
     * Each member's position in order, null where the member is not in the set.
     *
     * @param list<string|Bytes> $members
     * @return list<array{lon: float, lat: float}|null>
     */
    public function cacheGeoPos(string $namespace, string $key, array $members, ?string $database = null): array
    {
        $json = $this->cacheJson('GeoPos', self::nk($namespace, $key) + ['members' => self::byteList($members, 'members')], $database);
        $out = [];
        foreach (self::list($json, 'positions') as $p) {
            $out[] = is_array($p) && is_numeric($p['lon'] ?? null)
                ? ['lon' => (float) $p['lon'], 'lat' => (float) $p['lat']]
                : null;
        }

        return $out;
    }

    /** Metres between two members, or null when either is absent. */
    public function cacheGeoDist(string $namespace, string $key, string|Bytes $from, string|Bytes $to, ?string $database = null): ?float
    {
        $json = $this->cacheJson('GeoDist', self::nk($namespace, $key) + [
            'from' => Wire::argument($from, 'from'),
            'to' => Wire::argument($to, 'to'),
        ], $database);
        $d = $json['distance_m'] ?? null;

        return is_numeric($d) ? (float) $d : null;
    }

    /**
     * Members within a shape around a centre. Build `$from` with
     * {@see CacheGeo::member()} or {@see CacheGeo::point()}, and `$within` with
     * {@see CacheGeo::radius()} or {@see CacheGeo::box()}. Hits come nearest-first
     * unless `$options['farthest_first']` is set; `$options['limit']` caps the count.
     *
     * @param array<string, mixed> $from
     * @param array<string, mixed> $within
     * @param array{farthest_first?: bool, limit?: int|null} $options
     * @return array{count: int, members: list<array{member: string, distance_m: float, lon: float, lat: float}>}
     */
    public function cacheGeoSearch(string $namespace, string $key, array $from, array $within, array $options = [], ?string $database = null): array
    {
        $json = $this->cacheJson('GeoSearch', self::nk($namespace, $key) + [
            'from' => $from,
            'within' => $within,
            'farthest_first' => (bool) ($options['farthest_first'] ?? false),
            'limit' => $options['limit'] ?? null,
        ], $database);
        $members = [];
        foreach (self::list($json, 'members') as $m) {
            if (!is_array($m)) {
                continue;
            }
            $members[] = [
                'member' => Wire::fromByteList($m['member'] ?? [], 'member'),
                'distance_m' => (float) ($m['distance_m'] ?? 0.0),
                'lon' => (float) ($m['lon'] ?? 0.0),
                'lat' => (float) ($m['lat'] ?? 0.0),
            ];
        }

        return ['count' => self::int($json, 'count'), 'members' => $members];
    }

    // ---- cache: stream consumer groups ---------------------------------------

    /**
     * Create a consumer group reading from `$start`: an id, `0` for the whole
     * stream, or `$` for only entries added after now.
     *
     * @return array{created: bool, group: string, last: string}
     */
    public function cacheXGroupCreate(string $namespace, string $key, string $group, string $start = '$', ?string $database = null): array
    {
        $json = $this->cacheJson('XGroupCreate', self::nk($namespace, $key) + ['group' => $group, 'start' => $start], $database);

        return [
            'created' => ($json['created'] ?? false) === true,
            'group' => is_string($json['group'] ?? null) ? $json['group'] : $group,
            'last' => is_string($json['last'] ?? null) ? $json['last'] : '',
        ];
    }

    /**
     * Deliver entries not yet handed to this group to `$consumer`; they stay
     * pending until acknowledged with {@see self::cacheXAck()}.
     *
     * @return list<StreamEntry>
     */
    public function cacheXReadGroup(string $namespace, string $key, string $group, string $consumer, ?int $count = null, ?string $database = null): array
    {
        return self::streamEntries($this->cacheJson('XReadGroup', self::nk($namespace, $key) + [
            'group' => $group,
            'consumer' => $consumer,
            'count' => $count,
        ], $database));
    }

    /**
     * Acknowledge delivered entries, removing them from the group's pending set.
     *
     * @param list<string> $ids
     */
    public function cacheXAck(string $namespace, string $key, string $group, array $ids, ?string $database = null): int
    {
        if ($ids === []) {
            throw new InvalidValueException('ids must not be empty');
        }

        return self::int($this->cacheJson('XAck', self::nk($namespace, $key) + ['group' => $group, 'ids' => array_values($ids)], $database), 'acknowledged');
    }

    /**
     * The group's pending entries: each id, the consumer holding it, and its
     * delivery count.
     *
     * @return array{group: string, pending: list<array{id: string, consumer: string, deliveries: int}>, count: int}
     */
    public function cacheXPending(string $namespace, string $key, string $group, ?string $database = null): array
    {
        $json = $this->cacheJson('XPending', self::nk($namespace, $key) + ['group' => $group], $database);
        $pending = [];
        foreach (self::list($json, 'pending') as $p) {
            if (!is_array($p)) {
                continue;
            }
            $pending[] = [
                'id' => (string) ($p['id'] ?? ''),
                'consumer' => (string) ($p['consumer'] ?? ''),
                'deliveries' => (int) ($p['deliveries'] ?? 0),
            ];
        }

        return [
            'group' => is_string($json['group'] ?? null) ? $json['group'] : $group,
            'pending' => $pending,
            'count' => self::int($json, 'count'),
        ];
    }

    // ---- documents -----------------------------------------------------------

    /** Create a collection. */
    public function docCreateCollection(string $collection, ?string $database = null): void
    {
        $this->document('CreateCollection', ['collection' => $collection], $database);
    }

    /** Drop a collection and every document in it. */
    public function docDropCollection(string $collection, ?string $database = null): void
    {
        $this->document('DropCollection', ['collection' => $collection], $database);
    }

    /**
     * Every collection in the database.
     *
     * @return list<string>
     */
    public function docListCollections(?string $database = null): array
    {
        return self::list($this->request(['Document' => 'ListCollections'], $database)->json('ListCollections'), 'collections');
    }

    /**
     * Insert a document, returning the id it was stored under.
     *
     * Inserting over an existing id is an error, not an overwrite; see
     * {@see Client::docUpdateOne()} with `upsert: true`.
     *
     * @param array<string, mixed>|object $document
     * @param string|null $id An explicit id; null lets the server choose.
     */
    public function docInsert(string $collection, array|object $document, ?string $id = null, ?string $database = null, ?string $txn = null): string
    {
        $json = $this->document('Insert', [
            'collection' => $collection,
            'id' => $id,
            'document' => Json::object($document, 'document'),
        ], $database, $txn)->json('Insert');
        if (!is_array($json) || !is_string($json['id'] ?? null)) {
            throw new ProtocolException('Insert answered without a document id', ErrorCode::PROTOCOL);
        }

        return $json['id'];
    }

    /**
     * One document by id; null when there is no such document.
     *
     * @return array<string, mixed>|null
     */
    public function docGet(string $collection, string $id, ?string $database = null, ?string $txn = null): ?array
    {
        $documents = $this->document('Get', ['collection' => $collection, 'id' => $id], $database, $txn)->documents('Get');

        return $documents[0] ?? null;
    }

    /**
     * Every document a filter matches, at most `$limit` of them.
     *
     * @return list<array<string, mixed>>
     */
    public function docFind(string $collection, ?Filter $filter = null, ?int $limit = null, ?string $database = null, ?string $txn = null): array
    {
        return $this->document('Find', [
            'collection' => $collection,
            'filter' => $filter ?? Filter::all(),
            'limit' => $limit,
        ], $database, $txn)->documents('Find');
    }

    /**
     * Set fields on an existing document, by dot path. This is not an upsert.
     *
     * @param array<string, mixed>|object $set
     */
    public function docUpdate(string $collection, string $id, array|object $set, ?string $database = null, ?string $txn = null): void
    {
        $this->document('Update', [
            'collection' => $collection,
            'id' => $id,
            'set' => Json::object($set, 'set'),
        ], $database, $txn);
    }

    /**
     * Set and increment fields on one document, optionally inserting it when absent.
     *
     * @param array<string, mixed>|null $set
     * @param array<string, int|float>|null $inc
     * @return array<string, mixed> `updated`, `inserted` and `id`.
     */
    public function docUpdateOne(string $collection, string $id, ?array $set = null, ?array $inc = null, bool $upsert = false, ?string $database = null, ?string $txn = null): array
    {
        return self::map($this->document('UpdateOne', [
            'collection' => $collection,
            'id' => $id,
            'update' => self::updateBody($set, $inc),
            'upsert' => $upsert,
        ], $database, $txn)->json('UpdateOne'));
    }

    /**
     * Set and increment fields on every document a filter matches.
     *
     * @param array<string, mixed>|null $set
     * @param array<string, int|float>|null $inc
     * @return array<string, mixed> `matched` and `modified`.
     */
    public function docUpdateMany(string $collection, Filter $filter, ?array $set = null, ?array $inc = null, ?string $database = null, ?string $txn = null): array
    {
        return self::map($this->document('UpdateMany', [
            'collection' => $collection,
            'filter' => $filter,
            'update' => self::updateBody($set, $inc),
        ], $database, $txn)->json('UpdateMany'));
    }

    /** Delete one document by id. */
    public function docDelete(string $collection, string $id, ?string $database = null, ?string $txn = null): void
    {
        $this->document('Delete', ['collection' => $collection, 'id' => $id], $database, $txn);
    }

    /** Create an index on a field. */
    public function docCreateIndex(string $collection, string $indexName, string $field, bool $unique = false, ?string $database = null): void
    {
        $this->document('CreateIndex', [
            'collection' => $collection,
            'index_name' => $indexName,
            'field' => $field,
            'unique' => $unique,
        ], $database);
    }

    /** Drop an index by name. */
    public function docDropIndex(string $collection, string $indexName, ?string $database = null): void
    {
        $this->document('DropIndex', ['collection' => $collection, 'index_name' => $indexName], $database);
    }

    /**
     * The indexes on a collection.
     *
     * @return list<array<string, mixed>> `index_name`, `field` and `unique`.
     */
    public function docListIndexes(string $collection, ?string $database = null): array
    {
        return self::list($this->document('ListIndexes', ['collection' => $collection], $database)->json('ListIndexes'), 'indexes');
    }

    /**
     * Statistics about a collection.
     *
     * @return array<string, mixed>
     */
    public function docAnalyze(string $collection, ?string $database = null): array
    {
        return self::map($this->document('Analyze', ['collection' => $collection], $database)->json('Analyze'));
    }

    /**
     * Run an aggregation pipeline built from {@see Stage}.
     *
     * @param list<Stage> $pipeline
     * @return list<array<string, mixed>>
     */
    public function docAggregate(string $collection, array $pipeline, ?string $database = null, ?string $txn = null): array
    {
        foreach ($pipeline as $stage) {
            if (!$stage instanceof Stage) {
                throw new InvalidValueException(sprintf('a pipeline holds Stage values, got %s', get_debug_type($stage)));
            }
        }

        return $this->document('Aggregate', [
            'collection' => $collection,
            'pipeline' => array_values($pipeline),
        ], $database, $txn)->documents('Aggregate');
    }

    // ---- vectors -------------------------------------------------------------

    /** Create a collection. Its dimension and metric are fixed for its lifetime. */
    public function vectorCreateCollection(
        string $collection,
        int $dimension,
        VectorMetric|string $metric = VectorMetric::Cosine,
        VectorQuantization|string $quantization = VectorQuantization::None,
        ?string $database = null
    ): void {
        $this->vector('CreateCollection', [
            'collection' => $collection,
            'dimension' => $dimension,
            'metric' => Enums::value($metric, VectorMetric::class, 'metric'),
            'quantization' => Enums::value($quantization, VectorQuantization::class, 'quantization'),
        ], $database);
    }

    /** Drop a collection and every vector in it. */
    public function vectorDropCollection(string $collection, ?string $database = null): void
    {
        $this->vector('DropCollection', ['collection' => $collection], $database);
    }

    /**
     * Store a vector under an id, replacing whatever was there.
     *
     * Its length must equal the collection's dimension; a mismatch is refused,
     * not padded or truncated.
     *
     * @param list<int|float> $values
     * @param array<string, mixed>|null $metadata
     * @return string The id.
     */
    public function vectorUpsert(string $collection, string $id, array $values, ?array $metadata = null, ?string $database = null): string
    {
        $json = $this->vector('Upsert', [
            'collection' => $collection,
            'id' => $id,
            'vector' => self::numbers($values),
            'metadata' => Json::objectOrNull($metadata, 'metadata'),
        ], $database)->json('Upsert');

        return is_array($json) && is_string($json['id'] ?? null) ? $json['id'] : $id;
    }

    /**
     * One stored vector with its metadata; null when there is no such id.
     *
     * @return array<string, mixed>|null `id`, `vector` and `metadata`.
     */
    public function vectorGet(string $collection, string $id, ?string $database = null): ?array
    {
        $json = $this->vector('Get', ['collection' => $collection, 'id' => $id], $database)->json('Get');

        return is_array($json) ? $json : null;
    }

    /** Delete one vector. An absent id is not an error; a missing collection is. */
    public function vectorDelete(string $collection, string $id, ?string $database = null): void
    {
        $this->vector('Delete', ['collection' => $collection, 'id' => $id], $database);
    }

    /**
     * The `$topK` nearest vectors, best first. Higher scores are closer for every metric.
     *
     * @param list<int|float> $values
     * @param array<string, mixed>|null $filter Metadata fields that must match exactly.
     * @param array{offset?: int, include_metadata?: bool, max_distance?: float, ef_search?: int, exact?: bool, score_metric?: 'cosine'|'dot'|'l2'|'l1'|'linf', filter_strategy?: 'auto'|'graph'|'exact', using?: string, tenant?: string, namespace?: string, sparse?: array<string, mixed>, hybrid_alpha?: float, explain?: bool, score_expr?: string} $options
     *        The server's search options by their wire names; last, so a call that passes
     *        `$database` by position is unchanged.
     * @return list<array<string, mixed>> `id`, `score` and `metadata`.
     */
    public function vectorSearch(string $collection, array $values, int $topK, ?array $filter = null, ?string $database = null, array $options = []): array
    {
        return self::list($this->vector('Search', [
            'collection' => $collection,
            'vector' => self::numbers($values),
            'top_k' => $topK,
            'filter' => $filter === null || $filter === [] ? null : Json::object($filter, 'filter'),
        ] + $options, $database)->json('Search'), 'results');
    }

    /**
     * Every vector collection in the database.
     *
     * @return list<string>
     */
    public function vectorListCollections(?string $database = null): array
    {
        return self::list($this->request(['Vector' => 'ListCollections'], $database)->json('ListCollections'), 'collections');
    }

    /**
     * A collection's dimension, metric, quantization and size.
     *
     * @return array<string, mixed>
     */
    public function vectorDescribeCollection(string $collection, ?string $database = null): array
    {
        return self::map($this->vector('DescribeCollection', ['collection' => $collection], $database)->json('DescribeCollection'));
    }

    /**
     * A page of the vectors in a collection.
     *
     * @return array<string, mixed> `vectors`, `count`, `total` and `truncated`.
     */
    public function vectorListVectors(string $collection, ?int $limit = null, ?int $offset = null, ?string $database = null): array
    {
        return self::map($this->vector('ListVectors', [
            'collection' => $collection,
            'limit' => $limit,
            'offset' => $offset,
        ], $database)->json('ListVectors'));
    }

    // ---- graphs --------------------------------------------------------------

    /** Create a graph. */
    public function graphCreate(string $graph, ?string $database = null): void
    {
        $this->graph('CreateGraph', ['graph' => $graph], $database);
    }

    /** Drop a graph with its nodes and edges. */
    public function graphDrop(string $graph, ?string $database = null): void
    {
        $this->graph('DropGraph', ['graph' => $graph], $database);
    }

    /**
     * Every graph in the database.
     *
     * @return list<string>
     */
    public function graphList(?string $database = null): array
    {
        return self::list($this->request(['Graph' => 'ListGraphs'], $database)->json('ListGraphs'), 'graphs');
    }

    /**
     * Add a node, returning its id.
     *
     * @param list<string> $labels
     * @param array<string, mixed> $properties
     */
    public function graphAddNode(string $graph, string $id, array $labels = [], array $properties = [], ?string $database = null): string
    {
        $json = $this->graph('AddNode', [
            'graph' => $graph,
            'id' => $id,
            'labels' => array_values($labels),
            'properties' => Json::object($properties, 'properties'),
        ], $database)->json('AddNode');

        return is_array($json) && is_string($json['id'] ?? null) ? $json['id'] : $id;
    }

    /**
     * One node by id; null when there is no such node.
     *
     * @return array<string, mixed>|null `id`, `labels` and `properties`.
     */
    public function graphGetNode(string $graph, string $id, ?string $database = null): ?array
    {
        $json = $this->graph('GetNode', ['graph' => $graph, 'id' => $id], $database)->json('GetNode');

        return is_array($json) ? $json : null;
    }

    /** Delete a node and the edges that touch it. */
    public function graphDeleteNode(string $graph, string $id, ?string $database = null): void
    {
        $this->graph('DeleteNode', ['graph' => $graph, 'id' => $id], $database);
    }

    /**
     * Add an edge, returning its id.
     *
     * @param array<string, mixed> $properties
     */
    public function graphAddEdge(string $graph, string $id, string $from, string $to, string $label, array $properties = [], ?string $database = null): string
    {
        $json = $this->graph('AddEdge', [
            'graph' => $graph,
            'id' => $id,
            'from' => $from,
            'to' => $to,
            'label' => $label,
            'properties' => Json::object($properties, 'properties'),
        ], $database)->json('AddEdge');

        return is_array($json) && is_string($json['id'] ?? null) ? $json['id'] : $id;
    }

    /**
     * One edge by id; null when there is no such edge.
     *
     * @return array<string, mixed>|null `id`, `from`, `to`, `label` and `properties`.
     */
    public function graphGetEdge(string $graph, string $id, ?string $database = null): ?array
    {
        $json = $this->graph('GetEdge', ['graph' => $graph, 'id' => $id], $database)->json('GetEdge');

        return is_array($json) ? $json : null;
    }

    /** Delete one edge. */
    public function graphDeleteEdge(string $graph, string $id, ?string $database = null): void
    {
        $this->graph('DeleteEdge', ['graph' => $graph, 'id' => $id], $database);
    }

    /**
     * The nodes one hop away.
     *
     * @return list<array<string, mixed>> `node_id`, `edge_id`, `label` and `direction`.
     */
    public function graphNeighbors(
        string $graph,
        string $nodeId,
        GraphDirection|string $direction = GraphDirection::Outgoing,
        ?string $label = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        return self::list($this->graph('Neighbors', [
            'graph' => $graph,
            'node_id' => $nodeId,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'limit' => $limit,
        ], $database)->json('Neighbors'), 'neighbors');
    }

    /** How many edges touch a node. */
    public function graphDegree(string $graph, string $nodeId, GraphDirection|string $direction = GraphDirection::Outgoing, ?string $database = null): int
    {
        return self::int(self::map($this->graph('Degree', [
            'graph' => $graph,
            'node_id' => $nodeId,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
        ], $database)->json('Degree')), 'degree');
    }

    /**
     * A bounded breadth-first walk from a node.
     *
     * @return array<string, mixed> `nodes` (each with its `depth`), `count` and `truncated`.
     */
    public function graphTraverse(
        string $graph,
        string $start,
        GraphDirection|string $direction = GraphDirection::Outgoing,
        ?string $label = null,
        ?int $maxDepth = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        return self::map($this->graph('Traverse', [
            'graph' => $graph,
            'start' => $start,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'max_depth' => $maxDepth,
            'limit' => $limit,
        ], $database)->json('Traverse'));
    }

    /**
     * The path with the fewest hops. "No path" is `found: false`, not an error.
     *
     * @return array<string, mixed> `found`, `hops`, `node_path` and `edge_path`.
     */
    public function graphShortestPath(
        string $graph,
        string $from,
        string $to,
        GraphDirection|string $direction = GraphDirection::Outgoing,
        ?string $label = null,
        ?int $maxDepth = null,
        ?string $database = null
    ): array {
        return self::map($this->graph('ShortestPath', [
            'graph' => $graph,
            'from' => $from,
            'to' => $to,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'max_depth' => $maxDepth,
        ], $database)->json('ShortestPath'));
    }

    /**
     * The path with the least summed edge weight.
     *
     * @return array<string, mixed> `found`, `total_cost`, `node_path` and `edge_path`.
     */
    public function graphWeightedShortestPath(
        string $graph,
        string $from,
        string $to,
        GraphDirection|string $direction = GraphDirection::Outgoing,
        ?string $label = null,
        ?string $weightProperty = null,
        ?string $database = null
    ): array {
        return self::map($this->graph('WeightedShortestPath', [
            'graph' => $graph,
            'from' => $from,
            'to' => $to,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'weight_property' => $weightProperty,
        ], $database)->json('WeightedShortestPath'));
    }

    /**
     * A page of a graph's nodes.
     *
     * @return array<string, mixed> `nodes`, `count`, `total` and `truncated`.
     */
    public function graphListNodes(string $graph, ?int $limit = null, ?int $offset = null, ?string $database = null): array
    {
        return self::map($this->graph('ListNodes', ['graph' => $graph, 'limit' => $limit, 'offset' => $offset], $database)->json('ListNodes'));
    }

    /**
     * A page of a graph's edges.
     *
     * @return array<string, mixed> `edges`, `count`, `total` and `truncated`.
     */
    public function graphListEdges(string $graph, ?int $limit = null, ?int $offset = null, ?string $database = null): array
    {
        return self::map($this->graph('ListEdges', ['graph' => $graph, 'limit' => $limit, 'offset' => $offset], $database)->json('ListEdges'));
    }

    /**
     * Run a read-only Cypher query over a graph.
     *
     * @return array<string, mixed> `columns`, `rows`, `count` and `truncated`.
     */
    public function graphQuery(string $graph, string $cypher, ?string $database = null): array
    {
        return self::map($this->graph('Query', ['graph' => $graph, 'cypher' => $cypher], $database)->json('Query'));
    }

    // ---- LLM -----------------------------------------------------------------

    /**
     * Export the schema catalogue.
     *
     * @return mixed Text for `toon` and `markdown`, a decoded JSON value otherwise.
     */
    public function llmSchema(
        OutputFormat|string $format = OutputFormat::Toon,
        ?int $maxRows = null,
        bool $redactSensitive = true,
        bool $includeSchema = false,
        ?string $database = null
    ): mixed {
        return $this->request(['Llm' => ['Schema' => [
            'format' => Enums::value($format, OutputFormat::class, 'format'),
            'options' => self::llmOptions($maxRows, $redactSensitive, $includeSchema),
        ]]], $database)->rendered('Schema');
    }

    /**
     * Assemble a context bundle from read-only sources.
     *
     * @param list<LlmSource> $sources
     * @return mixed Text for `toon` and `markdown`, a decoded JSON value otherwise.
     */
    public function llmContext(
        array $sources,
        OutputFormat|string $format = OutputFormat::Toon,
        ?int $maxRows = null,
        bool $redactSensitive = true,
        bool $includeSchema = false,
        ?string $database = null
    ): mixed {
        if ($sources === []) {
            throw new InvalidValueException('a context bundle needs at least one source');
        }
        foreach ($sources as $source) {
            if (!$source instanceof LlmSource) {
                throw new InvalidValueException(sprintf('context sources are LlmSource values, got %s', get_debug_type($source)));
            }
        }

        return $this->request(['Llm' => ['Context' => [
            'sources' => array_values($sources),
            'format' => Enums::value($format, OutputFormat::class, 'format'),
            'options' => self::llmOptions($maxRows, $redactSensitive, $includeSchema),
        ]]], $database)->rendered('Context');
    }

    // ---- admin ---------------------------------------------------------------

    /** A round trip through authentication, routing and dispatch, not just the socket. */
    public function adminPing(?string $database = null): void
    {
        $this->request(['Admin' => 'Ping'], $database);
    }

    /**
     * What the server says about itself.
     *
     * @return array<string, mixed>
     */
    public function adminStatus(?string $database = null): array
    {
        $response = $this->request(['Admin' => 'Status'], $database);
        $message = $response->message();
        if ($message !== null) {
            return ['message' => $message];
        }

        return self::map($response->json('Status'));
    }

    // ---- internals -----------------------------------------------------------

    private function handshake(string $clientName, int $features): void
    {
        [$tag, $body] = $this->exchange(FrameTag::HELLO, [
            'protocol' => 'tricore',
            'version' => ['major' => 1, 'minor' => 0],
            'client' => $clientName,
            'features' => $features,
        ]);
        if ($tag === FrameTag::ERROR) {
            $this->failStream(self::errorText($body), self::errorCode($body));
        }
        if ($tag !== FrameTag::HELLO_OK) {
            $this->failStream(sprintf('expected HELLO_OK, got %s', FrameTag::name($tag)), ErrorCode::FRAME_TAG);
        }
        if (!is_array($body) || ($body['ok'] ?? null) !== true) {
            $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'the handshake was refused';
            $this->failStream($message, self::errorCode($body));
        }
        $this->grantedFeatures = is_int($body['features'] ?? null) ? $body['features'] : 0;
    }

    private function authenticate(string $user, string $secret): void
    {
        [$tag, $body] = $this->exchange(FrameTag::AUTH, [
            'username' => $user,
            'secret' => Wire::toByteList($secret),
        ]);
        if ($tag === FrameTag::ERROR) {
            $this->transport->close();

            throw new AuthenticationException(self::errorText($body), self::errorCode($body));
        }
        if ($tag !== FrameTag::AUTH_OK) {
            $this->failStream(sprintf('expected AUTH_OK, got %s', FrameTag::name($tag)), ErrorCode::FRAME_TAG);
        }
        // A refused login arrives as AUTH_OK carrying `ok: false`: the tag names
        // the answer's shape, the body is the verdict.
        if (!is_array($body) || ($body['ok'] ?? null) !== true) {
            $this->transport->close();

            throw new AuthenticationException(
                is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'authentication was refused',
                self::errorCode($body)
            );
        }
        $this->sessionId = is_string($body['session_id'] ?? null) ? $body['session_id'] : null;
    }

    /**
     * One frame out, one frame back. The transport closes itself on anything
     * that leaves the stream position unknown.
     *
     * @return array{0: int, 1: mixed}
     */
    private function exchange(int $tag, mixed $payload): array
    {
        try {
            $this->transport->send($tag, $payload);

            return $this->transport->receive();
        } catch (TriCoreException $e) {
            if ($this->isClosed()) {
                $this->transactionOpen = false;
            }

            throw $e;
        }
    }

    private function failStream(string $message, ?string $code = ErrorCode::PROTOCOL): never
    {
        $this->transport->close();
        $this->transactionOpen = false;

        throw new ProtocolException($message, $code);
    }

    private function nextRequestId(): string
    {
        $this->requestCounter++;

        return $this->lastRequestId = $this->requestPrefix . '-' . $this->requestCounter;
    }

    private function requireFeature(int $feature, string $name, string $what): void
    {
        if (!$this->hasFeature($feature)) {
            throw new FeatureNotGrantedException(
                sprintf('the server did not grant %s in the handshake, so this connection cannot use %s', $name, $what),
                ErrorCode::FEATURE_NOT_GRANTED
            );
        }
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    private function sqlBody(string $sql, array $params): array
    {
        $body = ['sql' => $sql];
        if ($params === []) {
            return $body;
        }
        $this->requireFeature(
            Features::SERVER_PARAMS,
            'SERVER_PARAMS',
            'server-side `?` parameters; this driver will not write values into the SQL text instead, '
            . 'because escaping and binding are not the same guarantee'
        );
        $body['params'] = Params::encode($params);

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionControl(string $keyword, ?string $database): array
    {
        try {
            $response = $this->request(['Sql' => ['Exec' => ['sql' => $keyword]]], $database);
        } catch (TriCoreException $e) {
            if ($keyword !== 'BEGIN') {
                $this->transactionOpen = false;
            }

            throw $e;
        }
        $outcome = self::map($response->json($keyword));
        // A BEGIN inside an open transaction opens a nested block, and the COMMIT or
        // ROLLBACK that ends it answers with `nested_depth`: the outer one is still open.
        $this->transactionOpen = $keyword === 'BEGIN' || array_key_exists('nested_depth', $outcome);

        return $outcome;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function cache(string $variant, array $body, ?string $database): Response
    {
        return $this->request(['Cache' => [$variant => $body]], $database);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function cacheJson(string $variant, array $body, ?string $database): array
    {
        return self::map($this->cache($variant, $body, $database)->json($variant));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function document(string $variant, array $body, ?string $database, ?string $txn = null): Response
    {
        return $this->request(['Document' => [$variant => $body]], $database, null, $txn);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function vector(string $variant, array $body, ?string $database): Response
    {
        return $this->request(['Vector' => [$variant => $body]], $database);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function graph(string $variant, array $body, ?string $database): Response
    {
        return $this->request(['Graph' => [$variant => $body]], $database);
    }

    /**
     * @return array{namespace: string, key: string}
     */
    private static function nk(string $namespace, string $key): array
    {
        return ['namespace' => $namespace, 'key' => $key];
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $json): array
    {
        return is_array($json) ? $json : [];
    }

    /**
     * @param array<string, mixed> $json
     * @return list<mixed>
     */
    private static function list(mixed $json, string $field): array
    {
        $value = is_array($json) ? ($json[$field] ?? []) : [];

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @param array<string, mixed> $json
     */
    private static function int(array $json, string $field): int
    {
        if (!is_int($json[$field] ?? null)) {
            throw new ProtocolException(sprintf('the server answered without an integer `%s`', $field), ErrorCode::PROTOCOL);
        }

        return $json[$field];
    }

    /**
     * @param array<mixed> $values
     * @return list<list<int>>
     */
    private static function byteList(array $values, string $name): array
    {
        if ($values === []) {
            throw new InvalidValueException(sprintf('%s must not be empty', $name));
        }
        $out = [];
        foreach (array_values($values) as $value) {
            $out[] = Wire::argument($value, $name . ' element');
        }

        return $out;
    }

    /**
     * Accept `field => value`, or a list of `[field, value]` pairs.
     *
     * @param array<mixed> $entries
     * @return list<array{0: list<int>, 1: list<int>}>
     */
    private static function pairs(array $entries, string $name): array
    {
        if ($entries === []) {
            throw new InvalidValueException(sprintf('%s must not be empty', $name));
        }
        $out = [];
        $isPairList = array_is_list($entries);
        if ($isPairList && !is_array($entries[0])) {
            // A plain list would otherwise become the fields "0", "1", ...
            throw new InvalidValueException(sprintf('%s must be field => value, or a list of [field, value] pairs', $name));
        }
        foreach ($entries as $field => $value) {
            if ($isPairList) {
                if (!is_array($value) || count($value) !== 2 || !array_is_list($value)) {
                    throw new InvalidValueException(sprintf('each %s entry must be a [field, value] pair', $name));
                }
                [$field, $value] = $value;
            }
            // PHP turns a numeric-string key into an int; the field is still its text.
            $out[] = [
                Wire::argument(is_int($field) ? (string) $field : $field, $name . ' field'),
                Wire::argument($value, $name . ' value'),
            ];
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function binaries(mixed $values, string $what): array
    {
        if (!is_array($values)) {
            return [];
        }
        $out = [];
        foreach ($values as $value) {
            $out[] = Wire::fromByteList($value, $what);
        }

        return $out;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private static function bytePairs(mixed $pairs, string $what): array
    {
        if (!is_array($pairs)) {
            return [];
        }
        $out = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || count($pair) !== 2) {
                throw new ProtocolException(sprintf('%s answered with a malformed field pair', $what), ErrorCode::PROTOCOL);
            }
            $out[] = [Wire::fromByteList($pair[0], $what), Wire::fromByteList($pair[1], $what)];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $json
     * @return list<StreamEntry>
     */
    private static function streamEntries(array $json): array
    {
        $entries = $json['entries'] ?? [];
        if (!is_array($entries)) {
            return [];
        }
        $out = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null)) {
                throw new ProtocolException('a stream entry arrived without an id', ErrorCode::PROTOCOL);
            }
            $out[] = new StreamEntry($entry['id'], self::bytePairs($entry['fields'] ?? [], 'stream entry'));
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $set
     * @param array<string, int|float>|null $inc
     */
    private static function updateBody(?array $set, ?array $inc): object
    {
        $body = new \stdClass();
        if ($set !== null && $set !== []) {
            $body->set = Json::object($set, 'set');
        }
        if ($inc !== null && $inc !== []) {
            $body->inc = Json::object($inc, 'inc');
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private static function llmOptions(?int $maxRows, bool $redactSensitive, bool $includeSchema): array
    {
        return [
            'max_rows' => $maxRows,
            'redact_sensitive' => $redactSensitive,
            'include_schema' => $includeSchema,
        ];
    }

    /**
     * @param array<mixed> $values
     * @return list<float>
     */
    private static function numbers(array $values): array
    {
        $out = [];
        foreach (array_values($values) as $i => $value) {
            if (!is_int($value) && !is_float($value)) {
                throw new InvalidValueException(sprintf('vector component #%d is %s, not a number', $i + 1, get_debug_type($value)));
            }
            if (!is_finite((float) $value)) {
                throw new InvalidValueException(sprintf('vector component #%d is not a finite number', $i + 1));
            }
            $out[] = (float) $value;
        }

        return $out;
    }

    private static function errorText(mixed $body): string
    {
        if (is_array($body)) {
            foreach (['message', 'error'] as $field) {
                if (is_string($body[$field] ?? null)) {
                    return $body[$field];
                }
            }

            return Json::encode($body);
        }

        return is_string($body) ? $body : 'the server refused the frame';
    }

    private static function errorCode(mixed $body): ?string
    {
        return is_array($body) && is_string($body['code'] ?? null) && $body['code'] !== '' ? $body['code'] : null;
    }
}
