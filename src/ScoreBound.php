<?php

declare(strict_types=1);

namespace TriCoreDb;

use TriCoreDb\Exception\InvalidValueException;

/**
 * One end of a sorted-set score range.
 *
 * JSON has no infinity, so an unbounded end is sent as the largest finite float,
 * which no finite score lies beyond.
 */
final class ScoreBound implements \JsonSerializable
{
    private function __construct(public readonly float $value, public readonly bool $exclusive)
    {
    }

    /** A bound that includes members scoring exactly `$value`. */
    public static function inclusive(float $value): self
    {
        return self::bound($value, false);
    }

    /** A bound that leaves out members scoring exactly `$value`. */
    public static function exclusive(float $value): self
    {
        return self::bound($value, true);
    }

    /** No lower limit. */
    public static function lowest(): self
    {
        return self::bound(-INF, false);
    }

    /** No upper limit. */
    public static function highest(): self
    {
        return self::bound(INF, false);
    }

    /**
     * A bound from what a caller passed: a bare number is an inclusive bound.
     *
     * @internal
     */
    public static function of(self|float|int $bound): self
    {
        return $bound instanceof self ? $bound : self::inclusive((float) $bound);
    }

    /**
     * @return array{value: float, exclusive: bool}
     */
    public function jsonSerialize(): array
    {
        return ['value' => $this->value, 'exclusive' => $this->exclusive];
    }

    private static function bound(float $value, bool $exclusive): self
    {
        if (is_nan($value)) {
            throw new InvalidValueException('a score bound must not be NaN');
        }
        if (is_infinite($value)) {
            $value = $value > 0 ? PHP_FLOAT_MAX : -PHP_FLOAT_MAX;
        }

        return new self($value, $exclusive);
    }
}
