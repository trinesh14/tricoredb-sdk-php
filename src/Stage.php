<?php

declare(strict_types=1);

namespace TriCoreDb;

use TriCoreDb\Exception\InvalidValueException;

/**
 * Builders for aggregation pipeline stages (`AggregateStage`).
 *
 * Stages apply strictly in the order given.
 */
final class Stage implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $wire
     */
    private function __construct(private readonly array $wire)
    {
    }

    /** Keep documents matching the filter. */
    public static function match(Filter $filter): self
    {
        return new self(['Match' => $filter]);
    }

    /** Group by a key, computing accumulators into each group document. */
    public static function group(GroupKey $by, Accumulator ...$accumulators): self
    {
        return new self(['Group' => ['by' => $by, 'accumulators' => array_values($accumulators)]]);
    }

    /**
     * Sort by one or more keys.
     *
     * @param list<string|array{field: string, descending?: bool}> $keys A field name sorts ascending.
     */
    public static function sort(array $keys): self
    {
        $wire = [];
        foreach ($keys as $key) {
            if (is_string($key)) {
                $wire[] = ['field' => $key, 'descending' => false];
                continue;
            }
            if (!is_array($key) || !is_string($key['field'] ?? null)) {
                throw new InvalidValueException('each sort key is a field name or ["field" => ..., "descending" => bool]');
            }
            $wire[] = ['field' => $key['field'], 'descending' => (bool) ($key['descending'] ?? false)];
        }

        return new self(['Sort' => $wire]);
    }

    /** Skip the first `n` documents. */
    public static function skip(int $n): self
    {
        return new self(['Skip' => self::count0($n, 'skip')]);
    }

    /** Keep at most `n` documents. */
    public static function limit(int $n): self
    {
        return new self(['Limit' => self::count0($n, 'limit')]);
    }

    /**
     * Keep (`include`) or drop the named top-level fields.
     *
     * @param list<string> $fields
     */
    public static function project(array $fields, bool $include = true): self
    {
        return new self(['Project' => ['fields' => array_values($fields), 'include' => $include]]);
    }

    /** Replace the stream with one document holding the input count in `field`. */
    public static function count(string $field): self
    {
        return new self(['Count' => ['field' => $field]]);
    }

    /**
     * Set or compute top-level fields; an expression reads the document as it
     * entered the stage.
     *
     * @param array<string, mixed> $fields
     */
    public static function set(array $fields): self
    {
        return new self(['Set' => (object) $fields]);
    }

    /** Emit one document per element of the array at `$field`. */
    public static function unwind(string $field): self
    {
        return new self(['Unwind' => $field]);
    }

    /** Drop the named top-level fields. */
    public static function unset(string ...$fields): self
    {
        return new self(['Unset' => array_values($fields)]);
    }

    /** Promote the sub-document at `$field` to be the whole document. */
    public static function replaceRoot(string $field): self
    {
        return new self(['ReplaceRoot' => $field]);
    }

    /**
     * Group documents into ranges of `$groupBy` by `$boundaries`; `$output`
     * defaults to a count.
     *
     * @param list<mixed> $boundaries
     * @param list<Accumulator>|null $output
     */
    public static function bucket(string $groupBy, array $boundaries, mixed $default = null, ?array $output = null): self
    {
        return new self(['Bucket' => [
            'group_by' => $groupBy,
            'boundaries' => array_values($boundaries),
            'default' => $default,
            'output' => array_values($output ?? []),
        ]]);
    }

    /** Left-join `$from`, adding each document an array `$as` of the matching documents. */
    public static function lookup(string $from, string $localField, string $foreignField, string $as): self
    {
        return new self(['Lookup' => [
            'from' => $from,
            'local_field' => $localField,
            'foreign_field' => $foreignField,
            'as' => $as,
        ]]);
    }

    /**
     * Run several sub-pipelines over the same input, each named branch an array
     * in the output.
     *
     * @param array<string, list<self>> $branches
     */
    public static function facet(array $branches): self
    {
        return new self(['Facet' => (object) $branches]);
    }

    /**
     * Recursive join: follow `$connectFromField` to `$connectToField` from
     * `$startWith`, into the array `$as`.
     */
    public static function graphLookup(
        string $from,
        string $startWith,
        string $connectFromField,
        string $connectToField,
        string $as,
        ?int $maxDepth = null,
        ?string $depthField = null,
        ?Filter $restrictSearchWithMatch = null,
    ): self {
        return new self(['GraphLookup' => [
            'from' => $from,
            'start_with' => $startWith,
            'connect_from_field' => $connectFromField,
            'connect_to_field' => $connectToField,
            'as' => $as,
            'max_depth' => $maxDepth,
            'depth_field' => $depthField,
            'restrict_search_with_match' => $restrictSearchWithMatch,
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->wire;
    }

    private static function count0(int $n, string $name): int
    {
        if ($n < 0) {
            throw new InvalidValueException(sprintf('%s must not be negative', $name));
        }

        return $n;
    }
}
