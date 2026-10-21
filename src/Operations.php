<?php

declare(strict_types=1);

namespace TriCoreDb;

use TriCoreDb\Exception\InvalidValueException;
use TriCoreDb\Exception\ProtocolException;
use TriCoreDb\Internal\Enums;
use TriCoreDb\Internal\Json;
use TriCoreDb\Internal\Wire;

/**
 * The operations added for server 0.1.0-rc.3, as methods of {@see Client}.
 *
 * Every one needs a server at 0.1.0-rc.3 or later; an older server does not know
 * the operation and answers it with an error. A result with one meaningful field
 * comes back as that value; a larger one comes back as the server's own JSON
 * object, with the server's field names.
 *
 * @internal Use these through {@see Client}; the trait itself is not part of the API.
 */
trait Operations
{
    // ---- cache -----------------------------------------------------------------

    /**
     * Store a value that answers as fresh for the given time and as stale after it, until
     * its TTL (if any) ends. Returns the instant, in Unix milliseconds, it stops being
     * fresh.
     */
    public function cacheSetFresh(
        string $namespace,
        string $key,
        string|Bytes $value,
        int $freshMs,
        ?int $ttlMs = null,
        ?string $database = null
    ): int {
        $response = $this->operation('Cache', 'SetFresh', [
            'namespace' => $namespace,
            'key' => $key,
            'value' => Wire::argument($value, 'value'),
            'fresh_ms' => $freshMs,
            'ttl_ms' => $ttlMs,
        ], $database);

        return self::int(self::map($response->json('SetFresh')), 'freshUntilMs');
    }

    /**
     * Read with stale-while-revalidate and stampede protection. The state is `fresh`,
     * `stale` (with `refresh` true for the one caller holding the refresh lease), `missing`
     * (a cached absence) or `miss` (with `lease` true for the one caller that should compute
     * the value).
     *
     * @return array<string, mixed> `state`, plus `value` (raw bytes), `refresh`, `lease` and `retryAfterMs` when they apply
     */
    public function cacheGetFresh(string $namespace, string $key, string $owner, int $leaseMs, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'GetFresh', [
            'namespace' => $namespace,
            'key' => $key,
            'owner' => $owner,
            'lease_ms' => $leaseMs,
        ], $database);

        return self::freshRead(self::map($response->json('GetFresh')));
    }

    /**
     * Negative caching: remember for the given time that the source has no value for the
     * key.
     */
    public function cacheSetMissing(string $namespace, string $key, int $ttlMs, ?string $database = null): void
    {
        $this->operation('Cache', 'SetMissing', [
            'namespace' => $namespace,
            'key' => $key,
            'ttl_ms' => $ttlMs,
        ], $database);
    }

    /**
     * Cache warming: write the entries that are not already cached, leaving live values
     * alone. Answers `written` and `alreadyCached`.
     *
     * @param array<string, string|Bytes> $entries
     * @return array<string, mixed>
     */
    public function cacheWarm(string $namespace, array $entries, ?int $ttlMs = null, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'Warm', [
            'namespace' => $namespace,
            'entries' => self::cacheEntries($entries),
            'ttl_ms' => $ttlMs,
        ], $database);

        return self::map($response->json('Warm'));
    }

    /**
     * Read many values in one request. One result per requested key, in order, with null
     * where the key is absent or expired. Not a snapshot.
     *
     * @param list<string> $keys
     * @return list<string|null>
     */
    public function cacheMGet(string $namespace, array $keys, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'MGet', [
            'namespace' => $namespace,
            'keys' => array_values($keys),
        ], $database);

        return self::cacheValues($response, 'MGet');
    }

    /**
     * Write many values as one batch, all with the same optional TTL. A repeated key is
     * refused. Returns how many were written.
     *
     * @param array<string, string|Bytes> $entries
     */
    public function cacheMSet(string $namespace, array $entries, ?int $ttlMs = null, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'MSet', [
            'namespace' => $namespace,
            'entries' => self::cacheEntries($entries),
            'ttl_ms' => $ttlMs,
        ], $database);

        return self::int(self::map($response->json('MSet')), 'set');
    }

    /**
     * Write a value under a condition, with explicit control over the TTL. False means the
     * condition was not met, not that anything failed.
     */
    public function cacheSetIf(
        string $namespace,
        string $key,
        string|Bytes $value,
        SetCondition|string $condition = SetCondition::Always,
        ?CacheExpiry $expiry = null,
        ?string $database = null
    ): bool {
        $response = $this->operation('Cache', 'SetIf', [
            'namespace' => $namespace,
            'key' => $key,
            'value' => Wire::argument($value, 'value'),
            'condition' => Enums::value($condition, SetCondition::class, 'condition'),
            'expiry' => $expiry ?? CacheExpiry::clear(),
        ], $database);

        return (self::map($response->json('SetIf'))['set'] ?? false) === true;
    }

    /**
     * Add scored members to a sorted set, or re-score ones already there. Answers `added`
     * and `updated`. A NaN score is refused.
     *
     * @param array<string, float|int> $members
     * @return array<string, mixed>
     */
    public function cacheZAdd(string $namespace, string $key, array $members, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'ZAdd', [
            'namespace' => $namespace,
            'key' => $key,
            'members' => self::scoredMembers($members),
        ], $database);

        return self::map($response->json('ZAdd'));
    }

    /**
     * Remove members from a sorted set, returning how many were present.
     *
     * @param list<string|Bytes> $members
     */
    public function cacheZRem(string $namespace, string $key, array $members, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'ZRem', [
            'namespace' => $namespace,
            'key' => $key,
            'members' => self::byteList($members, 'members'),
        ], $database);

        return self::int(self::map($response->json('ZRem')), 'removed');
    }

    /**
     * The score of one member, or null when it is not in the set.
     */
    public function cacheZScore(string $namespace, string $key, string|Bytes $member, ?string $database = null): ?float
    {
        $response = $this->operation('Cache', 'ZScore', [
            'namespace' => $namespace,
            'key' => $key,
            'member' => Wire::argument($member, 'member'),
        ], $database);

        return self::floatOrNull(self::map($response->json('ZScore')), 'score');
    }

    /**
     * How many members a sorted set holds.
     */
    public function cacheZCard(string $namespace, string $key, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'ZCard', [
            'namespace' => $namespace,
            'key' => $key,
        ], $database);

        return self::int(self::map($response->json('ZCard')), 'cardinality');
    }

    /**
     * A member's position in the ordering, or null when it is absent. `$rev` counts from the
     * high-scoring end.
     */
    public function cacheZRank(string $namespace, string $key, string|Bytes $member, bool $rev = false, ?string $database = null): ?int
    {
        $response = $this->operation('Cache', 'ZRank', [
            'namespace' => $namespace,
            'key' => $key,
            'member' => Wire::argument($member, 'member'),
            'rev' => $rev,
        ], $database);

        return self::intOrNull(self::map($response->json('ZRank')), 'rank');
    }

    /**
     * Members by rank, `start..=stop` inclusive. Negative indices count from the end, so `0,
     * -1` is the whole set.
     *
     * @return list<string>|list<array{0: string, 1: float}> Members as raw bytes, or `[member, score]` pairs when read with scores.
     */
    public function cacheZRange(
        string $namespace,
        string $key,
        int $start,
        int $stop,
        bool $rev = false,
        bool $withScores = false,
        ?string $database = null
    ): array {
        $response = $this->operation('Cache', 'ZRange', [
            'namespace' => $namespace,
            'key' => $key,
            'start' => $start,
            'stop' => $stop,
            'rev' => $rev,
            'with_scores' => $withScores,
        ], $database);

        return self::sortedMembers(self::map($response->json('ZRange')));
    }

    /**
     * Members by score, between two bounds. `$limit` is `(offset, count)`, applied after the
     * range is selected.
     *
     * @param array{0: int, 1: int}|null $limit
     * @return list<string>|list<array{0: string, 1: float}> Members as raw bytes, or `[member, score]` pairs when read with scores.
     */
    public function cacheZRangeByScore(
        string $namespace,
        string $key,
        ScoreBound|float|int $min,
        ScoreBound|float|int $max,
        bool $rev = false,
        bool $withScores = false,
        ?array $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Cache', 'ZRangeByScore', [
            'namespace' => $namespace,
            'key' => $key,
            'min' => ScoreBound::of($min),
            'max' => ScoreBound::of($max),
            'rev' => $rev,
            'with_scores' => $withScores,
            'limit' => self::intPair($limit, 'limit'),
        ], $database);

        return self::sortedMembers(self::map($response->json('ZRangeByScore')));
    }

    /**
     * Add to a member's score, creating it at that score when absent. Returns the resulting
     * score.
     */
    public function cacheZIncrBy(string $namespace, string $key, string|Bytes $member, float $by, ?string $database = null): float
    {
        $response = $this->operation('Cache', 'ZIncrBy', [
            'namespace' => $namespace,
            'key' => $key,
            'member' => Wire::argument($member, 'member'),
            'by' => $by,
        ], $database);

        return (float) self::floatOrNull(self::map($response->json('ZIncrBy')), 'score');
    }

    /**
     * Take a lease on a lock, or refresh one already held by `$owner`. Answers `acquired`,
     * `token` (a fencing token that strictly increases with every acquisition and is never
     * reused), `holder` and `expiresAtMs`.
     *
     * @return array<string, mixed>
     */
    public function cacheLockAcquire(string $namespace, string $key, string $owner, int $ttlMs, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'LockAcquire', [
            'namespace' => $namespace,
            'key' => $key,
            'owner' => $owner,
            'ttl_ms' => $ttlMs,
        ], $database);

        return self::map($response->json('LockAcquire'));
    }

    /**
     * Extend a lease the caller still holds. Answers `renewed`, `token` and `expiresAtMs`.
     * Refused once the lease has lapsed, even if nobody else has taken the lock since.
     *
     * @return array<string, mixed>
     */
    public function cacheLockRenew(string $namespace, string $key, string $owner, int $ttlMs, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'LockRenew', [
            'namespace' => $namespace,
            'key' => $key,
            'owner' => $owner,
            'ttl_ms' => $ttlMs,
        ], $database);

        return self::map($response->json('LockRenew'));
    }

    /**
     * Give up a lock. Only the current, live holder can release it.
     */
    public function cacheLockRelease(string $namespace, string $key, string $owner, ?string $database = null): bool
    {
        $response = $this->operation('Cache', 'LockRelease', [
            'namespace' => $namespace,
            'key' => $key,
            'owner' => $owner,
        ], $database);

        return (self::map($response->json('LockRelease'))['released'] ?? false) === true;
    }

    /**
     * Set one bit of a string value, growing it with zero bytes if needed. Returns the bit's
     * old value. Bits are numbered from the most significant bit of byte 0.
     */
    public function cacheSetBit(string $namespace, string $key, int $offset, bool $value, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'SetBit', [
            'namespace' => $namespace,
            'key' => $key,
            'offset' => $offset,
            'value' => $value,
        ], $database);

        return self::int(self::map($response->json('SetBit')), 'previous');
    }

    /**
     * Read one bit. Past the end of the value, and on a missing key, every bit is 0.
     */
    public function cacheGetBit(string $namespace, string $key, int $offset, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'GetBit', [
            'namespace' => $namespace,
            'key' => $key,
            'offset' => $offset,
        ], $database);

        return self::int(self::map($response->json('GetBit')), 'bit');
    }

    /**
     * Count the set bits, optionally within a byte range `(start, end)` with signed indices.
     *
     * @param array{0: int, 1: int}|null $range
     */
    public function cacheBitCount(string $namespace, string $key, ?array $range = null, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'BitCount', [
            'namespace' => $namespace,
            'key' => $key,
            'range' => self::intPair($range, 'range'),
        ], $database);

        return self::int(self::map($response->json('BitCount')), 'count');
    }

    /**
     * The position of the first bit equal to `$bit`, optionally within a byte range, or -1
     * when there is none.
     *
     * @param array{0: int, 1: int}|null $range
     */
    public function cacheBitPos(string $namespace, string $key, bool $bit, ?array $range = null, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'BitPos', [
            'namespace' => $namespace,
            'key' => $key,
            'bit' => $bit,
            'range' => self::intPair($range, 'range'),
        ], $database);

        return self::int(self::map($response->json('BitPos')), 'position');
    }

    /**
     * Combine several values bitwise and store the result at `$dest`. Returns the result's
     * size in bytes.
     *
     * @param list<string> $keys
     */
    public function cacheBitOp(string $namespace, BitOp|string $op, string $dest, array $keys, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'BitOp', [
            'namespace' => $namespace,
            'op' => Enums::value($op, BitOp::class, 'op'),
            'dest' => $dest,
            'keys' => array_values($keys),
        ], $database);

        return self::int(self::map($response->json('BitOp')), 'length');
    }

    /**
     * Add elements to a HyperLogLog, creating it when absent. Returns whether the estimate
     * may have moved.
     *
     * @param list<string|Bytes> $elements
     */
    public function cachePfAdd(string $namespace, string $key, array $elements, ?string $database = null): bool
    {
        $response = $this->operation('Cache', 'PfAdd', [
            'namespace' => $namespace,
            'key' => $key,
            'elements' => self::byteList($elements, 'elements'),
        ], $database);

        return (self::map($response->json('PfAdd'))['changed'] ?? false) === true;
    }

    /**
     * Estimated number of distinct elements. With several keys, the estimate is of their
     * union.
     *
     * @param list<string> $keys
     */
    public function cachePfCount(string $namespace, array $keys, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'PfCount', [
            'namespace' => $namespace,
            'keys' => array_values($keys),
        ], $database);

        return self::int(self::map($response->json('PfCount')), 'count');
    }

    /**
     * Merge several HyperLogLogs into `$dest`, which is included as a source when it already
     * exists.
     *
     * @param list<string> $sources
     */
    public function cachePfMerge(string $namespace, string $dest, array $sources, ?string $database = null): void
    {
        $this->operation('Cache', 'PfMerge', [
            'namespace' => $namespace,
            'dest' => $dest,
            'sources' => array_values($sources),
        ], $database);
    }

    /**
     * Atomically pop an element from one end of `$source` and push it onto one end of
     * `$destination`. Returns the element, or null when `$source` is empty.
     */
    public function cacheLMove(
        string $namespace,
        string $source,
        string $destination,
        ListEnd|string $from,
        ListEnd|string $to,
        ?string $database = null
    ): ?string {
        $response = $this->operation('Cache', 'LMove', [
            'namespace' => $namespace,
            'source' => $source,
            'destination' => $destination,
            'from' => Enums::value($from, ListEnd::class, 'from'),
            'to' => Enums::value($to, ListEnd::class, 'to'),
        ], $database);

        return $response->cacheValue('LMove');
    }

    /**
     * Set the absolute instant an existing live key dies. A deadline already passed deletes
     * the key. Answers `updated` and `deleted`.
     *
     * @return array<string, mixed>
     */
    public function cacheExpireAt(string $namespace, string $key, int $atMs, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'ExpireAt', [
            'namespace' => $namespace,
            'key' => $key,
            'at_ms' => $atMs,
        ], $database);

        return self::map($response->json('ExpireAt'));
    }

    /**
     * What this node's cache is doing: lookup hits and misses, the memory budget and the
     * eviction policy. Node-wide, not per database.
     *
     * @return array<string, mixed>
     */
    public function cacheStats(?string $database = null): array
    {
        $response = $this->operation('Cache', 'Stats', null, $database);

        return self::map($response->json('Stats'));
    }

    /**
     * Delete every cache key in this database, across every namespace. Returns how many keys
     * were removed.
     */
    public function cacheFlushDatabase(?string $database = null): int
    {
        $response = $this->operation('Cache', 'FlushDatabase', null, $database);

        return self::int(self::map($response->json('FlushDatabase')), 'cleared');
    }

    /**
     * Concatenate bytes onto what a key already holds, and return the new length. A missing
     * key is created; an existing key keeps its expiry.
     */
    public function cacheAppend(string $namespace, string $key, string|Bytes $value, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'Append', [
            'namespace' => $namespace,
            'key' => $key,
            'value' => Wire::argument($value, 'value'),
        ], $database);

        return self::int(self::map($response->json('Append')), 'length');
    }

    /**
     * Write only if the key still holds `$expected` (null: the key must be absent). A null
     * `$value` deletes the key. Answers `swapped`; on a mismatch, `current` holds the value
     * present when it is valid UTF-8, and `currentIsBinary` is true when it is not.
     *
     * @return array<string, mixed>
     */
    public function cacheCompareAndSwap(
        string $namespace,
        string $key,
        string|Bytes|null $expected,
        string|Bytes|null $value,
        ?int $ttlMs = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Cache', 'CompareAndSwap', [
            'namespace' => $namespace,
            'key' => $key,
            'expected' => $expected === null ? null : Wire::argument($expected, 'expected'),
            'value' => $value === null ? null : Wire::argument($value, 'value'),
            'ttl_ms' => $ttlMs,
        ], $database);

        return self::map($response->json('CompareAndSwap'));
    }

    /**
     * Read a key and delete it in one atomic step. Null when the key was absent or expired.
     */
    public function cacheGetDel(string $namespace, string $key, ?string $database = null): ?string
    {
        $response = $this->operation('Cache', 'GetDel', [
            'namespace' => $namespace,
            'key' => $key,
        ], $database);

        return $response->cacheValue('GetDel');
    }

    /**
     * Write a value and return the one it replaced, atomically. Any TTL on the old value is
     * dropped.
     */
    public function cacheGetSet(string $namespace, string $key, string|Bytes $value, ?int $ttlMs = null, ?string $database = null): ?string
    {
        $response = $this->operation('Cache', 'GetSet', [
            'namespace' => $namespace,
            'key' => $key,
            'value' => Wire::argument($value, 'value'),
            'ttl_ms' => $ttlMs,
        ], $database);

        return $response->cacheValue('GetSet');
    }

    /**
     * Read a key and change its expiry in the same atomic step. The value itself is never
     * modified.
     */
    public function cacheGetEx(string $namespace, string $key, CacheExpiry $expiry, ?string $database = null): ?string
    {
        $response = $this->operation('Cache', 'GetEx', [
            'namespace' => $namespace,
            'key' => $key,
            'expiry' => $expiry,
        ], $database);

        return $response->cacheValue('GetEx');
    }

    /**
     * Keep only the inclusive index range of a list, dropping everything outside it. Answers
     * `length` and `removed`.
     *
     * @return array<string, mixed>
     */
    public function cacheLTrim(string $namespace, string $key, int $start, int $stop, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'LTrim', [
            'namespace' => $namespace,
            'key' => $key,
            'start' => $start,
            'stop' => $stop,
        ], $database);

        return self::map($response->json('LTrim'));
    }

    /**
     * Every member of every named set, without duplicates. A missing key is the empty set.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function cacheSUnion(string $namespace, array $keys, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'SUnion', [
            'namespace' => $namespace,
            'keys' => array_values($keys),
        ], $database);

        return self::binaries(self::map($response->json('SUnion'))['members'] ?? null, 'SUnion');
    }

    /**
     * The members present in every named set.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function cacheSInter(string $namespace, array $keys, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'SInter', [
            'namespace' => $namespace,
            'keys' => array_values($keys),
        ], $database);

        return self::binaries(self::map($response->json('SInter'))['members'] ?? null, 'SInter');
    }

    /**
     * The members of the first set that are in none of the rest.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function cacheSDiff(string $namespace, array $keys, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'SDiff', [
            'namespace' => $namespace,
            'keys' => array_values($keys),
        ], $database);

        return self::binaries(self::map($response->json('SDiff'))['members'] ?? null, 'SDiff');
    }

    /**
     * Random members of a set, without removing them. No count: at most one. A positive
     * count: up to that many distinct members. A negative count: exactly that many, repeats
     * allowed.
     *
     * @return list<string>
     */
    public function cacheSRandMember(string $namespace, string $key, ?int $count = null, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'SRandMember', [
            'namespace' => $namespace,
            'key' => $key,
            'count' => $count,
        ], $database);

        return self::binaries(self::map($response->json('SRandMember'))['members'] ?? null, 'SRandMember');
    }

    /**
     * Add to one hash field, atomically, returning its new value. A missing field starts at
     * zero.
     */
    public function cacheHIncrBy(string $namespace, string $key, string|Bytes $field, int $by, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'HIncrBy', [
            'namespace' => $namespace,
            'key' => $key,
            'field' => Wire::argument($field, 'field'),
            'by' => $by,
        ], $database);

        return self::int(self::map($response->json('HIncrBy')), 'value');
    }

    /**
     * Run cache operations in order in one round trip, each exactly as if it had been sent
     * alone. A failing operation does not stop the rest.
     *
     * @param list<mixed> $ops
     * @return list<array<string, mixed>> One per operation: `['ok' => data]` or `['error' => message]`.
     */
    public function cachePipeline(array $ops, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'Pipeline', [
            'ops' => array_values($ops),
        ], $database);

        return self::list($response->json('Pipeline'), 'results');
    }

    /**
     * Run cache operations in order holding the cache write lock, so no other writer
     * interleaves with them. Every operation's inputs are checked before any runs; after
     * that there is no rollback.
     *
     * @param list<mixed> $ops
     * @return list<array<string, mixed>> One per operation: `['ok' => data]` or `['error' => message]`.
     */
    public function cacheTransaction(array $ops, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'Transaction', [
            'ops' => array_values($ops),
        ], $database);

        return self::list($response->json('Transaction'), 'results');
    }

    /**
     * Store a script: operations run as one transaction, where any string (or value) written
     * `$1`, `$2`, ... is replaced by that argument at run time. Loading the same name again
     * replaces it.
     *
     * @param list<mixed> $ops
     */
    public function cacheScriptLoad(string $name, array $ops, ?string $database = null): void
    {
        $this->operation('Cache', 'ScriptLoad', [
            'name' => $name,
            'ops' => array_values($ops),
        ], $database);
    }

    /**
     * Run a stored script with these arguments as one transaction.
     *
     * @param list<string> $args
     * @return list<array<string, mixed>> One per operation: `['ok' => data]` or `['error' => message]`.
     */
    public function cacheScriptRun(string $name, array $args = [], ?string $database = null): array
    {
        $response = $this->operation('Cache', 'ScriptRun', [
            'name' => $name,
            'args' => array_values($args),
        ], $database);

        return self::list($response->json('ScriptRun'), 'results');
    }

    /**
     * The most frequently addressed keys on this node since it started, with estimated
     * counts. The server must be configured with `[cache] hot_keys` above zero; otherwise it
     * refuses.
     *
     * @return array<string, mixed>
     */
    public function cacheHotKeys(?int $limit = null, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'HotKeys', [
            'limit' => $limit,
        ], $database);

        return self::map($response->json('HotKeys'));
    }

    /**
     * Delete every expired cache key in this database now, rather than leaving it to
     * compaction. Returns how many went.
     */
    public function cachePurgeExpired(?string $database = null): int
    {
        $response = $this->operation('Cache', 'PurgeExpired', null, $database);

        return self::int(self::map($response->json('PurgeExpired')), 'purged');
    }

    /**
     * Pop the head of the first non-empty list among `$keys`, waiting up to the timeout for
     * one to receive an element. Null when the wait ran out.
     *
     * @param list<string> $keys
     * @return array{0: string, 1: string}|null `[key, value]`, or null when the wait ran out
     */
    public function cacheBLPop(string $namespace, array $keys, int $timeoutMs, ?string $database = null): ?array
    {
        $response = $this->operation('Cache', 'BLPop', [
            'namespace' => $namespace,
            'keys' => array_values($keys),
            'timeout_ms' => $timeoutMs,
        ], $database);

        return self::popped($response, 'BLPop');
    }

    /**
     * Pop the tail of the first non-empty list among `$keys`, waiting up to the timeout for
     * one to receive an element. Null when the wait ran out.
     *
     * @param list<string> $keys
     * @return array{0: string, 1: string}|null `[key, value]`, or null when the wait ran out
     */
    public function cacheBRPop(string $namespace, array $keys, int $timeoutMs, ?string $database = null): ?array
    {
        $response = $this->operation('Cache', 'BRPop', [
            'namespace' => $namespace,
            'keys' => array_values($keys),
            'timeout_ms' => $timeoutMs,
        ], $database);

        return self::popped($response, 'BRPop');
    }

    /**
     * Cap a namespace at `$maxKeys` live keys and `$maxBytes` of values. A write that would
     * pass either is refused. Both absent removes the limit.
     *
     * @return array<string, mixed>
     */
    public function cacheSetNamespaceLimit(string $namespace, ?int $maxKeys = null, ?int $maxBytes = null, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'SetNamespaceLimit', [
            'namespace' => $namespace,
            'max_keys' => $maxKeys,
            'max_bytes' => $maxBytes,
        ], $database);

        return self::map($response->json('SetNamespaceLimit'));
    }

    /**
     * A namespace's limit and what it holds now: `max_keys`, `max_bytes`, `keys` and
     * `bytes`.
     *
     * @return array<string, mixed>
     */
    public function cacheGetNamespaceLimit(string $namespace, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'GetNamespaceLimit', [
            'namespace' => $namespace,
        ], $database);

        return self::map($response->json('GetNamespaceLimit'));
    }

    /**
     * Append a message to a channel, returning the id it was given.
     */
    public function cachePublish(string $channel, string $message, ?string $database = null): int
    {
        $response = $this->operation('Cache', 'Publish', [
            'channel' => $channel,
            'message' => $message,
        ], $database);

        return self::int(self::map($response->json('Publish')), 'id');
    }

    /**
     * The messages after id `$after` on these channels (a trailing `*` is a pattern).
     * Answers `messages` and `next`, the id to pass as `$after` next time.
     *
     * @param list<string> $channels
     * @return array<string, mixed>
     */
    public function cachePoll(array $channels, int $after = 0, int $limit = 100, ?string $database = null): array
    {
        $response = $this->operation('Cache', 'Poll', [
            'channels' => array_values($channels),
            'after' => $after,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('Poll'));
    }

    // ---- documents -------------------------------------------------------------

    /**
     * Swap a document's whole body for a new one: afterwards the stored body is exactly
     * `$document`, plus `_id`. With `$upsert`, a missing document is created rather than
     * refused. Answers `$id`, `replaced`, `inserted` and, when asked for, `$document`.
     *
     * @param array<string, mixed>|object $document
     * @return array<string, mixed>
     */
    public function docReplace(
        string $collection,
        string $id,
        array|object $document,
        bool $upsert = false,
        ReturnDocument|string $returnDocument = ReturnDocument::None,
        ?int $expectedVersion = null,
        ?string $txn = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Document', 'Replace', [
            'collection' => $collection,
            'id' => $id,
            'document' => Json::object($document, 'document'),
            'upsert' => $upsert,
            'return' => Enums::value($returnDocument, ReturnDocument::class, 'returnDocument'),
            'expected_version' => $expectedVersion,
        ], $database, $txn);

        return self::map($response->json('Replace'));
    }

    /**
     * Insert several documents as one atomic batch: either every document lands or none
     * does. Each document's id is its own `_id` when it carries one, and is generated
     * otherwise. Returns the ids, in order.
     *
     * @param list<array<string, mixed>> $documents
     * @return list<string>
     */
    public function docInsertMany(string $collection, array $documents, ?string $txn = null, ?string $database = null): array
    {
        $response = $this->operation('Document', 'InsertMany', [
            'collection' => $collection,
            'documents' => array_values($documents),
        ], $database, $txn);

        return self::list($response->json('InsertMany'), 'ids');
    }

    /**
     * Delete every document a filter matches, returning how many went.
     */
    public function docDeleteMany(string $collection, Filter $filter, ?string $txn = null, ?string $database = null): int
    {
        $response = $this->operation('Document', 'DeleteMany', [
            'collection' => $collection,
            'filter' => $filter,
        ], $database, $txn);

        return self::int(self::map($response->json('DeleteMany')), 'deleted');
    }

    /**
     * Move a collection, with its documents and indexes, to a new name. Refused when the new
     * name already exists.
     */
    public function docRenameCollection(string $collection, string $to, ?string $database = null): void
    {
        $this->operation('Document', 'RenameCollection', [
            'collection' => $collection,
            'to' => $to,
        ], $database);
    }

    /**
     * Delete the documents a TTL index says have expired, now. Returns how many went.
     */
    public function docPurgeExpired(string $collection, ?string $database = null): int
    {
        $response = $this->operation('Document', 'PurgeExpired', [
            'collection' => $collection,
        ], $database);

        return self::int(self::map($response->json('PurgeExpired')), 'purged');
    }

    /**
     * Run a find and describe how it ran instead of returning its documents: the plan, the
     * index, why it scanned, the estimate, records examined and returned, and the time
     * taken.
     *
     * @param list<array<string, mixed>> $sort
     * @return array<string, mixed>
     */
    public function docExplain(
        string $collection,
        ?Filter $filter = null,
        ?int $limit = null,
        array $sort = [],
        ?int $skip = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Document', 'Explain', [
            'collection' => $collection,
            'filter' => $filter ?? Filter::all(),
            'limit' => $limit,
            'sort' => array_values($sort),
            'skip' => $skip,
        ], $database);

        return self::map($response->json('Explain'));
    }

    /**
     * Open a document transaction spanning requests, returning its id. Each later call given
     * that id as `txn` reads and writes inside it, seeing its own writes and nobody else's
     * since it began. Snapshot isolation, or serializable.
     */
    public function docBeginTransaction(bool $serializable = false, ?string $database = null): string
    {
        $response = $this->operation('Document', 'BeginTransaction', [
            'serializable' => $serializable,
        ], $database);

        return (string) (self::map($response->json('BeginTransaction'))['txn'] ?? '');
    }

    /**
     * Commit a document transaction: every write lands as one atomic batch, or a conflict is
     * returned and nothing lands.
     *
     * @return array<string, mixed>
     */
    public function docCommitTransaction(string $txn, ?string $database = null): array
    {
        $response = $this->operation('Document', 'CommitTransaction', null, $database, $txn);

        return self::map($response->json('CommitTransaction'));
    }

    /**
     * Discard a document transaction.
     */
    public function docRollbackTransaction(string $txn, ?string $database = null): void
    {
        $this->operation('Document', 'RollbackTransaction', null, $database, $txn);
    }

    /**
     * Rebuild one index from the stored documents. Answers `rebuilt`, `documents` and
     * `entries`.
     *
     * @return array<string, mixed>
     */
    public function docRebuildIndex(string $collection, string $indexName, ?string $database = null): array
    {
        $response = $this->operation('Document', 'RebuildIndex', [
            'collection' => $collection,
            'index_name' => $indexName,
        ], $database);

        return self::map($response->json('RebuildIndex'));
    }

    /**
     * Set a collection's options (`schema`, `defaults`, `versioned`), replacing any it had.
     * Refused when an existing document would break the new schema.
     *
     * @param array<string, mixed>|object $options
     * @return array<string, mixed>
     */
    public function docSetCollectionOptions(string $collection, array|object $options, ?string $database = null): array
    {
        $response = $this->operation('Document', 'SetCollectionOptions', [
            'collection' => $collection,
            'options' => Json::object($options, 'options'),
        ], $database);

        return self::map($response->json('SetCollectionOptions'));
    }

    /**
     * A collection's options.
     *
     * @return array<string, mixed>
     */
    public function docGetCollectionOptions(string $collection, ?string $database = null): array
    {
        $response = $this->operation('Document', 'GetCollectionOptions', [
            'collection' => $collection,
        ], $database);

        return self::map(self::map($response->json('GetCollectionOptions'))['options'] ?? null);
    }

    /**
     * Many inserts, updates, replaces and deletes on one collection, applied in order as one
     * atomic batch: every operation lands or none does. Answers `inserted`, `inserted_ids`,
     * `updated`, `upserted`, `replaced` and `deleted`.
     *
     * @param list<array<string, mixed>> $ops
     * @return array<string, mixed>
     */
    public function docBulkWrite(string $collection, array $ops, ?string $txn = null, ?string $database = null): array
    {
        $response = $this->operation('Document', 'BulkWrite', [
            'collection' => $collection,
            'ops' => array_values($ops),
        ], $database, $txn);

        return self::map($response->json('BulkWrite'));
    }

    // ---- vectors ---------------------------------------------------------------

    /**
     * Embed texts with the server's built-in embedder (deterministic feature hashing:
     * lexical, no model). Nothing is stored. Answers `vectors`, `sparse`, `embedder` and
     * `$dimension`.
     *
     * @param list<string> $texts
     * @return array<string, mixed>
     */
    public function vectorEmbed(array $texts, int $dimension, ?string $database = null): array
    {
        $response = $this->operation('Vector', 'Embed', [
            'texts' => array_values($texts),
            'dimension' => $dimension,
        ], $database);

        return self::map($response->json('Embed'));
    }

    /**
     * Embed each text at the collection's dimension and upsert the vectors as one atomic
     * batch. Items are `{id, text, metadata}`; the text is kept in the metadata under
     * `text`. Returns how many were written.
     *
     * @param list<array<string, mixed>> $items
     */
    public function vectorUpsertText(string $collection, array $items, ?string $database = null): int
    {
        $response = $this->operation('Vector', 'UpsertText', [
            'collection' => $collection,
            'items' => array_values($items),
        ], $database);

        return self::int(self::map($response->json('UpsertText')), 'upserted');
    }

    /**
     * Point an alias at a collection; a null collection removes it. Every operation naming
     * the alias acts on the collection.
     */
    public function vectorSetAlias(string $alias, ?string $collection = null, ?string $database = null): void
    {
        $this->operation('Vector', 'SetAlias', [
            'alias' => $alias,
            'collection' => $collection,
        ], $database);
    }

    /**
     * Every alias and the collection it names, as `{alias, collection}`.
     *
     * @return list<array<string, mixed>>
     */
    public function vectorListAliases(?string $database = null): array
    {
        $response = $this->operation('Vector', 'ListAliases', null, $database);

        return self::list($response->json('ListAliases'), 'aliases');
    }

    /**
     * Declare a named vector on a collection: a second vector per item, with its own
     * dimension and metric.
     */
    public function vectorAddNamedVector(
        string $collection,
        string $name,
        int $dimension,
        VectorMetric|string $metric = VectorMetric::Cosine,
        ?string $database = null
    ): void {
        $this->operation('Vector', 'AddNamedVector', [
            'collection' => $collection,
            'name' => $name,
            'dimension' => $dimension,
            'metric' => Enums::value($metric, VectorMetric::class, 'metric'),
        ], $database);
    }

    /**
     * Write an item's vectors by name (`default` is the collection's own), each with the
     * same metadata.
     *
     * @param array<string, list<float|int>> $vectors
     * @param array<string, mixed>|object|null $metadata
     */
    public function vectorUpsertNamed(
        string $collection,
        string $id,
        array $vectors,
        array|object|null $metadata = null,
        ?string $database = null
    ): void {
        $this->operation('Vector', 'UpsertNamed', [
            'collection' => $collection,
            'id' => $id,
            'vectors' => Json::object($vectors, 'vectors'),
            'metadata' => Json::objectOrNull($metadata, 'metadata'),
        ], $database);
    }

    /**
     * Write many vectors as one atomic batch. Items are `{id, vector, metadata}`. Every item
     * is validated before any is written, and a repeated id is refused. Returns how many
     * were written.
     *
     * @param list<array<string, mixed>> $items
     */
    public function vectorUpsertMany(string $collection, array $items, ?string $database = null): int
    {
        $response = $this->operation('Vector', 'UpsertMany', [
            'collection' => $collection,
            'items' => array_values($items),
        ], $database);

        return self::int(self::map($response->json('UpsertMany')), 'upserted');
    }

    /**
     * Delete many vectors by id as one atomic batch, returning how many of the ids were
     * present.
     *
     * @param list<string> $ids
     */
    public function vectorDeleteMany(string $collection, array $ids, ?string $database = null): int
    {
        $response = $this->operation('Vector', 'DeleteMany', [
            'collection' => $collection,
            'ids' => array_values($ids),
        ], $database);

        return self::int(self::map($response->json('DeleteMany')), 'deleted');
    }

    /**
     * Run several query vectors against one collection in one request. One result list per
     * query, in the order asked, each what a single search with the same arguments returns.
     *
     * @param list<list<float|int>> $vectors
     * @param array<string, mixed>|object|null $filter
     * @param array<string, mixed>|null $options
     * @return list<list<array<string, mixed>>> One list of hits per query.
     */
    public function vectorSearchBatch(
        string $collection,
        array $vectors,
        int $topK,
        array|object|null $filter = null,
        ?float $minScore = null,
        bool $includeVectors = false,
        array $options = [],
        ?string $database = null
    ): array {
        /** @var array{offset?: int, include_metadata?: bool, max_distance?: float, ef_search?: int, exact?: bool, score_metric?: 'cosine'|'dot'|'l2'|'l1'|'linf', filter_strategy?: 'auto'|'graph'|'exact', using?: string, tenant?: string, namespace?: string, sparse?: array<string, mixed>, hybrid_alpha?: float, explain?: bool, score_expr?: string} $options */
        $response = $this->operation('Vector', 'SearchBatch', [
            'collection' => $collection,
            'vectors' => array_map(self::numbers(...), array_values($vectors)),
            'top_k' => $topK,
            'filter' => Json::objectOrNull($filter, 'filter'),
            'min_score' => $minScore,
            'include_vectors' => $includeVectors,
        ] + $options, $database);

        return self::list($response->json('SearchBatch'), 'results');
    }

    /**
     * Delete every vector whose metadata matches a filter, as one atomic batch. An empty
     * filter is refused.
     *
     * @param array<string, mixed>|object $filter
     */
    public function vectorDeleteByFilter(string $collection, array|object $filter, ?string $database = null): int
    {
        $response = $this->operation('Vector', 'DeleteByFilter', [
            'collection' => $collection,
            'filter' => Json::object($filter, 'filter'),
        ], $database);

        return self::int(self::map($response->json('DeleteByFilter')), 'deleted');
    }

    /**
     * Merge `$set` into the metadata of every vector matching a filter, as one atomic batch.
     * Vectors are never touched.
     *
     * @param array<string, mixed>|object $filter
     * @param array<string, mixed>|object $set
     */
    public function vectorUpdateByFilter(string $collection, array|object $filter, array|object $set, ?string $database = null): int
    {
        $response = $this->operation('Vector', 'UpdateByFilter', [
            'collection' => $collection,
            'filter' => Json::object($filter, 'filter'),
            'set' => Json::object($set, 'set'),
        ], $database);

        return self::int(self::map($response->json('UpdateByFilter')), 'updated');
    }

    /**
     * How many vectors a collection holds, or, with a filter, how many match it. An exact
     * count.
     *
     * @param array<string, mixed>|object|null $filter
     */
    public function vectorCount(string $collection, array|object|null $filter = null, ?string $database = null): int
    {
        $response = $this->operation('Vector', 'Count', [
            'collection' => $collection,
            'filter' => Json::objectOrNull($filter, 'filter'),
        ], $database);

        return self::int(self::map($response->json('Count')), 'count');
    }

    /**
     * The partitions of a collection: each distinct value of `$field` (`_namespace` or
     * `_tenant`) with its vector count, under `partitions`, plus `unpartitioned`.
     *
     * @return array<string, mixed>
     */
    public function vectorListPartitions(string $collection, string $field = '_namespace', ?string $database = null): array
    {
        $response = $this->operation('Vector', 'ListPartitions', [
            'collection' => $collection,
            'field' => $field,
        ], $database);

        return self::map($response->json('ListPartitions'));
    }

    /**
     * Rename a collection, moving its catalog record and every vector with it. Refused when
     * the new name already exists.
     */
    public function vectorRenameCollection(string $collection, string $to, ?string $database = null): void
    {
        $this->operation('Vector', 'RenameCollection', [
            'collection' => $collection,
            'to' => $to,
        ], $database);
    }

    /**
     * Rebuild the collection's ANN index from its stored vectors and persist it, clearing
     * every tombstone.
     *
     * @return array<string, mixed>
     */
    public function vectorRebuildIndex(string $collection, ?string $database = null): array
    {
        $response = $this->operation('Vector', 'RebuildIndex', [
            'collection' => $collection,
        ], $database);

        return self::map($response->json('RebuildIndex'));
    }

    /**
     * The shape of the collection's ANN index: layers, degrees, tombstones, reachability and
     * memory.
     *
     * @return array<string, mixed>
     */
    public function vectorIndexStats(string $collection, ?string $database = null): array
    {
        $response = $this->operation('Vector', 'IndexStats', [
            'collection' => $collection,
        ], $database);

        return self::map($response->json('IndexStats'));
    }

    /**
     * Measure the ANN index's recall: sampled stored vectors are each searched through the
     * index and by an exact scan, and the overlap is reported under `recall`.
     *
     * @return array<string, mixed>
     */
    public function vectorMeasureRecall(
        string $collection,
        ?int $sample = null,
        ?int $topK = null,
        ?int $efSearch = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Vector', 'MeasureRecall', [
            'collection' => $collection,
            'sample' => $sample,
            'top_k' => $topK,
            'ef_search' => $efSearch,
        ], $database);

        return self::map($response->json('MeasureRecall'));
    }

    /**
     * Search with several query vectors and return one fused ranking.
     *
     * @param list<list<float|int>> $vectors
     * @param array<string, mixed>|object|null $filter
     * @return list<array<string, mixed>> `id`, `score`, `metadata`, best first.
     */
    public function vectorSearchMulti(
        string $collection,
        array $vectors,
        int $topK,
        FusionMethod|string $fusion = FusionMethod::Rrf,
        array|object|null $filter = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Vector', 'SearchMulti', [
            'collection' => $collection,
            'vectors' => array_map(self::numbers(...), array_values($vectors)),
            'top_k' => $topK,
            'fusion' => Enums::value($fusion, FusionMethod::class, 'fusion'),
            'filter' => Json::objectOrNull($filter, 'filter'),
        ], $database);

        return self::list($response->json('SearchMulti'), 'results');
    }

    /**
     * Change a collection's configuration, returning it. `$normalize` can only change on an
     * empty collection; `$m` and `$efConstruction` shape the HNSW graph; `$multiTenant`
     * requires every vector to carry a `_tenant`.
     *
     * @return array<string, mixed>
     */
    public function vectorSetCollectionConfig(
        string $collection,
        ?bool $normalize = null,
        ?int $m = null,
        ?int $efConstruction = null,
        ?bool $multiTenant = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Vector', 'SetCollectionConfig', [
            'collection' => $collection,
            'normalize' => $normalize,
            'm' => $m,
            'ef_construction' => $efConstruction,
            'multi_tenant' => $multiTenant,
        ], $database);

        return self::map($response->json('SetCollectionConfig'));
    }

    /**
     * Copy a collection (configuration and every vector) to a new name. Refused when the new
     * name exists.
     */
    public function vectorCopyCollection(string $collection, string $to, ?string $database = null): void
    {
        $this->operation('Vector', 'CopyCollection', [
            'collection' => $collection,
            'to' => $to,
        ], $database);
    }

    /**
     * Search with a query built from examples: the sum of the positive examples minus the
     * sum of the negative ones. An example is a stored vector's id or a vector given inline.
     * Examples named by id are left out of the results unless `$excludeExamples` is false.
     *
     * @param list<string|list<float|int>> $positive
     * @param list<string|list<float|int>> $negative
     * @param array<string, mixed>|object|null $filter
     * @param array<string, mixed>|null $options
     * @return list<array<string, mixed>> `id`, `score`, `metadata`, best first.
     */
    public function vectorSearchByExamples(
        string $collection,
        int $topK,
        array $positive = [],
        array $negative = [],
        array|object|null $filter = null,
        ?float $minScore = null,
        bool $includeVectors = false,
        bool $excludeExamples = true,
        array $options = [],
        ?string $database = null
    ): array {
        $response = $this->operation('Vector', 'SearchByExamples', [
            'collection' => $collection,
            'top_k' => $topK,
            'positive' => array_values($positive),
            'negative' => array_values($negative),
            'filter' => Json::objectOrNull($filter, 'filter'),
            'min_score' => $minScore,
            'include_vectors' => $includeVectors,
            'exclude_examples' => $excludeExamples,
        ] + $options, $database);

        return self::list($response->json('SearchByExamples'), 'results');
    }

    // ---- graphs ----------------------------------------------------------------

    /**
     * Write many nodes and edges as one unit: every record lands or none does. Nodes are
     * `{id, labels, properties}` and edges `{id, from, to, label, properties}`; an edge may
     * join nodes created in the same batch. Answers `$nodes` and `$edges`.
     *
     * @param list<array<string, mixed>> $nodes
     * @param list<array<string, mixed>> $edges
     * @return array<string, mixed>
     */
    public function graphAddMany(string $graph, array $nodes = [], array $edges = [], ?string $database = null): array
    {
        $response = $this->operation('Graph', 'AddMany', [
            'graph' => $graph,
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
        ], $database);

        return self::map($response->json('AddMany'));
    }

    /**
     * Delete many nodes and edges as one unit. An id that is not there is skipped. With
     * `$detach`, every edge touching a removed node goes too. Answers `nodes_removed` and
     * `edges_removed`.
     *
     * @param list<string> $nodes
     * @param list<string> $edges
     * @return array<string, mixed>
     */
    public function graphRemoveMany(string $graph, array $nodes = [], array $edges = [], bool $detach = false, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'RemoveMany', [
            'graph' => $graph,
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
            'detach' => $detach,
        ], $database);

        return self::map($response->json('RemoveMany'));
    }

    /**
     * Change an existing node in place, returning it. `$properties` is a JSON merge patch: a
     * key set to a value is set, a key set to null is removed. `$removeLabels` applies
     * before `$addLabels`.
     *
     * @param array<string, mixed>|object $properties
     * @param list<string> $addLabels
     * @param list<string> $removeLabels
     * @return array<string, mixed>
     */
    public function graphUpdateNode(
        string $graph,
        string $id,
        array|object $properties = [],
        array $addLabels = [],
        array $removeLabels = [],
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'UpdateNode', [
            'graph' => $graph,
            'id' => $id,
            'properties' => Json::object($properties, 'properties'),
            'add_labels' => array_values($addLabels),
            'remove_labels' => array_values($removeLabels),
        ], $database);

        return self::map($response->json('UpdateNode'));
    }

    /**
     * Change an existing edge in place, returning it. `$properties` merges as for a node,
     * and `$label`, when given, changes the edge's type. The endpoints cannot change.
     *
     * @param array<string, mixed>|object $properties
     * @return array<string, mixed>
     */
    public function graphUpdateEdge(string $graph, string $id, array|object $properties = [], ?string $label = null, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'UpdateEdge', [
            'graph' => $graph,
            'id' => $id,
            'properties' => Json::object($properties, 'properties'),
            'label' => $label,
        ], $database);

        return self::map($response->json('UpdateEdge'));
    }

    /**
     * Copy a graph (nodes, edges and schema) to a new name. Refused when the new name
     * exists. Answers `nodes` and `edges`.
     *
     * @return array<string, mixed>
     */
    public function graphCopy(string $graph, string $to, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'CopyGraph', [
            'graph' => $graph,
            'to' => $to,
        ], $database);

        return self::map($response->json('CopyGraph'));
    }

    /**
     * A bounded depth-first walk from a node: the nodes within `$maxDepth` hops (default 3,
     * at most 10), in DFS preorder, each with the shortest `depth` found.
     *
     * @return array<string, mixed>
     */
    public function graphDfs(
        string $graph,
        string $start,
        GraphDirection|string $direction = GraphDirection::Outgoing,
        ?string $label = null,
        ?int $maxDepth = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'Dfs', [
            'graph' => $graph,
            'start' => $start,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'max_depth' => $maxDepth,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('Dfs'));
    }

    /**
     * Partition the graph's nodes into connected components, largest first. `weak` ignores
     * edge direction; `strong` groups nodes that can each reach the other.
     *
     * @return array<string, mixed>
     */
    public function graphConnectedComponents(
        string $graph,
        ComponentKind|string $kind = ComponentKind::Weak,
        ?string $label = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'ConnectedComponents', [
            'graph' => $graph,
            'kind' => Enums::value($kind, ComponentKind::class, 'kind'),
            'label' => $label,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('ConnectedComponents'));
    }

    /**
     * Whether the graph contains a cycle (`hasCycle`), and one `cycle` as evidence.
     *
     * @return array<string, mixed>
     */
    public function graphDetectCycle(string $graph, bool $directed = true, ?string $label = null, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'DetectCycle', [
            'graph' => $graph,
            'directed' => $directed,
            'label' => $label,
        ], $database);

        return self::map($response->json('DetectCycle'));
    }

    /**
     * Counts describing a graph: nodes and edges, per node label and per edge type,
     * self-loops, isolated nodes, degree extremes, and edges whose endpoint no longer
     * exists.
     *
     * @return array<string, mixed>
     */
    public function graphStats(string $graph, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'GraphStats', [
            'graph' => $graph,
        ], $database);

        return self::map($response->json('GraphStats'));
    }

    /**
     * The part of the graph within `$maxDepth` hops of the seeds: the nodes reached and
     * every edge joining two of them.
     *
     * @param list<string> $seeds
     * @return array<string, mixed>
     */
    public function graphSubgraph(
        string $graph,
        array $seeds,
        GraphDirection|string $direction = GraphDirection::Both,
        ?string $label = null,
        ?int $maxDepth = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'Subgraph', [
            'graph' => $graph,
            'seeds' => array_values($seeds),
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'max_depth' => $maxDepth,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('Subgraph'));
    }

    /**
     * What the graph's data looks like: its node labels and edge types, each with a count
     * and the property keys seen on it.
     *
     * @return array<string, mixed>
     */
    public function graphSchema(string $graph, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'GraphSchema', [
            'graph' => $graph,
        ], $database);

        return self::map($response->json('GraphSchema'));
    }

    /**
     * The `$k` cheapest loopless paths between two nodes, cheapest first (default 3, at most
     * 20). Without `$weightProperty` every edge costs 1.
     *
     * @return array<string, mixed>
     */
    public function graphKShortestPaths(
        string $graph,
        string $from,
        string $to,
        ?int $k = null,
        GraphDirection|string $direction = GraphDirection::Outgoing,
        ?string $label = null,
        ?string $weightProperty = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'KShortestPaths', [
            'graph' => $graph,
            'from' => $from,
            'to' => $to,
            'k' => $k,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'weight_property' => $weightProperty,
        ], $database);

        return self::map($response->json('KShortestPaths'));
    }

    /**
     * Every simple path between two nodes of at most `$maxDepth` edges (default 5, at most
     * 10). `complete` says whether the enumeration finished.
     *
     * @return array<string, mixed>
     */
    public function graphAllPaths(
        string $graph,
        string $from,
        string $to,
        GraphDirection|string $direction = GraphDirection::Outgoing,
        ?string $label = null,
        ?int $maxDepth = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'AllPaths', [
            'graph' => $graph,
            'from' => $from,
            'to' => $to,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'max_depth' => $maxDepth,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('AllPaths'));
    }

    /**
     * Betweenness, closeness or eigenvector centrality: the top `$limit` nodes (default 20)
     * under `results`. `$iterations` and `$tolerance` tune eigenvector only.
     *
     * @return array<string, mixed>
     */
    public function graphCentrality(
        string $graph,
        CentralityMeasure|string $measure,
        bool $directed = true,
        ?string $label = null,
        ?int $limit = null,
        ?int $iterations = null,
        ?float $tolerance = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'Centrality', [
            'graph' => $graph,
            'measure' => Enums::value($measure, CentralityMeasure::class, 'measure'),
            'directed' => $directed,
            'label' => $label,
            'limit' => $limit,
            'iterations' => $iterations,
            'tolerance' => $tolerance,
        ], $database);

        return self::map($response->json('Centrality'));
    }

    /**
     * Communities by Louvain modularity optimisation, direction ignored, largest first, with
     * the partition's `modularity`.
     *
     * @return array<string, mixed>
     */
    public function graphCommunities(
        string $graph,
        ?string $label = null,
        ?int $iterations = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'Communities', [
            'graph' => $graph,
            'label' => $label,
            'iterations' => $iterations,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('Communities'));
    }

    /**
     * Triangles and clustering coefficients, direction ignored.
     *
     * @return array<string, mixed>
     */
    public function graphTriangleCount(string $graph, ?string $label = null, ?int $limit = null, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'TriangleCount', [
            'graph' => $graph,
            'label' => $label,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('TriangleCount'));
    }

    /**
     * The nodes whose neighbour sets most resemble a node's, under `results`.
     *
     * @return array<string, mixed>
     */
    public function graphNodeSimilarity(
        string $graph,
        string $node,
        GraphDirection|string $direction = GraphDirection::Both,
        ?string $label = null,
        SimilarityMetric|string $metric = SimilarityMetric::Jaccard,
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'NodeSimilarity', [
            'graph' => $graph,
            'node' => $node,
            'direction' => Enums::value($direction, GraphDirection::class, 'direction'),
            'label' => $label,
            'metric' => Enums::value($metric, SimilarityMetric::class, 'metric'),
            'limit' => $limit,
        ], $database);

        return self::map($response->json('NodeSimilarity'));
    }

    /**
     * Check a graph's stored records against each other and against the resident mirror:
     * dangling edges, undecodable records, misfiled records and any disagreement between
     * mirror and storage.
     *
     * @return array<string, mixed>
     */
    public function graphCheckConsistency(string $graph, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'CheckConsistency', [
            'graph' => $graph,
        ], $database);

        return self::map($response->json('CheckConsistency'));
    }

    /**
     * Index node properties for finding nodes. With one property it is a property index,
     * with several a composite one; `$label` limits it to nodes carrying that label.
     *
     * @param list<string> $properties
     */
    public function graphCreateNodeIndex(string $graph, string $name, array $properties, ?string $label = null, ?string $database = null): void
    {
        $this->operation('Graph', 'CreateNodeIndex', [
            'graph' => $graph,
            'name' => $name,
            'properties' => array_values($properties),
            'label' => $label,
        ], $database);
    }

    /**
     * Enforce a rule on a property of every node (or, with target `edge`, every
     * relationship) carrying a label. Refused when a stored record already breaks it;
     * afterwards every write that would break it is refused.
     */
    public function graphCreateConstraint(
        string $graph,
        string $name,
        string $label,
        string $property,
        ConstraintKind|string $kind,
        ConstraintTarget|string $target = ConstraintTarget::Node,
        ?string $database = null
    ): void {
        $this->operation('Graph', 'CreateConstraint', [
            'graph' => $graph,
            'name' => $name,
            'label' => $label,
            'property' => $property,
            'kind' => Enums::value($kind, ConstraintKind::class, 'kind'),
            'target' => Enums::value($target, ConstraintTarget::class, 'target'),
        ], $database);
    }

    /**
     * Drop an index or a constraint by name.
     */
    public function graphDropSchemaObject(string $graph, string $name, ?string $database = null): void
    {
        $this->operation('Graph', 'DropSchemaObject', [
            'graph' => $graph,
            'name' => $name,
        ], $database);
    }

    /**
     * A graph's `indexes` and `constraints`.
     *
     * @return array<string, mixed>
     */
    public function graphListSchemaObjects(string $graph, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'ListSchemaObjects', [
            'graph' => $graph,
        ], $database);

        return self::map($response->json('ListSchemaObjects'));
    }

    /**
     * Nodes with a label (when given) whose properties equal the given values, in id order.
     * `plan` says whether an index, the label index or a scan answered.
     *
     * @param array<string, mixed>|object $properties
     * @return array<string, mixed>
     */
    public function graphFindNodes(
        string $graph,
        ?string $label = null,
        array|object $properties = [],
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'FindNodes', [
            'graph' => $graph,
            'label' => $label,
            'properties' => Json::object($properties, 'properties'),
            'limit' => $limit,
        ], $database);

        return self::map($response->json('FindNodes'));
    }

    /**
     * Import nodes and edges from CSV text as one atomic batch, so constraints apply.
     * Answers `$nodes` and `$edges`.
     *
     * @return array<string, mixed>
     */
    public function graphImportCsv(string $graph, ?string $nodes = null, ?string $edges = null, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'ImportCsv', [
            'graph' => $graph,
            'nodes' => $nodes,
            'edges' => $edges,
        ], $database);

        return self::map($response->json('ImportCsv'));
    }

    /**
     * PageRank over edge direction: the top `$limit` nodes (default 20) under `ranks`.
     * `$damping` defaults to 0.85.
     *
     * @return array<string, mixed>
     */
    public function graphPageRank(
        string $graph,
        ?float $damping = null,
        ?int $iterations = null,
        ?float $tolerance = null,
        ?string $label = null,
        ?int $limit = null,
        ?string $database = null
    ): array {
        $response = $this->operation('Graph', 'PageRank', [
            'graph' => $graph,
            'damping' => $damping,
            'iterations' => $iterations,
            'tolerance' => $tolerance,
            'label' => $label,
            'limit' => $limit,
        ], $database);

        return self::map($response->json('PageRank'));
    }

    /**
     * Run a Cypher write: `CREATE`, `MERGE`, `SET`, `REMOVE` or `[DETACH] DELETE`,
     * optionally after `MATCH ... [WHERE ...]`. Given a transaction id as `txn`, the
     * statement is queued rather than applied.
     *
     * @return array<string, mixed>
     */
    public function graphExecute(string $graph, string $cypher, ?string $txn = null, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'Execute', [
            'graph' => $graph,
            'cypher' => $cypher,
        ], $database, $txn);

        return self::map($response->json('Execute'));
    }

    /**
     * Open a transaction on a graph, returning its id. An execute given that id as `txn` is
     * queued until the transaction commits.
     */
    public function graphBeginTransaction(string $graph, ?string $database = null): string
    {
        $response = $this->operation('Graph', 'BeginTransaction', [
            'graph' => $graph,
        ], $database);

        return (string) (self::map($response->json('BeginTransaction'))['transaction'] ?? '');
    }

    /**
     * Apply every statement queued in a graph transaction as one: all of them or none.
     *
     * @return array<string, mixed>
     */
    public function graphCommitTransaction(string $graph, string $txn, ?string $database = null): array
    {
        $response = $this->operation('Graph', 'CommitTransaction', [
            'graph' => $graph,
        ], $database, $txn);

        return self::map($response->json('CommitTransaction'));
    }

    /**
     * Discard a graph transaction and its queued statements.
     */
    public function graphRollbackTransaction(string $graph, string $txn, ?string $database = null): void
    {
        $this->operation('Graph', 'RollbackTransaction', [
            'graph' => $graph,
        ], $database, $txn);
    }

    // ---- internals -----------------------------------------------------------

    /**
     * @param array<string, mixed>|null $body Null for an operation that has no fields.
     */
    private function operation(string $family, string $variant, ?array $body, ?string $database, ?string $txn = null): Response
    {
        return $this->request([$family => $body === null ? $variant : [$variant => $body]], $database, null, $txn);
    }

    /**
     * @param array<string, mixed> $json
     */
    private static function intOrNull(array $json, string $field): ?int
    {
        return is_int($json[$field] ?? null) ? $json[$field] : null;
    }

    /**
     * @param array<string, mixed> $json
     */
    private static function floatOrNull(array $json, string $field): ?float
    {
        $value = $json[$field] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    /**
     * @return list<string|null>
     */
    private static function cacheValues(Response $response, string $what): array
    {
        if (!$response->hasData('CacheValues') || !is_array($response->data['CacheValues'])) {
            throw new ProtocolException(sprintf('expected CacheValues for %s, got %s', $what, $response->dataKind()), ErrorCode::PROTOCOL);
        }
        $out = [];
        foreach ($response->data['CacheValues'] as $value) {
            $out[] = $value === null ? null : Wire::fromByteList($value, $what);
        }

        return $out;
    }

    /**
     * A blocking pop answers `[key, value]`, or `[null, null]` when the wait ran out.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function popped(Response $response, string $what): ?array
    {
        $values = self::cacheValues($response, $what);
        if (count($values) !== 2 || $values[0] === null || $values[1] === null) {
            return null;
        }

        return [$values[0], $values[1]];
    }

    /**
     * A value that is valid UTF-8 arrives as text under `value`; any other arrives
     * as hex under `valueHex`. Either way the caller gets the bytes under `value`.
     *
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    private static function freshRead(array $json): array
    {
        if (is_string($json['valueHex'] ?? null)) {
            $json['value'] = (string) hex2bin($json['valueHex']);
        }
        unset($json['valueHex']);

        return $json;
    }

    /**
     * A range read with scores answers `{member, score}` objects; without, the members alone.
     *
     * @param array<string, mixed> $json
     * @return list<string>|list<array{0: string, 1: float}>
     */
    private static function sortedMembers(array $json): array
    {
        $out = [];
        foreach (is_array($json['members'] ?? null) ? $json['members'] : [] as $member) {
            $out[] = is_array($member) && array_key_exists('member', $member)
                ? [Wire::fromByteList($member['member'], 'member'), (float) ($member['score'] ?? 0)]
                : Wire::fromByteList($member, 'member');
        }

        return $out;
    }

    /**
     * @param array<mixed> $entries `key => value`.
     * @return list<array{key: string, value: list<int>}>
     */
    private static function cacheEntries(array $entries): array
    {
        if ($entries === []) {
            throw new InvalidValueException('entries must not be empty');
        }
        $out = [];
        foreach ($entries as $key => $value) {
            $out[] = ['key' => (string) $key, 'value' => Wire::argument($value, 'entries value')];
        }

        return $out;
    }

    /**
     * @param array<mixed> $members `member => score`.
     * @return list<array{score: float, member: list<int>}>
     */
    private static function scoredMembers(array $members): array
    {
        if ($members === []) {
            throw new InvalidValueException('members must not be empty');
        }
        $out = [];
        foreach ($members as $member => $score) {
            if ((!is_int($score) && !is_float($score)) || !is_finite((float) $score)) {
                throw new InvalidValueException('a score must be a finite number');
            }
            // PHP turns a numeric string key into an integer; the member is its text either way.
            $out[] = ['score' => (float) $score, 'member' => Wire::toByteList((string) $member)];
        }

        return $out;
    }

    /**
     * @param array<mixed>|null $pair
     * @return array{0: int, 1: int}|null
     */
    private static function intPair(?array $pair, string $name): ?array
    {
        if ($pair === null) {
            return null;
        }
        $pair = array_values($pair);
        if (count($pair) !== 2 || !is_int($pair[0]) || !is_int($pair[1])) {
            throw new InvalidValueException(sprintf('%s must be a pair of integers', $name));
        }

        return [$pair[0], $pair[1]];
    }
}
