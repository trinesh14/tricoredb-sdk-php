<?php

declare(strict_types=1);

namespace TriCoreDb\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TriCoreDb\Filter;
use TriCoreDb\Stage;

/**
 * The 1.1.0 document filter and aggregation-stage builders serialize to the
 * server's externally-tagged wire form.
 */
final class BuildersTest extends TestCase
{
    /**
     * @return iterable<string, array{0: \JsonSerializable, 1: string}>
     */
    public static function builders(): iterable
    {
        yield 'nin' => [Filter::nin('a', [1, 2]), '{"Nin":{"field":"a","values":[1,2]}}'];
        yield 'containsAll' => [Filter::containsAll('tags', ['x', 'y']), '{"ContainsAll":{"field":"tags","values":["x","y"]}}'];
        yield 'exists' => [Filter::exists('a'), '{"Exists":{"field":"a","exists":true}}'];
        yield 'regex' => [Filter::regex('a', '^x', true), '{"Regex":{"field":"a","pattern":"^x","case_insensitive":true}}'];
        yield 'prefix' => [Filter::prefix('a', 'x'), '{"Prefix":{"field":"a","prefix":"x","case_insensitive":false}}'];
        yield 'text' => [Filter::text('a', 'hi there', true), '{"Text":{"field":"a","query":"hi there","match_all":true}}'];
        yield 'elemMatch' => [Filter::elemMatch('a', Filter::eq('b', 1)), '{"ElemMatch":{"field":"a","filter":{"Eq":{"field":"b","value":1}}}}'];
        yield 'size' => [Filter::size('a', 3), '{"Size":{"field":"a","size":3}}'];
        yield 'type' => [Filter::type('a', 'String', 'Null'), '{"Type":{"field":"a","types":["String","Null"]}}'];
        yield 'geoBox' => [Filter::geoBox('p', 1, 2, 3, 4), '{"GeoBox":{"field":"p","min":[1,2],"max":[3,4]}}'];
        yield 'geoNear' => [Filter::geoNear('p', 1, 2, 500), '{"GeoNear":{"field":"p","center":[1,2],"radius_m":500}}'];
        yield 'collated' => [
            Filter::collated(Filter::eq('a', 1), true),
            '{"Collated":{"collation":{"case_insensitive":true,"numeric":false},"filter":{"Eq":{"field":"a","value":1}}}}',
        ];
        yield 'or' => [Filter::or(Filter::eq('a', 1), Filter::eq('b', 2)), '{"Or":[{"Eq":{"field":"a","value":1}},{"Eq":{"field":"b","value":2}}]}'];
        yield 'not' => [Filter::not(Filter::eq('a', 1)), '{"Not":{"Eq":{"field":"a","value":1}}}'];

        yield 'stage set' => [Stage::set(['n' => 1]), '{"Set":{"n":1}}'];
        yield 'stage unwind' => [Stage::unwind('tags'), '{"Unwind":"tags"}'];
        yield 'stage unset' => [Stage::unset('a', 'b'), '{"Unset":["a","b"]}'];
        yield 'stage replaceRoot' => [Stage::replaceRoot('inner'), '{"ReplaceRoot":"inner"}'];
        yield 'stage bucket' => [
            Stage::bucket('age', [0, 18, 65]),
            '{"Bucket":{"group_by":"age","boundaries":[0,18,65],"default":null,"output":[]}}',
        ];
        yield 'stage lookup' => [
            Stage::lookup('orders', 'id', 'user_id', 'orders'),
            '{"Lookup":{"from":"orders","local_field":"id","foreign_field":"user_id","as":"orders"}}',
        ];
        yield 'stage facet' => [
            Stage::facet(['a' => [Stage::limit(1)]]),
            '{"Facet":{"a":[{"Limit":1}]}}',
        ];
        yield 'stage graphLookup' => [
            Stage::graphLookup('people', 'manager', 'manager', 'id', 'chain', 3, 'depth', Filter::eq('active', true)),
            '{"GraphLookup":{"from":"people","start_with":"manager","connect_from_field":"manager","connect_to_field":"id","as":"chain","max_depth":3,"depth_field":"depth","restrict_search_with_match":{"Eq":{"field":"active","value":true}}}}',
        ];
        yield 'stage graphLookup minimal' => [
            Stage::graphLookup('people', 'manager', 'manager', 'id', 'chain'),
            '{"GraphLookup":{"from":"people","start_with":"manager","connect_from_field":"manager","connect_to_field":"id","as":"chain","max_depth":null,"depth_field":null,"restrict_search_with_match":null}}',
        ];
    }

    #[DataProvider('builders')]
    public function testBuilderSerializesToWireForm(\JsonSerializable $builder, string $expected): void
    {
        self::assertJsonStringEqualsJsonString($expected, (string) json_encode($builder));
    }
}
