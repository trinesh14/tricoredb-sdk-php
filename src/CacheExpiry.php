<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * What a cache call does to a key's expiry.
 */
final class CacheExpiry implements \JsonSerializable
{
    private function __construct(private readonly mixed $wire)
    {
    }

    /** Leave the expiry as it is. */
    public static function keep(): self
    {
        return new self('Keep');
    }

    /** Remove the expiry, which is what a plain set does. */
    public static function clear(): self
    {
        return new self('Clear');
    }

    /** Expire `$ttlMs` milliseconds from now. */
    public static function set(int $ttlMs): self
    {
        return new self(['Set' => ['ttl_ms' => $ttlMs]]);
    }

    /** The externally tagged wire form. */
    public function jsonSerialize(): mixed
    {
        return $this->wire;
    }
}
