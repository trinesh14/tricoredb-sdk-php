<?php

declare(strict_types=1);

namespace TriCoreDb;

use TriCoreDb\Internal\Wire;

/**
 * Builders for the cache operations a pipeline, a transaction or a script runs.
 * Each is the operation exactly as it would be sent alone.
 *
 * ```php
 * $db->cachePipeline([CacheOp::set('sessions', 'abc', 'ada'), CacheOp::get('sessions', 'abc')]);
 * ```
 */
final class CacheOp
{
    private function __construct()
    {
    }

    /** A liveness check. */
    public static function ping(): string
    {
        return 'Ping';
    }

    /**
     * Any cache operation by its server name, with its fields as the server names
     * them. Byte fields are lists of byte values.
     *
     * @param array<string, mixed> $body
     * @return array<string, array<string, mixed>>
     */
    public static function raw(string $variant, array $body): array
    {
        return [$variant => $body];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function set(string $namespace, string $key, string|Bytes $value, ?int $ttlMs = null): array
    {
        return self::raw('Set', [
            'namespace' => $namespace,
            'key' => $key,
            'value' => Wire::toByteList($value),
            'ttl_ms' => $ttlMs,
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function get(string $namespace, string $key): array
    {
        return self::raw('Get', ['namespace' => $namespace, 'key' => $key]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function delete(string $namespace, string $key): array
    {
        return self::raw('Delete', ['namespace' => $namespace, 'key' => $key]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function exists(string $namespace, string $key): array
    {
        return self::raw('Exists', ['namespace' => $namespace, 'key' => $key]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function incr(string $namespace, string $key, int $by = 1): array
    {
        return self::raw('Incr', ['namespace' => $namespace, 'key' => $key, 'by' => $by]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function expire(string $namespace, string $key, int $ttlMs): array
    {
        return self::raw('Expire', ['namespace' => $namespace, 'key' => $key, 'ttl_ms' => $ttlMs]);
    }
}
