<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * Builders for the server's `DocumentFilter`, covering the full vocabulary:
 * comparisons, membership, existence, regular expressions, full-text, array and
 * geospatial predicates, collation, and boolean composition (`and`, `or`, `not`).
 */
final class Filter implements \JsonSerializable
{
    private function __construct(private readonly mixed $wire)
    {
    }

    /** Match every document. */
    public static function all(): self
    {
        return new self('All');
    }

    /** `field` equals `value`. */
    public static function eq(string $field, mixed $value): self
    {
        return self::compare('Eq', $field, $value);
    }

    /** `field` does not equal `value`. */
    public static function ne(string $field, mixed $value): self
    {
        return self::compare('Ne', $field, $value);
    }

    /** `field` is greater than `value`. */
    public static function gt(string $field, mixed $value): self
    {
        return self::compare('Gt', $field, $value);
    }

    /** `field` is greater than or equal to `value`. */
    public static function gte(string $field, mixed $value): self
    {
        return self::compare('Gte', $field, $value);
    }

    /** `field` is less than `value`. */
    public static function lt(string $field, mixed $value): self
    {
        return self::compare('Lt', $field, $value);
    }

    /** `field` is less than or equal to `value`. */
    public static function lte(string $field, mixed $value): self
    {
        return self::compare('Lte', $field, $value);
    }

    /**
     * `field` equals any of `values`.
     *
     * @param array<mixed> $values
     */
    public static function in(string $field, array $values): self
    {
        return new self(['In' => ['field' => $field, 'values' => array_values($values)]]);
    }

    /** `field` (an array) contains `value`. */
    public static function contains(string $field, mixed $value): self
    {
        return self::compare('Contains', $field, $value);
    }

    /** Every sub-filter matches. */
    public static function and(self ...$filters): self
    {
        return new self(['And' => array_values($filters)]);
    }

    /**
     * `field` equals none of `values`.
     *
     * @param array<mixed> $values
     */
    public static function nin(string $field, array $values): self
    {
        return new self(['Nin' => ['field' => $field, 'values' => array_values($values)]]);
    }

    /**
     * An array `field` contains every one of `values`.
     *
     * @param array<mixed> $values
     */
    public static function containsAll(string $field, array $values): self
    {
        return new self(['ContainsAll' => ['field' => $field, 'values' => array_values($values)]]);
    }

    /** `field` exists, or (with `$exists` false) is absent. */
    public static function exists(string $field, bool $exists = true): self
    {
        return new self(['Exists' => ['field' => $field, 'exists' => $exists]]);
    }

    /** `field` matches a regular expression. */
    public static function regex(string $field, string $pattern, bool $caseInsensitive = false): self
    {
        return new self(['Regex' => ['field' => $field, 'pattern' => $pattern, 'case_insensitive' => $caseInsensitive]]);
    }

    /** `field` is a string starting with `$prefix`. */
    public static function prefix(string $field, string $prefix, bool $caseInsensitive = false): self
    {
        return new self(['Prefix' => ['field' => $field, 'prefix' => $prefix, 'case_insensitive' => $caseInsensitive]]);
    }

    /** A full-text match; `$matchAll` requires every term rather than any. */
    public static function text(string $field, string $query, bool $matchAll = false): self
    {
        return new self(['Text' => ['field' => $field, 'query' => $query, 'match_all' => $matchAll]]);
    }

    /** An array `field` has an element matching `$filter`. */
    public static function elemMatch(string $field, self $filter): self
    {
        return new self(['ElemMatch' => ['field' => $field, 'filter' => $filter]]);
    }

    /** An array `field` has exactly `$size` elements. */
    public static function size(string $field, int $size): self
    {
        return new self(['Size' => ['field' => $field, 'size' => $size]]);
    }

    /**
     * `field` has one of the given JSON types: `String`, `Number`, `Integer`,
     * `Boolean`, `Object`, `Array` or `Null`.
     */
    public static function type(string $field, string ...$types): self
    {
        return new self(['Type' => ['field' => $field, 'types' => array_values($types)]]);
    }

    /** A `[lon, lat]` `field` inside the box with the given corners. */
    public static function geoBox(string $field, float $minLon, float $minLat, float $maxLon, float $maxLat): self
    {
        return new self(['GeoBox' => ['field' => $field, 'min' => [$minLon, $minLat], 'max' => [$maxLon, $maxLat]]]);
    }

    /** A `[lon, lat]` `field` within `$radiusM` metres of the centre. */
    public static function geoNear(string $field, float $lon, float $lat, float $radiusM): self
    {
        return new self(['GeoNear' => ['field' => $field, 'center' => [$lon, $lat], 'radius_m' => $radiusM]]);
    }

    /** Apply `$filter` under a collation (e.g. case-insensitive comparison). */
    public static function collated(self $filter, bool $caseInsensitive = false, bool $numeric = false): self
    {
        return new self(['Collated' => [
            'collation' => ['case_insensitive' => $caseInsensitive, 'numeric' => $numeric],
            'filter' => $filter,
        ]]);
    }

    /** Any sub-filter matches. */
    public static function or(self ...$filters): self
    {
        return new self(['Or' => array_values($filters)]);
    }

    /** The sub-filter does not match. */
    public static function not(self $filter): self
    {
        return new self(['Not' => $filter]);
    }

    /** The externally tagged wire form. */
    public function jsonSerialize(): mixed
    {
        return $this->wire;
    }

    private static function compare(string $variant, string $field, mixed $value): self
    {
        return new self([$variant => ['field' => $field, 'value' => $value]]);
    }
}
