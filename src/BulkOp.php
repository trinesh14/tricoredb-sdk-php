<?php

declare(strict_types=1);

namespace TriCoreDb;

use TriCoreDb\Internal\Json;

/**
 * Builders for the operations of {@see Client::docBulkWrite()}.
 */
final class BulkOp
{
    private function __construct()
    {
    }

    /**
     * Insert a document, under `$id` when one is given.
     *
     * @param array<string, mixed>|object $document
     * @return array<string, array<string, mixed>>
     */
    public static function insert(array|object $document, ?string $id = null): array
    {
        return ['Insert' => ['id' => $id, 'document' => Json::object($document, 'document')]];
    }

    /**
     * Set or increment fields on one document. `$expectedVersion` applies it only
     * if the document's `_version` is still that.
     *
     * @param array<string, mixed>|null $set
     * @param array<string, mixed>|null $inc
     * @return array<string, array<string, mixed>>
     */
    public static function updateOne(string $id, ?array $set = null, ?array $inc = null, bool $upsert = false, ?int $expectedVersion = null): array
    {
        $update = [];
        if ($set !== null && $set !== []) {
            $update['set'] = $set;
        }
        if ($inc !== null && $inc !== []) {
            $update['inc'] = $inc;
        }

        return ['UpdateOne' => [
            'id' => $id,
            'update' => $update === [] ? new \stdClass() : $update,
            'upsert' => $upsert,
            'expected_version' => $expectedVersion,
        ]];
    }

    /**
     * Swap a document's whole body for `$document`.
     *
     * @param array<string, mixed>|object $document
     * @return array<string, array<string, mixed>>
     */
    public static function replace(string $id, array|object $document, bool $upsert = false, ?int $expectedVersion = null): array
    {
        return ['Replace' => [
            'id' => $id,
            'document' => Json::object($document, 'document'),
            'upsert' => $upsert,
            'expected_version' => $expectedVersion,
        ]];
    }

    /**
     * Delete one document by id.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function delete(string $id, ?int $expectedVersion = null): array
    {
        return ['Delete' => ['id' => $id, 'expected_version' => $expectedVersion]];
    }
}
