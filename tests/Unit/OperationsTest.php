<?php

declare(strict_types=1);

namespace TriCoreDb\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TriCoreDb\BitOp;
use TriCoreDb\BulkOp;
use TriCoreDb\Bytes;
use TriCoreDb\CacheExpiry;
use TriCoreDb\CacheGeo;
use TriCoreDb\CacheOp;
use TriCoreDb\CentralityMeasure;
use TriCoreDb\Client;
use TriCoreDb\ComponentKind;
use TriCoreDb\ConstraintKind;
use TriCoreDb\ConstraintTarget;
use TriCoreDb\Exception\InvalidValueException;
use TriCoreDb\Filter;
use TriCoreDb\FusionMethod;
use TriCoreDb\GraphDirection;
use TriCoreDb\ListEnd;
use TriCoreDb\ReturnDocument;
use TriCoreDb\ScoreBound;
use TriCoreDb\SetCondition;
use TriCoreDb\SimilarityMetric;
use TriCoreDb\Tests\Support\ScriptedPeer;
use TriCoreDb\VectorMetric;

/**
 * The exact request each operation added for server 0.1.0-rc.3 sends, read back
 * from a scripted peer. These need no server.
 */
final class OperationsTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        // The peer is its own process; it keeps what it receives in this file.
        $this->log = (string) tempnam(sys_get_temp_dir(), 'tricoredb-peer-');
        putenv('TRICORE_PEER_LOG=' . $this->log);
    }

    protected function tearDown(): void
    {
        putenv('TRICORE_PEER_LOG');
        @unlink($this->log);
    }

    /**
     * @param callable(Client): mixed $call
     */
    #[DataProvider('operations')]
    public function testEachMethodSendsTheOperationTheServerDeclares(string $op, string $reply, ?string $txn, callable $call): void
    {
        $peer = ScriptedPeer::start([ScriptedPeer::response([
            'request_id' => 'r1',
            'status' => 'ok',
            'data' => json_decode($reply, true, 512, JSON_THROW_ON_ERROR),
        ])]);
        $db = $peer->connect();

        $call($db);
        $db->close();

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->log))));
        self::assertCount(1, $lines, 'one request was sent');
        $request = json_decode($lines[0], false, 512, JSON_THROW_ON_ERROR);
        // Decoded as objects, not arrays: `{}` is not `[]` to the server, and an
        // empty PHP array must not have been sent where an object was meant.
        self::assertEquals(json_decode($op, false, 512, JSON_THROW_ON_ERROR), $request->op);
        self::assertSame('main', $request->database);
        self::assertSame($txn, $request->options->txn ?? null);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string|null, 3: callable}>
     */
    public static function operations(): iterable
    {
        yield 'cacheSetFresh' => [
            '{"Cache":{"SetFresh":{"namespace":"x-namespace","key":"x-key","value":[97,98],"fresh_ms":1503,"ttl_ms":1504}}}',
            '{"Json":{"freshUntilMs":1791870378514,"set":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetFresh('x-namespace', 'x-key', 'ab', 1503, ttlMs: 1504),
        ];
        yield 'cacheSetFresh with only what it requires' => [
            '{"Cache":{"SetFresh":{"namespace":"x-namespace","key":"x-key","value":[97,98],"fresh_ms":1503,"ttl_ms":null}}}',
            '{"Json":{"freshUntilMs":1791870378514,"set":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetFresh('x-namespace', 'x-key', 'ab', 1503),
        ];
        yield 'cacheGetFresh' => [
            '{"Cache":{"GetFresh":{"namespace":"x-namespace","key":"x-key","owner":"x-owner","lease_ms":1503}}}',
            '{"Json":{"state":"stale","value":"v","refresh":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheGetFresh('x-namespace', 'x-key', 'x-owner', 1503),
        ];
        yield 'cacheSetMissing' => [
            '{"Cache":{"SetMissing":{"namespace":"x-namespace","key":"x-key","ttl_ms":1502}}}',
            '{"Json":{"set":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetMissing('x-namespace', 'x-key', 1502),
        ];
        yield 'cacheWarm' => [
            '{"Cache":{"Warm":{"namespace":"x-namespace","entries":[{"key":"a","value":[120]},{"key":"b","value":[121,122]}],"ttl_ms":1502}}}',
            '{"Json":{"alreadyCached":1,"written":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheWarm('x-namespace', ['a' => 'x', 'b' => new Bytes('yz')], ttlMs: 1502),
        ];
        yield 'cacheWarm with only what it requires' => [
            '{"Cache":{"Warm":{"namespace":"x-namespace","entries":[{"key":"a","value":[120]},{"key":"b","value":[121,122]}],"ttl_ms":null}}}',
            '{"Json":{"alreadyCached":1,"written":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheWarm('x-namespace', ['a' => 'x', 'b' => new Bytes('yz')]),
        ];
        yield 'cacheMGet' => [
            '{"Cache":{"MGet":{"namespace":"x-namespace","keys":["p","q"]}}}',
            '{"CacheValues":[[49],null,[50]]}',
            null,
            static fn (Client $db): mixed => $db->cacheMGet('x-namespace', ['p', 'q']),
        ];
        yield 'cacheMSet' => [
            '{"Cache":{"MSet":{"namespace":"x-namespace","entries":[{"key":"a","value":[120]},{"key":"b","value":[121,122]}],"ttl_ms":1502}}}',
            '{"Json":{"set":2}}',
            null,
            static fn (Client $db): mixed => $db->cacheMSet('x-namespace', ['a' => 'x', 'b' => new Bytes('yz')], ttlMs: 1502),
        ];
        yield 'cacheMSet with only what it requires' => [
            '{"Cache":{"MSet":{"namespace":"x-namespace","entries":[{"key":"a","value":[120]},{"key":"b","value":[121,122]}],"ttl_ms":null}}}',
            '{"Json":{"set":2}}',
            null,
            static fn (Client $db): mixed => $db->cacheMSet('x-namespace', ['a' => 'x', 'b' => new Bytes('yz')]),
        ];
        yield 'cacheSetIf' => [
            '{"Cache":{"SetIf":{"namespace":"x-namespace","key":"x-key","value":[97,98],"condition":"IfAbsent","expiry":{"Set":{"ttl_ms":1500}}}}}',
            '{"Json":{"set":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetIf('x-namespace', 'x-key', 'ab', condition: SetCondition::IfAbsent, expiry: CacheExpiry::set(1500)),
        ];
        yield 'cacheSetIf with only what it requires' => [
            '{"Cache":{"SetIf":{"namespace":"x-namespace","key":"x-key","value":[97,98],"condition":"Always","expiry":"Clear"}}}',
            '{"Json":{"set":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetIf('x-namespace', 'x-key', 'ab'),
        ];
        yield 'cacheZAdd' => [
            '{"Cache":{"ZAdd":{"namespace":"x-namespace","key":"x-key","members":[{"score":1.5,"member":[97]},{"score":2.0,"member":[98]}]}}}',
            '{"Json":{"added":3,"updated":0}}',
            null,
            static fn (Client $db): mixed => $db->cacheZAdd('x-namespace', 'x-key', ['a' => 1.5, 'b' => 2.0]),
        ];
        yield 'cacheZRem' => [
            '{"Cache":{"ZRem":{"namespace":"x-namespace","key":"x-key","members":[[97],[98,99]]}}}',
            '{"Json":{"removed":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheZRem('x-namespace', 'x-key', ['a', new Bytes('bc')]),
        ];
        yield 'cacheZScore' => [
            '{"Cache":{"ZScore":{"namespace":"x-namespace","key":"x-key","member":[97,98]}}}',
            '{"Json":{"score":1.5}}',
            null,
            static fn (Client $db): mixed => $db->cacheZScore('x-namespace', 'x-key', 'ab'),
        ];
        yield 'cacheZCard' => [
            '{"Cache":{"ZCard":{"namespace":"x-namespace","key":"x-key"}}}',
            '{"Json":{"cardinality":2}}',
            null,
            static fn (Client $db): mixed => $db->cacheZCard('x-namespace', 'x-key'),
        ];
        yield 'cacheZRank' => [
            '{"Cache":{"ZRank":{"namespace":"x-namespace","key":"x-key","member":[97,98],"rev":true}}}',
            '{"Json":{"rank":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheZRank('x-namespace', 'x-key', 'ab', rev: true),
        ];
        yield 'cacheZRank with only what it requires' => [
            '{"Cache":{"ZRank":{"namespace":"x-namespace","key":"x-key","member":[97,98],"rev":false}}}',
            '{"Json":{"rank":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheZRank('x-namespace', 'x-key', 'ab'),
        ];
        yield 'cacheZRange' => [
            '{"Cache":{"ZRange":{"namespace":"x-namespace","key":"x-key","start":5,"stop":6,"rev":true,"with_scores":true}}}',
            '{"Json":{"count":2,"members":[{"member":[97],"score":1.5},{"member":[98],"score":2.0}]}}',
            null,
            static fn (Client $db): mixed => $db->cacheZRange('x-namespace', 'x-key', 5, 6, rev: true, withScores: true),
        ];
        yield 'cacheZRange with only what it requires' => [
            '{"Cache":{"ZRange":{"namespace":"x-namespace","key":"x-key","start":5,"stop":6,"rev":false,"with_scores":false}}}',
            '{"Json":{"count":2,"members":[{"member":[97],"score":1.5},{"member":[98],"score":2.0}]}}',
            null,
            static fn (Client $db): mixed => $db->cacheZRange('x-namespace', 'x-key', 5, 6),
        ];
        yield 'cacheZRangeByScore' => [
            '{"Cache":{"ZRangeByScore":{"namespace":"x-namespace","key":"x-key","min":{"value":1.5,"exclusive":false},"max":{"value":9.0,"exclusive":true},"rev":true,"with_scores":true,"limit":[2,9]}}}',
            '{"Json":{"count":1,"members":[[97]]}}',
            null,
            static fn (Client $db): mixed => $db->cacheZRangeByScore('x-namespace', 'x-key', ScoreBound::inclusive(1.5), ScoreBound::exclusive(9.0), rev: true, withScores: true, limit: [2, 9]),
        ];
        yield 'cacheZRangeByScore with only what it requires' => [
            '{"Cache":{"ZRangeByScore":{"namespace":"x-namespace","key":"x-key","min":{"value":1.5,"exclusive":false},"max":{"value":9.0,"exclusive":true},"rev":false,"with_scores":false,"limit":null}}}',
            '{"Json":{"count":1,"members":[[97]]}}',
            null,
            static fn (Client $db): mixed => $db->cacheZRangeByScore('x-namespace', 'x-key', ScoreBound::inclusive(1.5), ScoreBound::exclusive(9.0)),
        ];
        yield 'cacheZIncrBy' => [
            '{"Cache":{"ZIncrBy":{"namespace":"x-namespace","key":"x-key","member":[97,98],"by":4.5}}}',
            '{"Json":{"score":3.75}}',
            null,
            static fn (Client $db): mixed => $db->cacheZIncrBy('x-namespace', 'x-key', 'ab', 4.5),
        ];
        yield 'cacheLockAcquire' => [
            '{"Cache":{"LockAcquire":{"namespace":"x-namespace","key":"x-key","owner":"x-owner","ttl_ms":1503}}}',
            '{"Json":{"acquired":true,"expiresAtMs":1791870324210,"holder":"o1","token":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheLockAcquire('x-namespace', 'x-key', 'x-owner', 1503),
        ];
        yield 'cacheLockRenew' => [
            '{"Cache":{"LockRenew":{"namespace":"x-namespace","key":"x-key","owner":"x-owner","ttl_ms":1503}}}',
            '{"Json":{"expiresAtMs":1791870324268,"renewed":true,"token":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheLockRenew('x-namespace', 'x-key', 'x-owner', 1503),
        ];
        yield 'cacheLockRelease' => [
            '{"Cache":{"LockRelease":{"namespace":"x-namespace","key":"x-key","owner":"x-owner"}}}',
            '{"Json":{"released":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheLockRelease('x-namespace', 'x-key', 'x-owner'),
        ];
        yield 'cacheSetBit' => [
            '{"Cache":{"SetBit":{"namespace":"x-namespace","key":"x-key","offset":5,"value":true}}}',
            '{"Json":{"previous":0}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetBit('x-namespace', 'x-key', 5, true),
        ];
        yield 'cacheGetBit' => [
            '{"Cache":{"GetBit":{"namespace":"x-namespace","key":"x-key","offset":5}}}',
            '{"Json":{"bit":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheGetBit('x-namespace', 'x-key', 5),
        ];
        yield 'cacheBitCount' => [
            '{"Cache":{"BitCount":{"namespace":"x-namespace","key":"x-key","range":[2,9]}}}',
            '{"Json":{"count":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheBitCount('x-namespace', 'x-key', range: [2, 9]),
        ];
        yield 'cacheBitCount with only what it requires' => [
            '{"Cache":{"BitCount":{"namespace":"x-namespace","key":"x-key","range":null}}}',
            '{"Json":{"count":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheBitCount('x-namespace', 'x-key'),
        ];
        yield 'cacheBitPos' => [
            '{"Cache":{"BitPos":{"namespace":"x-namespace","key":"x-key","bit":true,"range":[2,9]}}}',
            '{"Json":{"position":7}}',
            null,
            static fn (Client $db): mixed => $db->cacheBitPos('x-namespace', 'x-key', true, range: [2, 9]),
        ];
        yield 'cacheBitPos with only what it requires' => [
            '{"Cache":{"BitPos":{"namespace":"x-namespace","key":"x-key","bit":true,"range":null}}}',
            '{"Json":{"position":7}}',
            null,
            static fn (Client $db): mixed => $db->cacheBitPos('x-namespace', 'x-key', true),
        ];
        yield 'cacheBitOp' => [
            '{"Cache":{"BitOp":{"namespace":"x-namespace","op":"Or","dest":"x-dest","keys":["p","q"]}}}',
            '{"Json":{"length":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheBitOp('x-namespace', BitOp::Or, 'x-dest', ['p', 'q']),
        ];
        yield 'cachePfAdd' => [
            '{"Cache":{"PfAdd":{"namespace":"x-namespace","key":"x-key","elements":[[97],[98,99]]}}}',
            '{"Json":{"changed":true}}',
            null,
            static fn (Client $db): mixed => $db->cachePfAdd('x-namespace', 'x-key', ['a', new Bytes('bc')]),
        ];
        yield 'cachePfCount' => [
            '{"Cache":{"PfCount":{"namespace":"x-namespace","keys":["p","q"]}}}',
            '{"Json":{"count":4}}',
            null,
            static fn (Client $db): mixed => $db->cachePfCount('x-namespace', ['p', 'q']),
        ];
        yield 'cachePfMerge' => [
            '{"Cache":{"PfMerge":{"namespace":"x-namespace","dest":"x-dest","sources":["p","q"]}}}',
            '{"Json":{"merged":true}}',
            null,
            static fn (Client $db): mixed => $db->cachePfMerge('x-namespace', 'x-dest', ['p', 'q']),
        ];
        yield 'cacheLMove' => [
            '{"Cache":{"LMove":{"namespace":"x-namespace","source":"x-source","destination":"x-destination","from":"Right","to":"Right"}}}',
            '{"CacheValue":[97]}',
            null,
            static fn (Client $db): mixed => $db->cacheLMove('x-namespace', 'x-source', 'x-destination', ListEnd::Right, ListEnd::Right),
        ];
        yield 'cacheExpireAt' => [
            '{"Cache":{"ExpireAt":{"namespace":"x-namespace","key":"x-key","at_ms":1700000000000}}}',
            '{"Json":{"deleted":false,"updated":true}}',
            null,
            static fn (Client $db): mixed => $db->cacheExpireAt('x-namespace', 'x-key', 1700000000000),
        ];
        yield 'cacheStats' => [
            '{"Cache":"Stats"}',
            '{"Json":{"hits":26,"misses":9,"hitRatio":0.74,"eviction":{"evicted":0,"policy":"lru"}}}',
            null,
            static fn (Client $db): mixed => $db->cacheStats(),
        ];
        yield 'cacheFlushDatabase' => [
            '{"Cache":"FlushDatabase"}',
            '{"Json":{"cleared":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheFlushDatabase(),
        ];
        yield 'cacheAppend' => [
            '{"Cache":{"Append":{"namespace":"x-namespace","key":"x-key","value":[97,98]}}}',
            '{"Json":{"length":2}}',
            null,
            static fn (Client $db): mixed => $db->cacheAppend('x-namespace', 'x-key', 'ab'),
        ];
        yield 'cacheCompareAndSwap' => [
            '{"Cache":{"CompareAndSwap":{"namespace":"x-namespace","key":"x-key","expected":[97,98],"value":[97,98],"ttl_ms":1504}}}',
            '{"Json":{"current":"v1","swapped":false}}',
            null,
            static fn (Client $db): mixed => $db->cacheCompareAndSwap('x-namespace', 'x-key', 'ab', 'ab', ttlMs: 1504),
        ];
        yield 'cacheCompareAndSwap with only what it requires' => [
            '{"Cache":{"CompareAndSwap":{"namespace":"x-namespace","key":"x-key","expected":[97,98],"value":[97,98],"ttl_ms":null}}}',
            '{"Json":{"current":"v1","swapped":false}}',
            null,
            static fn (Client $db): mixed => $db->cacheCompareAndSwap('x-namespace', 'x-key', 'ab', 'ab'),
        ];
        yield 'cacheGetDel' => [
            '{"Cache":{"GetDel":{"namespace":"x-namespace","key":"x-key"}}}',
            '{"CacheValue":[97,98]}',
            null,
            static fn (Client $db): mixed => $db->cacheGetDel('x-namespace', 'x-key'),
        ];
        yield 'cacheGetSet' => [
            '{"Cache":{"GetSet":{"namespace":"x-namespace","key":"x-key","value":[97,98],"ttl_ms":1503}}}',
            '{"CacheValue":[49]}',
            null,
            static fn (Client $db): mixed => $db->cacheGetSet('x-namespace', 'x-key', 'ab', ttlMs: 1503),
        ];
        yield 'cacheGetSet with only what it requires' => [
            '{"Cache":{"GetSet":{"namespace":"x-namespace","key":"x-key","value":[97,98],"ttl_ms":null}}}',
            '{"CacheValue":[49]}',
            null,
            static fn (Client $db): mixed => $db->cacheGetSet('x-namespace', 'x-key', 'ab'),
        ];
        yield 'cacheGetEx' => [
            '{"Cache":{"GetEx":{"namespace":"x-namespace","key":"x-key","expiry":{"Set":{"ttl_ms":1500}}}}}',
            '{"CacheValue":[50]}',
            null,
            static fn (Client $db): mixed => $db->cacheGetEx('x-namespace', 'x-key', CacheExpiry::set(1500)),
        ];
        yield 'cacheLTrim' => [
            '{"Cache":{"LTrim":{"namespace":"x-namespace","key":"x-key","start":5,"stop":6}}}',
            '{"Json":{"length":1,"removed":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheLTrim('x-namespace', 'x-key', 5, 6),
        ];
        yield 'cacheSUnion' => [
            '{"Cache":{"SUnion":{"namespace":"x-namespace","keys":["p","q"]}}}',
            '{"Json":{"count":2,"members":[[97],[98]]}}',
            null,
            static fn (Client $db): mixed => $db->cacheSUnion('x-namespace', ['p', 'q']),
        ];
        yield 'cacheSInter' => [
            '{"Cache":{"SInter":{"namespace":"x-namespace","keys":["p","q"]}}}',
            '{"Json":{"count":1,"members":[[98]]}}',
            null,
            static fn (Client $db): mixed => $db->cacheSInter('x-namespace', ['p', 'q']),
        ];
        yield 'cacheSDiff' => [
            '{"Cache":{"SDiff":{"namespace":"x-namespace","keys":["p","q"]}}}',
            '{"Json":{"count":1,"members":[[97]]}}',
            null,
            static fn (Client $db): mixed => $db->cacheSDiff('x-namespace', ['p', 'q']),
        ];
        yield 'cacheSRandMember' => [
            '{"Cache":{"SRandMember":{"namespace":"x-namespace","key":"x-key","count":5}}}',
            '{"Json":{"count":1,"members":[[97]]}}',
            null,
            static fn (Client $db): mixed => $db->cacheSRandMember('x-namespace', 'x-key', count: 5),
        ];
        yield 'cacheSRandMember with only what it requires' => [
            '{"Cache":{"SRandMember":{"namespace":"x-namespace","key":"x-key","count":null}}}',
            '{"Json":{"count":1,"members":[[97]]}}',
            null,
            static fn (Client $db): mixed => $db->cacheSRandMember('x-namespace', 'x-key'),
        ];
        yield 'cacheHIncrBy' => [
            '{"Cache":{"HIncrBy":{"namespace":"x-namespace","key":"x-key","field":[97,98],"by":6}}}',
            '{"Json":{"value":5}}',
            null,
            static fn (Client $db): mixed => $db->cacheHIncrBy('x-namespace', 'x-key', 'ab', 6),
        ];
        yield 'cachePipeline' => [
            '{"Cache":{"Pipeline":{"ops":[{"Set":{"namespace":"n","key":"k","value":[118],"ttl_ms":null}},{"Get":{"namespace":"n","key":"k"}},"Ping"]}}}',
            '{"Json":{"results":[{"ok":{"Json":{"set":true}}},{"ok":{"CacheValue":[120]}},{"error":"invalid request: nope"}]}}',
            null,
            static fn (Client $db): mixed => $db->cachePipeline([CacheOp::set('n', 'k', 'v'), CacheOp::get('n', 'k'), CacheOp::ping()]),
        ];
        yield 'cacheTransaction' => [
            '{"Cache":{"Transaction":{"ops":[{"Set":{"namespace":"n","key":"k","value":[118],"ttl_ms":null}},{"Get":{"namespace":"n","key":"k"}},"Ping"]}}}',
            '{"Json":{"results":[{"ok":{"Json":{"set":true}}},{"ok":{"CacheValue":[120]}},{"error":"invalid request: nope"}]}}',
            null,
            static fn (Client $db): mixed => $db->cacheTransaction([CacheOp::set('n', 'k', 'v'), CacheOp::get('n', 'k'), CacheOp::ping()]),
        ];
        yield 'cacheScriptLoad' => [
            '{"Cache":{"ScriptLoad":{"name":"x-name","ops":[{"Set":{"namespace":"n","key":"k","value":[118],"ttl_ms":null}},{"Get":{"namespace":"n","key":"k"}},"Ping"]}}}',
            '{"Json":{"loaded":"s","ops":2}}',
            null,
            static fn (Client $db): mixed => $db->cacheScriptLoad('x-name', [CacheOp::set('n', 'k', 'v'), CacheOp::get('n', 'k'), CacheOp::ping()]),
        ];
        yield 'cacheScriptRun' => [
            '{"Cache":{"ScriptRun":{"name":"x-name","args":["p","q"]}}}',
            '{"Json":{"ops":[],"results":[{"ok":{"Json":{"set":true}}},{"ok":{"CacheValue":[120]}},{"error":"invalid request: nope"}]}}',
            null,
            static fn (Client $db): mixed => $db->cacheScriptRun('x-name', args: ['p', 'q']),
        ];
        yield 'cacheScriptRun with only what it requires' => [
            '{"Cache":{"ScriptRun":{"name":"x-name","args":[]}}}',
            '{"Json":{"ops":[],"results":[{"ok":{"Json":{"set":true}}},{"ok":{"CacheValue":[120]}},{"error":"invalid request: nope"}]}}',
            null,
            static fn (Client $db): mixed => $db->cacheScriptRun('x-name'),
        ];
        yield 'cacheHotKeys' => [
            '{"Cache":{"HotKeys":{"limit":3}}}',
            '{"Json":{}}',
            null,
            static fn (Client $db): mixed => $db->cacheHotKeys(limit: 3),
        ];
        yield 'cacheHotKeys with only what it requires' => [
            '{"Cache":{"HotKeys":{"limit":null}}}',
            '{"Json":{}}',
            null,
            static fn (Client $db): mixed => $db->cacheHotKeys(),
        ];
        yield 'cachePurgeExpired' => [
            '{"Cache":"PurgeExpired"}',
            '{"Json":{"purged":1}}',
            null,
            static fn (Client $db): mixed => $db->cachePurgeExpired(),
        ];
        yield 'cacheBLPop' => [
            '{"Cache":{"BLPop":{"namespace":"x-namespace","keys":["p","q"],"timeout_ms":1502}}}',
            '{"CacheValues":[[108,50],[97]]}',
            null,
            static fn (Client $db): mixed => $db->cacheBLPop('x-namespace', ['p', 'q'], 1502),
        ];
        yield 'cacheBRPop' => [
            '{"Cache":{"BRPop":{"namespace":"x-namespace","keys":["p","q"],"timeout_ms":1502}}}',
            '{"CacheValues":[[108,50],[97]]}',
            null,
            static fn (Client $db): mixed => $db->cacheBRPop('x-namespace', ['p', 'q'], 1502),
        ];
        yield 'cacheSetNamespaceLimit' => [
            '{"Cache":{"SetNamespaceLimit":{"namespace":"x-namespace","max_keys":4,"max_bytes":5}}}',
            '{"Json":{"bytes":0,"keys":0,"max_bytes":1000,"max_keys":2,"namespace":"n"}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetNamespaceLimit('x-namespace', maxKeys: 4, maxBytes: 5),
        ];
        yield 'cacheSetNamespaceLimit with only what it requires' => [
            '{"Cache":{"SetNamespaceLimit":{"namespace":"x-namespace","max_keys":null,"max_bytes":null}}}',
            '{"Json":{"bytes":0,"keys":0,"max_bytes":1000,"max_keys":2,"namespace":"n"}}',
            null,
            static fn (Client $db): mixed => $db->cacheSetNamespaceLimit('x-namespace'),
        ];
        yield 'cacheGetNamespaceLimit' => [
            '{"Cache":{"GetNamespaceLimit":{"namespace":"x-namespace"}}}',
            '{"Json":{"bytes":0,"keys":0,"max_bytes":null,"max_keys":null,"namespace":"n"}}',
            null,
            static fn (Client $db): mixed => $db->cacheGetNamespaceLimit('x-namespace'),
        ];
        yield 'cachePublish' => [
            '{"Cache":{"Publish":{"channel":"x-channel","message":"x-message"}}}',
            '{"Json":{"channel":"c","id":7}}',
            null,
            static fn (Client $db): mixed => $db->cachePublish('x-channel', 'x-message'),
        ];
        yield 'cachePoll' => [
            '{"Cache":{"Poll":{"channels":["p","q"],"after":4,"limit":5}}}',
            '{"Json":{"messages":[{"at_ms":1,"channel":"c","id":7,"message":"hello"}],"next":7}}',
            null,
            static fn (Client $db): mixed => $db->cachePoll(['p', 'q'], after: 4, limit: 5),
        ];
        yield 'cachePoll with only what it requires' => [
            '{"Cache":{"Poll":{"channels":["p","q"],"after":0,"limit":100}}}',
            '{"Json":{"messages":[{"at_ms":1,"channel":"c","id":7,"message":"hello"}],"next":7}}',
            null,
            static fn (Client $db): mixed => $db->cachePoll(['p', 'q']),
        ];
        yield 'docReplace' => [
            '{"Document":{"Replace":{"collection":"x-collection","id":"x-id","document":{"k":1,"name":"ada"},"upsert":true,"return":"Before","expected_version":8}}}',
            '{"Json":{"id":"a","inserted":false,"replaced":true}}',
            'tx-1',
            static fn (Client $db): mixed => $db->docReplace('x-collection', 'x-id', ['k' => 1, 'name' => 'ada'], upsert: true, returnDocument: ReturnDocument::Before, expectedVersion: 8, txn: 'tx-1'),
        ];
        yield 'docReplace with only what it requires' => [
            '{"Document":{"Replace":{"collection":"x-collection","id":"x-id","document":{"k":1,"name":"ada"},"upsert":false,"return":"None","expected_version":null}}}',
            '{"Json":{"id":"a","inserted":false,"replaced":true}}',
            null,
            static fn (Client $db): mixed => $db->docReplace('x-collection', 'x-id', ['k' => 1, 'name' => 'ada']),
        ];
        yield 'docInsertMany' => [
            '{"Document":{"InsertMany":{"collection":"x-collection","documents":[{"id":"a","n":1},{"id":"b"}]}}}',
            '{"Json":{"ids":["a","b"],"inserted":2}}',
            'tx-1',
            static fn (Client $db): mixed => $db->docInsertMany('x-collection', [['id' => 'a', 'n' => 1], ['id' => 'b']], txn: 'tx-1'),
        ];
        yield 'docInsertMany with only what it requires' => [
            '{"Document":{"InsertMany":{"collection":"x-collection","documents":[{"id":"a","n":1},{"id":"b"}]}}}',
            '{"Json":{"ids":["a","b"],"inserted":2}}',
            null,
            static fn (Client $db): mixed => $db->docInsertMany('x-collection', [['id' => 'a', 'n' => 1], ['id' => 'b']]),
        ];
        yield 'docDeleteMany' => [
            '{"Document":{"DeleteMany":{"collection":"x-collection","filter":{"Eq":{"field":"city","value":"Pune"}}}}}',
            '{"Json":{"deleted":1}}',
            'tx-1',
            static fn (Client $db): mixed => $db->docDeleteMany('x-collection', Filter::eq('city', 'Pune'), txn: 'tx-1'),
        ];
        yield 'docDeleteMany with only what it requires' => [
            '{"Document":{"DeleteMany":{"collection":"x-collection","filter":{"Eq":{"field":"city","value":"Pune"}}}}}',
            '{"Json":{"deleted":1}}',
            null,
            static fn (Client $db): mixed => $db->docDeleteMany('x-collection', Filter::eq('city', 'Pune')),
        ];
        yield 'docRenameCollection' => [
            '{"Document":{"RenameCollection":{"collection":"x-collection","to":"x-to"}}}',
            '{"Json":{"renamed":true,"documents":7,"indexes":1}}',
            null,
            static fn (Client $db): mixed => $db->docRenameCollection('x-collection', 'x-to'),
        ];
        yield 'docPurgeExpired' => [
            '{"Document":{"PurgeExpired":{"collection":"x-collection"}}}',
            '{"Json":{"more":false,"purged":0}}',
            null,
            static fn (Client $db): mixed => $db->docPurgeExpired('x-collection'),
        ];
        yield 'docExplain' => [
            '{"Document":{"Explain":{"collection":"x-collection","filter":{"Eq":{"field":"city","value":"Pune"}},"limit":5,"sort":[{"id":"a","n":1},{"id":"b"}],"skip":7}}}',
            '{"Json":{"plan":"FindScan","index_used":false,"rows_examined":4,"rows_returned":1}}',
            null,
            static fn (Client $db): mixed => $db->docExplain('x-collection', filter: Filter::eq('city', 'Pune'), limit: 5, sort: [['id' => 'a', 'n' => 1], ['id' => 'b']], skip: 7),
        ];
        yield 'docExplain with only what it requires' => [
            '{"Document":{"Explain":{"collection":"x-collection","filter":"All","limit":null,"sort":[],"skip":null}}}',
            '{"Json":{"plan":"FindScan","index_used":false,"rows_examined":4,"rows_returned":1}}',
            null,
            static fn (Client $db): mixed => $db->docExplain('x-collection'),
        ];
        yield 'docBeginTransaction' => [
            '{"Document":{"BeginTransaction":{"serializable":true}}}',
            '{"Json":{"serializable":false,"txn":"dtx-1-9"}}',
            null,
            static fn (Client $db): mixed => $db->docBeginTransaction(serializable: true),
        ];
        yield 'docBeginTransaction with only what it requires' => [
            '{"Document":{"BeginTransaction":{"serializable":false}}}',
            '{"Json":{"serializable":false,"txn":"dtx-1-9"}}',
            null,
            static fn (Client $db): mixed => $db->docBeginTransaction(),
        ];
        yield 'docCommitTransaction' => [
            '{"Document":"CommitTransaction"}',
            '{"Json":{"committed":true,"writes":2}}',
            'tx-1',
            static fn (Client $db): mixed => $db->docCommitTransaction('tx-1'),
        ];
        yield 'docRollbackTransaction' => [
            '{"Document":"RollbackTransaction"}',
            '{"Json":{"rolled_back":true}}',
            'tx-1',
            static fn (Client $db): mixed => $db->docRollbackTransaction('tx-1'),
        ];
        yield 'docRebuildIndex' => [
            '{"Document":{"RebuildIndex":{"collection":"x-collection","index_name":"x-index_name"}}}',
            '{"Json":{"documents":3,"entries":3,"rebuilt":"by_n"}}',
            null,
            static fn (Client $db): mixed => $db->docRebuildIndex('x-collection', 'x-index_name'),
        ];
        yield 'docSetCollectionOptions' => [
            '{"Document":{"SetCollectionOptions":{"collection":"x-collection","options":{"k":1,"name":"ada"}}}}',
            '{"Json":{"documents_checked":3,"updated":true}}',
            null,
            static fn (Client $db): mixed => $db->docSetCollectionOptions('x-collection', ['k' => 1, 'name' => 'ada']),
        ];
        yield 'docGetCollectionOptions' => [
            '{"Document":{"GetCollectionOptions":{"collection":"x-collection"}}}',
            '{"Json":{"collection":"c","options":{"versioned":false}}}',
            null,
            static fn (Client $db): mixed => $db->docGetCollectionOptions('x-collection'),
        ];
        yield 'docBulkWrite' => [
            '{"Document":{"BulkWrite":{"collection":"x-collection","ops":[{"Insert":{"id":"a","document":{"n":1}}},{"UpdateOne":{"id":"a","update":{"set":{"n":2},"inc":{"m":1}},"upsert":true,"expected_version":3}},{"Replace":{"id":"a","document":{"n":3},"upsert":false,"expected_version":null}},{"Delete":{"id":"a","expected_version":null}}]}}}',
            '{"Json":{"deleted":1,"inserted":2,"inserted_ids":["b1","x"],"replaced":1,"updated":1,"upserted":1}}',
            'tx-1',
            static fn (Client $db): mixed => $db->docBulkWrite('x-collection', [BulkOp::insert(['n' => 1], 'a'), BulkOp::updateOne('a', set: ['n' => 2], inc: ['m' => 1], upsert: true, expectedVersion: 3), BulkOp::replace('a', ['n' => 3]), BulkOp::delete('a')], txn: 'tx-1'),
        ];
        yield 'docBulkWrite with only what it requires' => [
            '{"Document":{"BulkWrite":{"collection":"x-collection","ops":[{"Insert":{"id":"a","document":{"n":1}}},{"UpdateOne":{"id":"a","update":{"set":{"n":2},"inc":{"m":1}},"upsert":true,"expected_version":3}},{"Replace":{"id":"a","document":{"n":3},"upsert":false,"expected_version":null}},{"Delete":{"id":"a","expected_version":null}}]}}}',
            '{"Json":{"deleted":1,"inserted":2,"inserted_ids":["b1","x"],"replaced":1,"updated":1,"upserted":1}}',
            null,
            static fn (Client $db): mixed => $db->docBulkWrite('x-collection', [BulkOp::insert(['n' => 1], 'a'), BulkOp::updateOne('a', set: ['n' => 2], inc: ['m' => 1], upsert: true, expectedVersion: 3), BulkOp::replace('a', ['n' => 3]), BulkOp::delete('a')]),
        ];
        yield 'graphAddMany' => [
            '{"Graph":{"AddMany":{"graph":"x-graph","nodes":[{"id":"a","n":1},{"id":"b"}],"edges":[{"id":"a","n":1},{"id":"b"}]}}}',
            '{"Json":{"atomic":true,"edges":5,"nodes":5}}',
            null,
            static fn (Client $db): mixed => $db->graphAddMany('x-graph', nodes: [['id' => 'a', 'n' => 1], ['id' => 'b']], edges: [['id' => 'a', 'n' => 1], ['id' => 'b']]),
        ];
        yield 'graphAddMany with only what it requires' => [
            '{"Graph":{"AddMany":{"graph":"x-graph","nodes":[],"edges":[]}}}',
            '{"Json":{"atomic":true,"edges":5,"nodes":5}}',
            null,
            static fn (Client $db): mixed => $db->graphAddMany('x-graph'),
        ];
        yield 'graphRemoveMany' => [
            '{"Graph":{"RemoveMany":{"graph":"x-graph","nodes":["p","q"],"edges":["p","q"],"detach":true}}}',
            '{"Json":{"atomic":true,"edges_removed":2,"nodes_removed":1}}',
            null,
            static fn (Client $db): mixed => $db->graphRemoveMany('x-graph', nodes: ['p', 'q'], edges: ['p', 'q'], detach: true),
        ];
        yield 'graphRemoveMany with only what it requires' => [
            '{"Graph":{"RemoveMany":{"graph":"x-graph","nodes":[],"edges":[],"detach":false}}}',
            '{"Json":{"atomic":true,"edges_removed":2,"nodes_removed":1}}',
            null,
            static fn (Client $db): mixed => $db->graphRemoveMany('x-graph'),
        ];
        yield 'graphUpdateNode' => [
            '{"Graph":{"UpdateNode":{"graph":"x-graph","id":"x-id","properties":{"k":1,"name":"ada"},"add_labels":["p","q"],"remove_labels":["p","q"]}}}',
            '{"Json":{"id":"a","labels":["Person"],"properties":{"city":"Pune"}}}',
            null,
            static fn (Client $db): mixed => $db->graphUpdateNode('x-graph', 'x-id', properties: ['k' => 1, 'name' => 'ada'], addLabels: ['p', 'q'], removeLabels: ['p', 'q']),
        ];
        yield 'graphUpdateNode with only what it requires' => [
            '{"Graph":{"UpdateNode":{"graph":"x-graph","id":"x-id","properties":{},"add_labels":[],"remove_labels":[]}}}',
            '{"Json":{"id":"a","labels":["Person"],"properties":{"city":"Pune"}}}',
            null,
            static fn (Client $db): mixed => $db->graphUpdateNode('x-graph', 'x-id'),
        ];
        yield 'graphUpdateEdge' => [
            '{"Graph":{"UpdateEdge":{"graph":"x-graph","id":"x-id","properties":{"k":1,"name":"ada"},"label":"x-label"}}}',
            '{"Json":{"id":"e4","label":"LOVES","properties":{"since":2020},"to":"c","from":"a"}}',
            null,
            static fn (Client $db): mixed => $db->graphUpdateEdge('x-graph', 'x-id', properties: ['k' => 1, 'name' => 'ada'], label: 'x-label'),
        ];
        yield 'graphUpdateEdge with only what it requires' => [
            '{"Graph":{"UpdateEdge":{"graph":"x-graph","id":"x-id","properties":{},"label":null}}}',
            '{"Json":{"id":"e4","label":"LOVES","properties":{"since":2020},"to":"c","from":"a"}}',
            null,
            static fn (Client $db): mixed => $db->graphUpdateEdge('x-graph', 'x-id'),
        ];
        yield 'graphCopy' => [
            '{"Graph":{"CopyGraph":{"graph":"x-graph","to":"x-to"}}}',
            '{"Json":{"copied":true,"edges":4,"nodes":8,"to":"g2"}}',
            null,
            static fn (Client $db): mixed => $db->graphCopy('x-graph', 'x-to'),
        ];
        yield 'graphDfs' => [
            '{"Graph":{"Dfs":{"graph":"x-graph","start":"x-start","direction":"incoming","label":"x-label","max_depth":7,"limit":8}}}',
            '{"Json":{"count":1,"nodes":[{"depth":0,"id":"a"}],"order":"depth_first","truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphDfs('x-graph', 'x-start', direction: GraphDirection::Incoming, label: 'x-label', maxDepth: 7, limit: 8),
        ];
        yield 'graphDfs with only what it requires' => [
            '{"Graph":{"Dfs":{"graph":"x-graph","start":"x-start","direction":"outgoing","label":null,"max_depth":null,"limit":null}}}',
            '{"Json":{"count":1,"nodes":[{"depth":0,"id":"a"}],"order":"depth_first","truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphDfs('x-graph', 'x-start'),
        ];
        yield 'graphConnectedComponents' => [
            '{"Graph":{"ConnectedComponents":{"graph":"x-graph","kind":"strong","label":"x-label","limit":6}}}',
            '{"Json":{"components":[{"nodes":["a","b"],"size":2,"truncated":false}],"count":1,"kind":"weak","largest":2,"truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphConnectedComponents('x-graph', kind: ComponentKind::Strong, label: 'x-label', limit: 6),
        ];
        yield 'graphConnectedComponents with only what it requires' => [
            '{"Graph":{"ConnectedComponents":{"graph":"x-graph","kind":"weak","label":null,"limit":null}}}',
            '{"Json":{"components":[{"nodes":["a","b"],"size":2,"truncated":false}],"count":1,"kind":"weak","largest":2,"truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphConnectedComponents('x-graph'),
        ];
        yield 'graphDetectCycle' => [
            '{"Graph":{"DetectCycle":{"graph":"x-graph","directed":false,"label":"x-label"}}}',
            '{"Json":{"cycle":{"edges":["e1"],"nodes":["a"]},"directed":true,"hasCycle":true}}',
            null,
            static fn (Client $db): mixed => $db->graphDetectCycle('x-graph', directed: false, label: 'x-label'),
        ];
        yield 'graphDetectCycle with only what it requires' => [
            '{"Graph":{"DetectCycle":{"graph":"x-graph","directed":true,"label":null}}}',
            '{"Json":{"cycle":{"edges":["e1"],"nodes":["a"]},"directed":true,"hasCycle":true}}',
            null,
            static fn (Client $db): mixed => $db->graphDetectCycle('x-graph'),
        ];
        yield 'graphStats' => [
            '{"Graph":{"GraphStats":{"graph":"x-graph"}}}',
            '{"Json":{"nodes":5,"edges":5,"selfLoops":0,"danglingEdges":0}}',
            null,
            static fn (Client $db): mixed => $db->graphStats('x-graph'),
        ];
        yield 'graphSubgraph' => [
            '{"Graph":{"Subgraph":{"graph":"x-graph","seeds":["p","q"],"direction":"incoming","label":"x-label","max_depth":7,"limit":8}}}',
            '{"Json":{"node_count":1,"edge_count":0,"nodes":[{"depth":0,"id":"a"}],"edges":[]}}',
            null,
            static fn (Client $db): mixed => $db->graphSubgraph('x-graph', ['p', 'q'], direction: GraphDirection::Incoming, label: 'x-label', maxDepth: 7, limit: 8),
        ];
        yield 'graphSubgraph with only what it requires' => [
            '{"Graph":{"Subgraph":{"graph":"x-graph","seeds":["p","q"],"direction":"both","label":null,"max_depth":null,"limit":null}}}',
            '{"Json":{"node_count":1,"edge_count":0,"nodes":[{"depth":0,"id":"a"}],"edges":[]}}',
            null,
            static fn (Client $db): mixed => $db->graphSubgraph('x-graph', ['p', 'q']),
        ];
        yield 'graphSchema' => [
            '{"Graph":{"GraphSchema":{"graph":"x-graph"}}}',
            '{"Json":{"nodes":5,"edges":5,"node_labels":[],"edge_types":[]}}',
            null,
            static fn (Client $db): mixed => $db->graphSchema('x-graph'),
        ];
        yield 'graphKShortestPaths' => [
            '{"Graph":{"KShortestPaths":{"graph":"x-graph","from":"x-from","to":"x-to","k":6,"direction":"incoming","label":"x-label","weight_property":"x-weight_property"}}}',
            '{"Json":{"count":1,"k":3,"paths":[{"cost":1.0,"edges":["e4"],"hops":1,"nodes":["a","c"]}]}}',
            null,
            static fn (Client $db): mixed => $db->graphKShortestPaths('x-graph', 'x-from', 'x-to', k: 6, direction: GraphDirection::Incoming, label: 'x-label', weightProperty: 'x-weight_property'),
        ];
        yield 'graphKShortestPaths with only what it requires' => [
            '{"Graph":{"KShortestPaths":{"graph":"x-graph","from":"x-from","to":"x-to","k":null,"direction":"outgoing","label":null,"weight_property":null}}}',
            '{"Json":{"count":1,"k":3,"paths":[{"cost":1.0,"edges":["e4"],"hops":1,"nodes":["a","c"]}]}}',
            null,
            static fn (Client $db): mixed => $db->graphKShortestPaths('x-graph', 'x-from', 'x-to'),
        ];
        yield 'graphAllPaths' => [
            '{"Graph":{"AllPaths":{"graph":"x-graph","from":"x-from","to":"x-to","direction":"incoming","label":"x-label","max_depth":8,"limit":9}}}',
            '{"Json":{"complete":true,"count":1,"paths":[{"cost":1.0,"edges":["e4"],"hops":1,"nodes":["a","c"]}],"stopped_by":null}}',
            null,
            static fn (Client $db): mixed => $db->graphAllPaths('x-graph', 'x-from', 'x-to', direction: GraphDirection::Incoming, label: 'x-label', maxDepth: 8, limit: 9),
        ];
        yield 'graphAllPaths with only what it requires' => [
            '{"Graph":{"AllPaths":{"graph":"x-graph","from":"x-from","to":"x-to","direction":"outgoing","label":null,"max_depth":null,"limit":null}}}',
            '{"Json":{"complete":true,"count":1,"paths":[{"cost":1.0,"edges":["e4"],"hops":1,"nodes":["a","c"]}],"stopped_by":null}}',
            null,
            static fn (Client $db): mixed => $db->graphAllPaths('x-graph', 'x-from', 'x-to'),
        ];
        yield 'graphCentrality' => [
            '{"Graph":{"Centrality":{"graph":"x-graph","measure":"closeness","directed":false,"label":"x-label","limit":7,"iterations":8,"tolerance":7.5}}}',
            '{"Json":{"directed":true,"measure":"betweenness","nodes":5,"results":[{"id":"c","score":0.25}]}}',
            null,
            static fn (Client $db): mixed => $db->graphCentrality('x-graph', CentralityMeasure::Closeness, directed: false, label: 'x-label', limit: 7, iterations: 8, tolerance: 7.5),
        ];
        yield 'graphCentrality with only what it requires' => [
            '{"Graph":{"Centrality":{"graph":"x-graph","measure":"closeness","directed":true,"label":null,"limit":null,"iterations":null,"tolerance":null}}}',
            '{"Json":{"directed":true,"measure":"betweenness","nodes":5,"results":[{"id":"c","score":0.25}]}}',
            null,
            static fn (Client $db): mixed => $db->graphCentrality('x-graph', CentralityMeasure::Closeness),
        ];
        yield 'graphCommunities' => [
            '{"Graph":{"Communities":{"graph":"x-graph","label":"x-label","iterations":5,"limit":6}}}',
            '{"Json":{"algorithm":"louvain","communities":[{"nodes":["a","b"],"size":2,"truncated":false}],"count":1,"modularity":0.0}}',
            null,
            static fn (Client $db): mixed => $db->graphCommunities('x-graph', label: 'x-label', iterations: 5, limit: 6),
        ];
        yield 'graphCommunities with only what it requires' => [
            '{"Graph":{"Communities":{"graph":"x-graph","label":null,"iterations":null,"limit":null}}}',
            '{"Json":{"algorithm":"louvain","communities":[{"nodes":["a","b"],"size":2,"truncated":false}],"count":1,"modularity":0.0}}',
            null,
            static fn (Client $db): mixed => $db->graphCommunities('x-graph'),
        ];
        yield 'graphTriangleCount' => [
            '{"Graph":{"TriangleCount":{"graph":"x-graph","label":"x-label","limit":5}}}',
            '{"Json":{"triangles":1,"transitivity":0.6,"average_clustering":0.46,"nodes":[{"clustering":1.0,"id":"a","triangles":1}]}}',
            null,
            static fn (Client $db): mixed => $db->graphTriangleCount('x-graph', label: 'x-label', limit: 5),
        ];
        yield 'graphTriangleCount with only what it requires' => [
            '{"Graph":{"TriangleCount":{"graph":"x-graph","label":null,"limit":null}}}',
            '{"Json":{"triangles":1,"transitivity":0.6,"average_clustering":0.46,"nodes":[{"clustering":1.0,"id":"a","triangles":1}]}}',
            null,
            static fn (Client $db): mixed => $db->graphTriangleCount('x-graph'),
        ];
        yield 'graphNodeSimilarity' => [
            '{"Graph":{"NodeSimilarity":{"graph":"x-graph","node":"x-node","direction":"incoming","label":"x-label","metric":"overlap","limit":8}}}',
            '{"Json":{"count":1,"metric":"jaccard","node":"a","results":[{"id":"d","score":0.5}]}}',
            null,
            static fn (Client $db): mixed => $db->graphNodeSimilarity('x-graph', 'x-node', direction: GraphDirection::Incoming, label: 'x-label', metric: SimilarityMetric::Overlap, limit: 8),
        ];
        yield 'graphNodeSimilarity with only what it requires' => [
            '{"Graph":{"NodeSimilarity":{"graph":"x-graph","node":"x-node","direction":"both","label":null,"metric":"jaccard","limit":null}}}',
            '{"Json":{"count":1,"metric":"jaccard","node":"a","results":[{"id":"d","score":0.5}]}}',
            null,
            static fn (Client $db): mixed => $db->graphNodeSimilarity('x-graph', 'x-node'),
        ];
        yield 'graphCheckConsistency' => [
            '{"Graph":{"CheckConsistency":{"graph":"x-graph"}}}',
            '{"Json":{"consistent":true,"nodes":5,"edges":5}}',
            null,
            static fn (Client $db): mixed => $db->graphCheckConsistency('x-graph'),
        ];
        yield 'graphCreateNodeIndex' => [
            '{"Graph":{"CreateNodeIndex":{"graph":"x-graph","name":"x-name","properties":["p","q"],"label":"x-label"}}}',
            '{"Json":{"created":true,"name":"by_name"}}',
            null,
            static fn (Client $db): mixed => $db->graphCreateNodeIndex('x-graph', 'x-name', ['p', 'q'], label: 'x-label'),
        ];
        yield 'graphCreateNodeIndex with only what it requires' => [
            '{"Graph":{"CreateNodeIndex":{"graph":"x-graph","name":"x-name","properties":["p","q"],"label":null}}}',
            '{"Json":{"created":true,"name":"by_name"}}',
            null,
            static fn (Client $db): mixed => $db->graphCreateNodeIndex('x-graph', 'x-name', ['p', 'q']),
        ];
        yield 'graphCreateConstraint' => [
            '{"Graph":{"CreateConstraint":{"graph":"x-graph","name":"x-name","label":"x-label","property":"x-property","kind":"required","target":"edge"}}}',
            '{"Json":{"created":true,"kind":"unique","name":"u","target":"node"}}',
            null,
            static fn (Client $db): mixed => $db->graphCreateConstraint('x-graph', 'x-name', 'x-label', 'x-property', ConstraintKind::Required, target: ConstraintTarget::Edge),
        ];
        yield 'graphCreateConstraint with only what it requires' => [
            '{"Graph":{"CreateConstraint":{"graph":"x-graph","name":"x-name","label":"x-label","property":"x-property","kind":"required","target":"node"}}}',
            '{"Json":{"created":true,"kind":"unique","name":"u","target":"node"}}',
            null,
            static fn (Client $db): mixed => $db->graphCreateConstraint('x-graph', 'x-name', 'x-label', 'x-property', ConstraintKind::Required),
        ];
        yield 'graphDropSchemaObject' => [
            '{"Graph":{"DropSchemaObject":{"graph":"x-graph","name":"x-name"}}}',
            '{"Json":{"dropped":true,"name":"u"}}',
            null,
            static fn (Client $db): mixed => $db->graphDropSchemaObject('x-graph', 'x-name'),
        ];
        yield 'graphListSchemaObjects' => [
            '{"Graph":{"ListSchemaObjects":{"graph":"x-graph"}}}',
            '{"Json":{"constraints":[],"indexes":[{"label":"Person","name":"by_name","properties":["name"]}]}}',
            null,
            static fn (Client $db): mixed => $db->graphListSchemaObjects('x-graph'),
        ];
        yield 'graphFindNodes' => [
            '{"Graph":{"FindNodes":{"graph":"x-graph","label":"x-label","properties":{"k":1,"name":"ada"},"limit":6}}}',
            '{"Json":{"count":1,"nodes":[{"id":"a","labels":["Person"],"properties":{"name":"ada"}}],"plan":"scan","truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphFindNodes('x-graph', label: 'x-label', properties: ['k' => 1, 'name' => 'ada'], limit: 6),
        ];
        yield 'graphFindNodes with only what it requires' => [
            '{"Graph":{"FindNodes":{"graph":"x-graph","label":null,"properties":{},"limit":null}}}',
            '{"Json":{"count":1,"nodes":[{"id":"a","labels":["Person"],"properties":{"name":"ada"}}],"plan":"scan","truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphFindNodes('x-graph'),
        ];
        yield 'graphImportCsv' => [
            '{"Graph":{"ImportCsv":{"graph":"x-graph","nodes":"x-nodes","edges":"x-edges"}}}',
            '{"Json":{"atomic":true,"edges":1,"nodes":2}}',
            null,
            static fn (Client $db): mixed => $db->graphImportCsv('x-graph', nodes: 'x-nodes', edges: 'x-edges'),
        ];
        yield 'graphImportCsv with only what it requires' => [
            '{"Graph":{"ImportCsv":{"graph":"x-graph","nodes":null,"edges":null}}}',
            '{"Json":{"atomic":true,"edges":1,"nodes":2}}',
            null,
            static fn (Client $db): mixed => $db->graphImportCsv('x-graph'),
        ];
        yield 'graphPageRank' => [
            '{"Graph":{"PageRank":{"graph":"x-graph","damping":2.5,"iterations":5,"tolerance":4.5,"label":"x-label","limit":8}}}',
            '{"Json":{"converged":true,"count":1,"damping":0.85,"iterations":19,"ranks":[{"id":"c","score":0.25}],"truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphPageRank('x-graph', damping: 2.5, iterations: 5, tolerance: 4.5, label: 'x-label', limit: 8),
        ];
        yield 'graphPageRank with only what it requires' => [
            '{"Graph":{"PageRank":{"graph":"x-graph","damping":null,"iterations":null,"tolerance":null,"label":null,"limit":null}}}',
            '{"Json":{"converged":true,"count":1,"damping":0.85,"iterations":19,"ranks":[{"id":"c","score":0.25}],"truncated":false}}',
            null,
            static fn (Client $db): mixed => $db->graphPageRank('x-graph'),
        ];
        yield 'graphExecute' => [
            '{"Graph":{"Execute":{"graph":"x-graph","cypher":"x-cypher"}}}',
            '{"Json":{"graph":"g","nodesCreated":1,"statements":1}}',
            'tx-1',
            static fn (Client $db): mixed => $db->graphExecute('x-graph', 'x-cypher', txn: 'tx-1'),
        ];
        yield 'graphExecute with only what it requires' => [
            '{"Graph":{"Execute":{"graph":"x-graph","cypher":"x-cypher"}}}',
            '{"Json":{"graph":"g","nodesCreated":1,"statements":1}}',
            null,
            static fn (Client $db): mixed => $db->graphExecute('x-graph', 'x-cypher'),
        ];
        yield 'graphBeginTransaction' => [
            '{"Graph":{"BeginTransaction":{"graph":"x-graph"}}}',
            '{"Json":{"transaction":"gtx-1-11"}}',
            null,
            static fn (Client $db): mixed => $db->graphBeginTransaction('x-graph'),
        ];
        yield 'graphCommitTransaction' => [
            '{"Graph":{"CommitTransaction":{"graph":"x-graph"}}}',
            '{"Json":{"committed":1,"statements":1,"nodesCreated":1}}',
            'tx-1',
            static fn (Client $db): mixed => $db->graphCommitTransaction('x-graph', 'tx-1'),
        ];
        yield 'graphRollbackTransaction' => [
            '{"Graph":{"RollbackTransaction":{"graph":"x-graph"}}}',
            '{"Json":{"rolled_back":1}}',
            'tx-1',
            static fn (Client $db): mixed => $db->graphRollbackTransaction('x-graph', 'tx-1'),
        ];
        yield 'vectorEmbed' => [
            '{"Vector":{"Embed":{"texts":["p","q"],"dimension":4}}}',
            '{"Json":{"dimension":4,"embedder":"hash-v1","vectors":[[0.5,0.5,0.0,-0.5]],"sparse":[]}}',
            null,
            static fn (Client $db): mixed => $db->vectorEmbed(['p', 'q'], 4),
        ];
        yield 'vectorUpsertText' => [
            '{"Vector":{"UpsertText":{"collection":"x-collection","items":[{"id":"a","n":1},{"id":"b"}]}}}',
            '{"Json":{"embedder":"hash-v1","upserted":2}}',
            null,
            static fn (Client $db): mixed => $db->vectorUpsertText('x-collection', [['id' => 'a', 'n' => 1], ['id' => 'b']]),
        ];
        yield 'vectorSetAlias' => [
            '{"Vector":{"SetAlias":{"alias":"x-alias","collection":"x-collection"}}}',
            '{"Json":{"alias":"a","collection":"c"}}',
            null,
            static fn (Client $db): mixed => $db->vectorSetAlias('x-alias', collection: 'x-collection'),
        ];
        yield 'vectorSetAlias with only what it requires' => [
            '{"Vector":{"SetAlias":{"alias":"x-alias","collection":null}}}',
            '{"Json":{"alias":"a","collection":"c"}}',
            null,
            static fn (Client $db): mixed => $db->vectorSetAlias('x-alias'),
        ];
        yield 'vectorListAliases' => [
            '{"Vector":"ListAliases"}',
            '{"Json":{"aliases":[{"alias":"a","collection":"c"}]}}',
            null,
            static fn (Client $db): mixed => $db->vectorListAliases(),
        ];
        yield 'vectorAddNamedVector' => [
            '{"Vector":{"AddNamedVector":{"collection":"x-collection","name":"x-name","dimension":5,"metric":"dot"}}}',
            '{"Json":{"collection":"c","dimension":2,"name":"title"}}',
            null,
            static fn (Client $db): mixed => $db->vectorAddNamedVector('x-collection', 'x-name', 5, metric: VectorMetric::Dot),
        ];
        yield 'vectorAddNamedVector with only what it requires' => [
            '{"Vector":{"AddNamedVector":{"collection":"x-collection","name":"x-name","dimension":5,"metric":"cosine"}}}',
            '{"Json":{"collection":"c","dimension":2,"name":"title"}}',
            null,
            static fn (Client $db): mixed => $db->vectorAddNamedVector('x-collection', 'x-name', 5),
        ];
        yield 'vectorUpsertNamed' => [
            '{"Vector":{"UpsertNamed":{"collection":"x-collection","id":"x-id","vectors":{"default":[1.0,0.0],"title":[0.5]},"metadata":{"k":1,"name":"ada"}}}}',
            '{"Json":{"id":"n1","vectors":2}}',
            null,
            static fn (Client $db): mixed => $db->vectorUpsertNamed('x-collection', 'x-id', ['default' => [1.0, 0.0], 'title' => [0.5]], metadata: ['k' => 1, 'name' => 'ada']),
        ];
        yield 'vectorUpsertNamed with only what it requires' => [
            '{"Vector":{"UpsertNamed":{"collection":"x-collection","id":"x-id","vectors":{"default":[1.0,0.0],"title":[0.5]},"metadata":null}}}',
            '{"Json":{"id":"n1","vectors":2}}',
            null,
            static fn (Client $db): mixed => $db->vectorUpsertNamed('x-collection', 'x-id', ['default' => [1.0, 0.0], 'title' => [0.5]]),
        ];
        yield 'vectorUpsertMany' => [
            '{"Vector":{"UpsertMany":{"collection":"x-collection","items":[{"id":"a","n":1},{"id":"b"}]}}}',
            '{"Json":{"upserted":4}}',
            null,
            static fn (Client $db): mixed => $db->vectorUpsertMany('x-collection', [['id' => 'a', 'n' => 1], ['id' => 'b']]),
        ];
        yield 'vectorDeleteMany' => [
            '{"Vector":{"DeleteMany":{"collection":"x-collection","ids":["p","q"]}}}',
            '{"Json":{"deleted":1}}',
            null,
            static fn (Client $db): mixed => $db->vectorDeleteMany('x-collection', ['p', 'q']),
        ];
        yield 'vectorSearchBatch' => [
            '{"Vector":{"SearchBatch":{"collection":"x-collection","vectors":[[1.0,0.0],[0.0,1.0]],"top_k":5,"filter":{"k":1,"name":"ada"},"min_score":5.5,"include_vectors":true,"offset":2,"exact":true,"using":"title"}}}',
            '{"Json":{"count":1,"results":[[{"id":"a","metadata":{"kind":"x"},"score":1.0}]]}}',
            null,
            static fn (Client $db): mixed => $db->vectorSearchBatch('x-collection', [[1.0, 0.0], [0.0, 1.0]], 5, filter: ['k' => 1, 'name' => 'ada'], minScore: 5.5, includeVectors: true, options: ['offset' => 2, 'exact' => true, 'using' => 'title']),
        ];
        yield 'vectorSearch with the newest options' => [
            '{"Vector":{"Search":{"collection":"x-collection","vector":[1.0,0.0],"top_k":5,"filter":null,"score_metric":"linf","filter_strategy":"exact","hybrid_alpha":0.25,"explain":true,"score_expr":"score * 2"}}}',
            '{"Json":{"count":1,"results":[{"id":"a","metadata":{"kind":"x"},"score":1.0}]}}',
            null,
            static fn (Client $db): mixed => $db->vectorSearch('x-collection', [1.0, 0.0], 5, options: ['score_metric' => 'linf', 'filter_strategy' => 'exact', 'hybrid_alpha' => 0.25, 'explain' => true, 'score_expr' => 'score * 2']),
        ];
        yield 'vectorCreateCollection with l1 and binary' => [
            '{"Vector":{"CreateCollection":{"collection":"x-collection","dimension":4,"metric":"l1","quantization":"binary"}}}',
            '{"Json":{"created":true}}',
            null,
            static fn (Client $db): mixed => $db->vectorCreateCollection('x-collection', 4, \TriCoreDb\VectorMetric::L1, \TriCoreDb\VectorQuantization::Binary),
        ];
        yield 'vectorSearchBatch with only what it requires' => [
            '{"Vector":{"SearchBatch":{"collection":"x-collection","vectors":[[1.0,0.0],[0.0,1.0]],"top_k":5,"filter":null,"min_score":null,"include_vectors":false}}}',
            '{"Json":{"count":1,"results":[[{"id":"a","metadata":{"kind":"x"},"score":1.0}]]}}',
            null,
            static fn (Client $db): mixed => $db->vectorSearchBatch('x-collection', [[1.0, 0.0], [0.0, 1.0]], 5),
        ];
        yield 'vectorDeleteByFilter' => [
            '{"Vector":{"DeleteByFilter":{"collection":"x-collection","filter":{"k":1,"name":"ada"}}}}',
            '{"Json":{"deleted":1}}',
            null,
            static fn (Client $db): mixed => $db->vectorDeleteByFilter('x-collection', ['k' => 1, 'name' => 'ada']),
        ];
        yield 'vectorUpdateByFilter' => [
            '{"Vector":{"UpdateByFilter":{"collection":"x-collection","filter":{"k":1,"name":"ada"},"set":{"k":1,"name":"ada"}}}}',
            '{"Json":{"updated":2}}',
            null,
            static fn (Client $db): mixed => $db->vectorUpdateByFilter('x-collection', ['k' => 1, 'name' => 'ada'], ['k' => 1, 'name' => 'ada']),
        ];
        yield 'vectorCount' => [
            '{"Vector":{"Count":{"collection":"x-collection","filter":{"k":1,"name":"ada"}}}}',
            '{"Json":{"count":4,"filtered":false}}',
            null,
            static fn (Client $db): mixed => $db->vectorCount('x-collection', filter: ['k' => 1, 'name' => 'ada']),
        ];
        yield 'vectorCount with only what it requires' => [
            '{"Vector":{"Count":{"collection":"x-collection","filter":null}}}',
            '{"Json":{"count":4,"filtered":false}}',
            null,
            static fn (Client $db): mixed => $db->vectorCount('x-collection'),
        ];
        yield 'vectorListPartitions' => [
            '{"Vector":{"ListPartitions":{"collection":"x-collection","field":"x-field"}}}',
            '{"Json":{"field":"_namespace","partitions":[{"count":2,"name":"n1"}],"unpartitioned":1}}',
            null,
            static fn (Client $db): mixed => $db->vectorListPartitions('x-collection', field: 'x-field'),
        ];
        yield 'vectorListPartitions with only what it requires' => [
            '{"Vector":{"ListPartitions":{"collection":"x-collection","field":"_namespace"}}}',
            '{"Json":{"field":"_namespace","partitions":[{"count":2,"name":"n1"}],"unpartitioned":1}}',
            null,
            static fn (Client $db): mixed => $db->vectorListPartitions('x-collection'),
        ];
        yield 'vectorRenameCollection' => [
            '{"Vector":{"RenameCollection":{"collection":"x-collection","to":"x-to"}}}',
            '{"Json":{"renamed":true}}',
            null,
            static fn (Client $db): mixed => $db->vectorRenameCollection('x-collection', 'x-to'),
        ];
        yield 'vectorRebuildIndex' => [
            '{"Vector":{"RebuildIndex":{"collection":"x-collection"}}}',
            '{"Json":{"build_ms":5,"persisted":true,"rebuilt":true,"tombstones_cleared":0,"vectors":5}}',
            null,
            static fn (Client $db): mixed => $db->vectorRebuildIndex('x-collection'),
        ];
        yield 'vectorIndexStats' => [
            '{"Vector":{"IndexStats":{"collection":"x-collection"}}}',
            '{"Json":{"collection":"c","flat_scan_threshold":256,"index":"flat","stored":5}}',
            null,
            static fn (Client $db): mixed => $db->vectorIndexStats('x-collection'),
        ];
        yield 'vectorMeasureRecall' => [
            '{"Vector":{"MeasureRecall":{"collection":"x-collection","sample":4,"top_k":5,"ef_search":6}}}',
            '{"Json":{"collection":"c","index":"flat","measured":false,"recall":1.0}}',
            null,
            static fn (Client $db): mixed => $db->vectorMeasureRecall('x-collection', sample: 4, topK: 5, efSearch: 6),
        ];
        yield 'vectorMeasureRecall with only what it requires' => [
            '{"Vector":{"MeasureRecall":{"collection":"x-collection","sample":null,"top_k":null,"ef_search":null}}}',
            '{"Json":{"collection":"c","index":"flat","measured":false,"recall":1.0}}',
            null,
            static fn (Client $db): mixed => $db->vectorMeasureRecall('x-collection'),
        ];
        yield 'vectorSearchMulti' => [
            '{"Vector":{"SearchMulti":{"collection":"x-collection","vectors":[[1.0,0.0],[0.0,1.0]],"top_k":5,"fusion":"max","filter":{"k":1,"name":"ada"}}}}',
            '{"Json":{"depth":12,"fusion":"rrf","queries":2,"results":[{"id":"a","matched":2,"metadata":{"kind":"x"},"score":0.03}]}}',
            null,
            static fn (Client $db): mixed => $db->vectorSearchMulti('x-collection', [[1.0, 0.0], [0.0, 1.0]], 5, fusion: FusionMethod::Max, filter: ['k' => 1, 'name' => 'ada']),
        ];
        yield 'vectorSearchMulti with only what it requires' => [
            '{"Vector":{"SearchMulti":{"collection":"x-collection","vectors":[[1.0,0.0],[0.0,1.0]],"top_k":5,"fusion":"rrf","filter":null}}}',
            '{"Json":{"depth":12,"fusion":"rrf","queries":2,"results":[{"id":"a","matched":2,"metadata":{"kind":"x"},"score":0.03}]}}',
            null,
            static fn (Client $db): mixed => $db->vectorSearchMulti('x-collection', [[1.0, 0.0], [0.0, 1.0]], 5),
        ];
        yield 'vectorSetCollectionConfig' => [
            '{"Vector":{"SetCollectionConfig":{"collection":"x-collection","normalize":true,"m":5,"ef_construction":6,"multi_tenant":true}}}',
            '{"Json":{"collection":"c","ef_construction":100,"m":8,"multi_tenant":false,"named":[],"normalize":false}}',
            null,
            static fn (Client $db): mixed => $db->vectorSetCollectionConfig('x-collection', normalize: true, m: 5, efConstruction: 6, multiTenant: true),
        ];
        yield 'vectorSetCollectionConfig with only what it requires' => [
            '{"Vector":{"SetCollectionConfig":{"collection":"x-collection","normalize":null,"m":null,"ef_construction":null,"multi_tenant":null}}}',
            '{"Json":{"collection":"c","ef_construction":100,"m":8,"multi_tenant":false,"named":[],"normalize":false}}',
            null,
            static fn (Client $db): mixed => $db->vectorSetCollectionConfig('x-collection'),
        ];
        yield 'vectorCopyCollection' => [
            '{"Vector":{"CopyCollection":{"collection":"x-collection","to":"x-to"}}}',
            '{"Json":{"copied":true}}',
            null,
            static fn (Client $db): mixed => $db->vectorCopyCollection('x-collection', 'x-to'),
        ];
        yield 'vectorSearchByExamples' => [
            '{"Vector":{"SearchByExamples":{"collection":"x-collection","top_k":4,"positive":["a",[0.0,1.0]],"negative":["a",[0.0,1.0]],"filter":{"k":1,"name":"ada"},"min_score":6.5,"include_vectors":true,"exclude_examples":false,"offset":2,"exact":true,"using":"title"}}}',
            '{"Json":{"examples":{"negative":1,"positive":2},"index":"flat","results":[{"id":"d","metadata":{"kind":"x"},"score":0.63}],"top_k":5}}',
            null,
            static fn (Client $db): mixed => $db->vectorSearchByExamples('x-collection', 4, positive: ['a', [0.0, 1.0]], negative: ['a', [0.0, 1.0]], filter: ['k' => 1, 'name' => 'ada'], minScore: 6.5, includeVectors: true, excludeExamples: false, options: ['offset' => 2, 'exact' => true, 'using' => 'title']),
        ];
        yield 'vectorSearchByExamples with only what it requires' => [
            '{"Vector":{"SearchByExamples":{"collection":"x-collection","top_k":4,"positive":[],"negative":[],"filter":null,"min_score":null,"include_vectors":false,"exclude_examples":true}}}',
            '{"Json":{"examples":{"negative":1,"positive":2},"index":"flat","results":[{"id":"d","metadata":{"kind":"x"},"score":0.63}],"top_k":5}}',
            null,
            static fn (Client $db): mixed => $db->vectorSearchByExamples('x-collection', 4),
        ];

        yield 'cacheGeoAdd' => [
            '{"Cache":{"GeoAdd":{"namespace":"n","key":"k","members":[{"member":[97],"lon":1,"lat":2}]}}}',
            '{"Json":{"added":1,"updated":0}}',
            null,
            static fn (Client $db): mixed => $db->cacheGeoAdd('n', 'k', [['member' => 'a', 'lon' => 1.0, 'lat' => 2.0]]),
        ];
        yield 'cacheGeoPos' => [
            '{"Cache":{"GeoPos":{"namespace":"n","key":"k","members":[[97],[98]]}}}',
            '{"Json":{"positions":[{"lon":1,"lat":2},null]}}',
            null,
            static fn (Client $db): mixed => $db->cacheGeoPos('n', 'k', ['a', 'b']),
        ];
        yield 'cacheGeoDist' => [
            '{"Cache":{"GeoDist":{"namespace":"n","key":"k","from":[97],"to":[98]}}}',
            '{"Json":{"distance_m":5}}',
            null,
            static fn (Client $db): mixed => $db->cacheGeoDist('n', 'k', 'a', 'b'),
        ];
        yield 'cacheGeoSearch' => [
            '{"Cache":{"GeoSearch":{"namespace":"n","key":"k","from":{"Point":{"lon":1,"lat":2}},"within":{"Radius":{"radius_m":1000}},"farthest_first":false,"limit":null}}}',
            '{"Json":{"count":0,"members":[]}}',
            null,
            static fn (Client $db): mixed => $db->cacheGeoSearch('n', 'k', CacheGeo::point(1.0, 2.0), CacheGeo::radius(1000.0)),
        ];
        yield 'cacheXGroupCreate' => [
            '{"Cache":{"XGroupCreate":{"namespace":"n","key":"k","group":"g","start":"$"}}}',
            '{"Json":{"created":true,"group":"g","last":"0-0"}}',
            null,
            static fn (Client $db): mixed => $db->cacheXGroupCreate('n', 'k', 'g'),
        ];
        yield 'cacheXReadGroup' => [
            '{"Cache":{"XReadGroup":{"namespace":"n","key":"k","group":"g","consumer":"c","count":null}}}',
            '{"Json":{"entries":[],"count":0}}',
            null,
            static fn (Client $db): mixed => $db->cacheXReadGroup('n', 'k', 'g', 'c'),
        ];
        yield 'cacheXAck' => [
            '{"Cache":{"XAck":{"namespace":"n","key":"k","group":"g","ids":["1-0"]}}}',
            '{"Json":{"acknowledged":1}}',
            null,
            static fn (Client $db): mixed => $db->cacheXAck('n', 'k', 'g', ['1-0']),
        ];
        yield 'cacheXPending' => [
            '{"Cache":{"XPending":{"namespace":"n","key":"k","group":"g"}}}',
            '{"Json":{"group":"g","pending":[],"count":0}}',
            null,
            static fn (Client $db): mixed => $db->cacheXPending('n', 'k', 'g'),
        ];
    }

    public function testResultsAreDecodedIntoPhpValues(): void
    {
        $reply = static fn (mixed $data): array => ScriptedPeer::response(['request_id' => 'r', 'status' => 'ok', 'data' => $data]);
        $peer = ScriptedPeer::start([
            $reply(['Json' => ['count' => 2, 'members' => [['member' => [97], 'score' => 1.5], [98]]]]),
            $reply(['Json' => ['state' => 'fresh', 'valueHex' => '009f']]),
            $reply(['CacheValues' => [[108], [97]]]),
            $reply(['CacheValues' => [null, null]]),
            $reply(['CacheValues' => [[49], null]]),
        ]);
        $db = $peer->connect();

        self::assertSame([['a', 1.5], 'b'], $db->cacheZRange('n', 'z', 0, -1));
        self::assertSame("\x00\x9f", $db->cacheGetFresh('n', 'k', 'me', 1000)['value']);
        self::assertSame(['l', 'a'], $db->cacheBLPop('n', ['l'], 10));
        self::assertNull($db->cacheBRPop('n', ['l'], 10));
        self::assertSame(['1', null], $db->cacheMGet('n', ['a', 'b']));
        $db->close();
    }

    public function testAnUnboundedScoreRangeIsSentAsTheLargestFiniteNumber(): void
    {
        self::assertSame(PHP_FLOAT_MAX, ScoreBound::highest()->value);
        self::assertSame(-PHP_FLOAT_MAX, ScoreBound::lowest()->value);
        $this->expectException(InvalidValueException::class);
        ScoreBound::inclusive(NAN);
    }
}
