<?php

declare(strict_types=1);

namespace TriCoreDb\Tests\Integration;

use PHPUnit\Framework\TestCase;
use TriCoreDb\BitOp;
use TriCoreDb\BulkOp;
use TriCoreDb\CacheExpiry;
use TriCoreDb\CacheOp;
use TriCoreDb\CentralityMeasure;
use TriCoreDb\Client;
use TriCoreDb\ComponentKind;
use TriCoreDb\ConstraintKind;
use TriCoreDb\ConstraintTarget;
use TriCoreDb\Exception\ServerException;
use TriCoreDb\Filter;
use TriCoreDb\FusionMethod;
use TriCoreDb\GraphDirection;
use TriCoreDb\ListEnd;
use TriCoreDb\ReturnDocument;
use TriCoreDb\ScoreBound;
use TriCoreDb\SetCondition;
use TriCoreDb\SimilarityMetric;
use TriCoreDb\Tests\Support\LiveServer;
use TriCoreDb\VectorMetric;

/**
 * The operations added for server 0.1.0-rc.3, against a real server. Without a
 * server these skip rather than fail.
 */
final class LiveOperationsTest extends TestCase
{
    private Client $db;

    protected function setUp(): void
    {
        $reason = LiveServer::skipReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        $this->db = LiveServer::shared()->connect();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testANestedBeginOpensABlockTheOuterTransactionOutlives(): void
    {
        $table = self::unique('nested');
        $this->db->execute("CREATE TABLE $table (id INT PRIMARY KEY, n INT)");

        $this->db->begin();
        $this->db->execute("INSERT INTO $table VALUES (?, ?)", [1, 1]);
        self::assertSame(1, $this->db->begin()['nested_depth']);
        $this->db->execute("INSERT INTO $table VALUES (?, ?)", [2, 2]);
        $this->db->rollback();
        self::assertTrue($this->db->inTransaction(), 'the rollback ended the inner block, not the transaction');

        $this->db->begin();
        $this->db->execute("INSERT INTO $table VALUES (?, ?)", [3, 3]);
        $this->db->commit();
        self::assertTrue($this->db->inTransaction(), 'the commit released the inner block, not the transaction');

        $this->db->commit();
        self::assertFalse($this->db->inTransaction());
        $ids = [];
        foreach ($this->db->query("SELECT id FROM $table ORDER BY id") as $row) {
            $ids[] = $row[0];
        }
        self::assertSame(['1', '3'], $ids, 'the outer write and the committed block survive; the rolled-back block is gone');
        $this->db->execute("DROP TABLE $table");
    }

    public function testSortedSetsRankRangeAndRescoreTheirMembers(): void
    {
        $ns = self::unique('zset');
        self::assertSame(3, $this->db->cacheZAdd($ns, 'z', ['a' => 1.5, 'b' => 2, 'c' => 3])['added']);
        self::assertSame(3, $this->db->cacheZCard($ns, 'z'));
        self::assertSame(1.5, $this->db->cacheZScore($ns, 'z', 'a'));
        self::assertNull($this->db->cacheZScore($ns, 'z', 'nobody'));
        self::assertSame(1, $this->db->cacheZRank($ns, 'z', 'b'));
        self::assertSame(0, $this->db->cacheZRank($ns, 'z', 'c', rev: true));
        self::assertNull($this->db->cacheZRank($ns, 'z', 'nobody'));

        self::assertSame([['a', 1.5], ['b', 2.0], ['c', 3.0]], $this->db->cacheZRange($ns, 'z', 0, -1, withScores: true));
        self::assertSame(['c'], $this->db->cacheZRange($ns, 'z', 0, 0, rev: true));
        self::assertSame(['b'], $this->db->cacheZRangeByScore($ns, 'z', ScoreBound::exclusive(1.5), ScoreBound::highest(), limit: [0, 1]));
        self::assertCount(3, $this->db->cacheZRangeByScore($ns, 'z', ScoreBound::lowest(), 3));

        self::assertSame(3.75, $this->db->cacheZIncrBy($ns, 'z', 'a', 2.25));
        self::assertSame(1, $this->db->cacheZRem($ns, 'z', ['c', 'nobody']));
    }

    public function testALockHasOneHolderAndATokenThatOnlyRises(): void
    {
        $ns = self::unique('lock');
        $first = $this->db->cacheLockAcquire($ns, 'job', 'worker-1', 30_000);
        self::assertTrue($first['acquired']);
        $second = $this->db->cacheLockAcquire($ns, 'job', 'worker-2', 30_000);
        self::assertFalse($second['acquired']);
        self::assertSame('worker-1', $second['holder']);
        $renewed = $this->db->cacheLockRenew($ns, 'job', 'worker-1', 30_000);
        self::assertTrue($renewed['renewed']);
        self::assertSame($first['token'], $renewed['token']);
        self::assertFalse($this->db->cacheLockRelease($ns, 'job', 'worker-2'));
        self::assertTrue($this->db->cacheLockRelease($ns, 'job', 'worker-1'));
        self::assertGreaterThan($first['token'], $this->db->cacheLockAcquire($ns, 'job', 'worker-2', 30_000)['token']);
    }

    public function testBitmapsAndHyperLogLogs(): void
    {
        $ns = self::unique('bits');
        self::assertSame(0, $this->db->cacheSetBit($ns, 'a', 7, true));
        self::assertSame(1, $this->db->cacheSetBit($ns, 'a', 7, true));
        self::assertSame(1, $this->db->cacheGetBit($ns, 'a', 7));
        self::assertSame(0, $this->db->cacheGetBit($ns, 'a', 6));
        self::assertSame(1, $this->db->cacheBitCount($ns, 'a'));
        self::assertSame(1, $this->db->cacheBitCount($ns, 'a', range: [0, 0]));
        self::assertSame(7, $this->db->cacheBitPos($ns, 'a', true));
        $this->db->cacheSetBit($ns, 'b', 0, true);
        self::assertSame(1, $this->db->cacheBitOp($ns, BitOp::Or, 'c', ['a', 'b']));
        self::assertSame("\x81", $this->db->cacheGet($ns, 'c'));

        self::assertTrue($this->db->cachePfAdd($ns, 'x', ['a', 'b', 'c']));
        $this->db->cachePfAdd($ns, 'y', ['c', 'd']);
        self::assertSame(3, $this->db->cachePfCount($ns, ['x']));
        self::assertSame(4, $this->db->cachePfCount($ns, ['x', 'y']));
        $this->db->cachePfMerge($ns, 'all', ['x', 'y']);
        self::assertSame(4, $this->db->cachePfCount($ns, ['all']));
    }

    public function testManyKeysConditionalWritesAndAtomicReadAndChange(): void
    {
        $ns = self::unique('multi');
        self::assertSame(2, $this->db->cacheMSet($ns, ['a' => '1', 'b' => '2']));
        self::assertSame(['1', null, '2', '1'], $this->db->cacheMGet($ns, ['a', 'missing', 'b', 'a']));
        $warmed = $this->db->cacheWarm($ns, ['a' => 'other', 'c' => '3']);
        self::assertSame([1, 1], [$warmed['written'], $warmed['alreadyCached']]);

        self::assertFalse($this->db->cacheSetIf($ns, 'k', 'v1', condition: SetCondition::IfPresent));
        self::assertTrue($this->db->cacheSetIf($ns, 'k', 'v1', condition: SetCondition::IfAbsent));
        self::assertTrue($this->db->cacheSetIf($ns, 'k', 'v2', condition: 'IfPresent', expiry: CacheExpiry::set(300_000)));
        self::assertNotNull($this->db->cacheTtl($ns, 'k'));
        self::assertSame('v2', $this->db->cacheGetEx($ns, 'k', CacheExpiry::clear()));
        self::assertNull($this->db->cacheTtl($ns, 'k'));
        self::assertSame('v2', $this->db->cacheGetSet($ns, 'k', 'v3'));
        self::assertSame(3, $this->db->cacheAppend($ns, 'k', '!'));
        self::assertSame('v3!', $this->db->cacheGetDel($ns, 'k'));
        self::assertNull($this->db->cacheGetDel($ns, 'k'));

        self::assertTrue($this->db->cacheCompareAndSwap($ns, 'cas', null, 'one')['swapped']);
        $lost = $this->db->cacheCompareAndSwap($ns, 'cas', 'wrong', 'two');
        self::assertFalse($lost['swapped']);
        self::assertSame('one', $lost['current']);
        self::assertTrue($this->db->cacheCompareAndSwap($ns, 'cas', 'one', null)['swapped']);
        self::assertFalse($this->db->cacheExists($ns, 'cas'));

        $at = (int) ((microtime(true) + 300) * 1000);
        $this->db->cacheSet($ns, 'e', 'x');
        self::assertTrue($this->db->cacheExpireAt($ns, 'e', $at)['updated']);
        self::assertFalse($this->db->cacheExpireAt($ns, 'nokey', $at)['updated']);
    }

    public function testFreshStaleMissingAndMissAreToldApart(): void
    {
        $ns = self::unique('fresh');
        $miss = $this->db->cacheGetFresh($ns, 'k', 'me', 5000);
        self::assertSame('miss', $miss['state']);
        self::assertTrue($miss['lease'], 'the first caller computes the value');
        self::assertFalse($this->db->cacheGetFresh($ns, 'k', 'you', 5000)['lease']);

        self::assertGreaterThan((int) (microtime(true) * 1000), $this->db->cacheSetFresh($ns, 'k', 'v', 60_000));
        $fresh = $this->db->cacheGetFresh($ns, 'k', 'me', 5000);
        self::assertSame(['fresh', 'v'], [$fresh['state'], $fresh['value']]);

        $binary = "\x00\x9f\x92\x96";
        $this->db->cacheSetFresh($ns, 'bin', $binary, 60_000);
        self::assertSame($binary, $this->db->cacheGetFresh($ns, 'bin', 'me', 5000)['value']);

        $this->db->cacheSetFresh($ns, 'old', 'v', 1, ttlMs: 60_000);
        usleep(50_000);
        $stale = $this->db->cacheGetFresh($ns, 'old', 'me', 5000);
        self::assertSame('stale', $stale['state']);
        self::assertTrue($stale['refresh']);

        $this->db->cacheSetMissing($ns, 'gone', 60_000);
        self::assertSame('missing', $this->db->cacheGetFresh($ns, 'gone', 'me', 5000)['state']);
    }

    public function testListsMoveTrimAndPopWithAWaitAndSetsCombine(): void
    {
        $ns = self::unique('coll');
        $this->db->cacheRPush($ns, 'src', ['a', 'b', 'c']);
        self::assertSame('a', $this->db->cacheLMove($ns, 'src', 'dst', ListEnd::Left, ListEnd::Right));
        self::assertNull($this->db->cacheLMove($ns, 'none', 'dst', ListEnd::Left, ListEnd::Right));
        self::assertSame(1, $this->db->cacheLTrim($ns, 'src', 0, 0)['length']);
        self::assertSame(['dst', 'a'], $this->db->cacheBLPop($ns, ['empty', 'dst'], 100));
        self::assertNull($this->db->cacheBRPop($ns, ['empty'], 100));

        $this->db->cacheSAdd($ns, 's1', ['a', 'b']);
        $this->db->cacheSAdd($ns, 's2', ['b', 'c']);
        self::assertSame(['a', 'b', 'c'], $this->db->cacheSUnion($ns, ['s1', 's2']));
        self::assertSame(['b'], $this->db->cacheSInter($ns, ['s1', 's2']));
        self::assertSame(['a'], $this->db->cacheSDiff($ns, ['s1', 's2']));
        self::assertCount(1, $this->db->cacheSRandMember($ns, 's1'));
        self::assertCount(5, $this->db->cacheSRandMember($ns, 's1', count: -5));
        self::assertSame(5, $this->db->cacheHIncrBy($ns, 'h', 'n', 5));
        self::assertSame(3, $this->db->cacheHIncrBy($ns, 'h', 'n', -2));
    }

    public function testAPipelineATransactionAndAScriptReportEachOperation(): void
    {
        $ns = self::unique('pipe');
        $results = $this->db->cachePipeline([
            CacheOp::set($ns, 'k', 'x'),
            CacheOp::get($ns, 'k'),
            CacheOp::incr($ns, 'k'),
            CacheOp::exists($ns, 'k'),
            CacheOp::ping(),
        ]);
        self::assertCount(5, $results);
        self::assertSame(['Json' => ['set' => true]], $results[0]['ok']);
        self::assertSame([120], $results[1]['ok']['CacheValue']);
        self::assertStringContainsString('not a valid i64', $results[2]['error']);
        self::assertTrue($results[3]['ok']['Json']['exists'], 'a failing operation does not stop the rest');

        $atomic = $this->db->cacheTransaction([CacheOp::set($ns, 'n', '1'), CacheOp::incr($ns, 'n', 4)]);
        self::assertSame(5, $atomic[1]['ok']['Json']['value']);

        $script = self::unique('script');
        $this->db->cacheScriptLoad($script, [CacheOp::set($ns, '$1', '$2'), CacheOp::get($ns, '$1')]);
        $ran = $this->db->cacheScriptRun($script, args: ['sk', 'sv']);
        self::assertSame([115, 118], $ran[1]['ok']['CacheValue']);
        self::assertSame('sv', $this->db->cacheGet($ns, 'sk'));
    }

    public function testPublishedMessagesArePolledAndLimitsAndStatsAreReported(): void
    {
        $channel = self::unique('channel');
        $first = $this->db->cachePublish($channel, 'hello');
        $second = $this->db->cachePublish($channel, 'again');
        $polled = $this->db->cachePoll([$channel], after: $first - 1);
        self::assertSame(['hello', 'again'], array_column($polled['messages'], 'message'));
        self::assertSame($second, $polled['next']);
        self::assertSame([], $this->db->cachePoll([$channel], after: $second, limit: 10)['messages']);

        $ns = self::unique('limit');
        self::assertSame(1, $this->db->cacheSetNamespaceLimit($ns, maxKeys: 1)['max_keys']);
        $this->db->cacheSet($ns, 'a', 'x');
        try {
            $this->db->cacheSet($ns, 'b', 'x');
            self::fail('the limit must refuse a second key');
        } catch (ServerException) {
        }
        self::assertSame(1, $this->db->cacheGetNamespaceLimit($ns)['keys']);
        self::assertNull($this->db->cacheSetNamespaceLimit($ns)['max_keys']);
        $this->db->cacheSet($ns, 'b', 'x');

        self::assertIsInt($this->db->cacheStats()['hits']);
    }

    public function testADatabaseOfItsOwnIsPurgedAndFlushedAndHotKeysNeedTracking(): void
    {
        // These two act on a whole database, so they get one nobody else uses.
        $database = self::unique('db');
        $this->db->cacheSet('n', 'keep', 'x', database: $database);
        $this->db->cacheSet('n', 'gone', 'x', ttlMs: 1, database: $database);
        usleep(50_000);
        self::assertSame(1, $this->db->cachePurgeExpired(database: $database));
        self::assertSame(1, $this->db->cacheFlushDatabase(database: $database));
        self::assertFalse($this->db->cacheExists('n', 'keep', database: $database));

        try {
            self::assertIsArray($this->db->cacheHotKeys(limit: 3));
        } catch (ServerException $e) {
            self::assertStringContainsString('tracking is off', $e->getMessage());
        }
    }

    public function testDocumentsAreWrittenInBulkReplacedAndDeletedByFilter(): void
    {
        $collection = self::unique('docs');
        $this->db->docCreateCollection($collection);
        $ids = $this->db->docInsertMany($collection, [
            ['_id' => 'a', 'n' => 1, 'city' => 'Pune'],
            ['n' => 2, 'city' => 'Pune'],
            ['_id' => 'c', 'n' => 3, 'city' => 'Delhi'],
        ]);
        self::assertCount(3, $ids);
        self::assertSame('a', $ids[0]);

        $replaced = $this->db->docReplace($collection, 'a', ['n' => 10], returnDocument: ReturnDocument::After);
        self::assertSame(['_id' => 'a', 'n' => 10], $replaced['document']);
        self::assertArrayNotHasKey('city', $this->db->docGet($collection, 'a') ?? [], 'a replace keeps nothing of the old body');
        self::assertTrue($this->db->docReplace($collection, 'new', ['n' => 5], upsert: true)['inserted']);
        $this->expectRefusal(fn () => $this->db->docReplace($collection, 'nobody', ['n' => 1]));

        $bulk = $this->db->docBulkWrite($collection, [
            BulkOp::insert(['n' => 1], 'b1'),
            BulkOp::insert(['n' => 2]),
            BulkOp::updateOne('b1', set: ['n' => 5], inc: ['m' => 1]),
            BulkOp::updateOne('b9', set: ['n' => 9], upsert: true),
            BulkOp::replace('a', ['n' => 7]),
            BulkOp::delete('new'),
        ]);
        self::assertSame([2, 1, 1, 1, 1], [$bulk['inserted'], $bulk['updated'], $bulk['upserted'], $bulk['replaced'], $bulk['deleted']]);
        self::assertSame(5, $this->db->docGet($collection, 'b1')['n'] ?? null);
        $this->expectRefusal(fn () => $this->db->docBulkWrite($collection, [
            BulkOp::insert(['n' => 1], 'fresh'),
            BulkOp::insert(['n' => 1], 'b1'),
        ]));
        self::assertNull($this->db->docGet($collection, 'fresh'), 'one refused operation leaves nothing of the batch behind');

        self::assertSame(1, $this->db->docDeleteMany($collection, Filter::eq('city', 'Delhi')));
        self::assertSame(1, $this->db->docExplain($collection, filter: Filter::eq('city', 'Pune'), limit: 5)['rows_returned']);

        $this->db->docCreateIndex($collection, 'by_n', 'n');
        self::assertSame('by_n', $this->db->docRebuildIndex($collection, 'by_n')['rebuilt']);
        self::assertSame(0, $this->db->docPurgeExpired($collection));

        $this->db->docRenameCollection($collection, $collection . '_renamed');
        self::assertNotNull($this->db->docGet($collection . '_renamed', 'a'));
        $this->db->docDropCollection($collection . '_renamed');
    }

    public function testCollectionOptionsAndDocumentTransactions(): void
    {
        $collection = self::unique('opts');
        $this->db->docCreateCollection($collection);
        self::assertSame(['versioned' => false], $this->db->docGetCollectionOptions($collection));
        $this->db->docSetCollectionOptions($collection, [
            'schema' => ['required' => ['n'], 'fields' => ['n' => ['type' => 'number', 'minimum' => 0]]],
            'defaults' => ['status' => 'new'],
            'versioned' => true,
        ]);
        self::assertTrue($this->db->docGetCollectionOptions($collection)['versioned']);
        $this->db->docInsert($collection, ['n' => 1], 'v');
        $stored = $this->db->docGet($collection, 'v') ?? [];
        self::assertSame(['new', 1], [$stored['status'], $stored['_version']]);
        $this->expectRefusal(fn () => $this->db->docInsert($collection, ['x' => 1]));
        $this->db->docReplace($collection, 'v', ['n' => 2], expectedVersion: 1);
        $this->expectRefusal(fn () => $this->db->docReplace($collection, 'v', ['n' => 3], expectedVersion: 1), 'version conflict');

        $txn = $this->db->docBeginTransaction();
        $this->db->docInsert($collection, ['n' => 1], 't1', txn: $txn);
        self::assertNotNull($this->db->docGet($collection, 't1', txn: $txn));
        self::assertNull($this->db->docGet($collection, 't1'));
        self::assertTrue($this->db->docCommitTransaction($txn)['committed']);
        self::assertNotNull($this->db->docGet($collection, 't1'));

        $discarded = $this->db->docBeginTransaction(serializable: true);
        $this->db->docInsertMany($collection, [['_id' => 't2', 'n' => 1]], txn: $discarded);
        $this->db->docRollbackTransaction($discarded);
        self::assertNull($this->db->docGet($collection, 't2'));
        $this->expectRefusal(fn () => $this->db->docCommitTransaction($discarded));
        $this->db->docDropCollection($collection);
    }

    public function testVectorsAreWrittenAndSearchedInBatches(): void
    {
        $collection = self::unique('vec');
        $this->db->vectorCreateCollection($collection, 3);
        self::assertSame(4, $this->db->vectorUpsertMany($collection, [
            ['id' => 'a', 'vector' => [1.0, 0.0, 0.0], 'metadata' => ['kind' => 'x', '_namespace' => 'n1']],
            ['id' => 'b', 'vector' => [0.0, 1.0, 0.0], 'metadata' => ['kind' => 'y', '_namespace' => 'n1']],
            ['id' => 'c', 'vector' => [0.0, 0.0, 1.0]],
            ['id' => 'd', 'vector' => [0.9, 0.1, 0.0], 'metadata' => ['kind' => 'x', '_namespace' => 'n2']],
        ]));

        $batches = $this->db->vectorSearchBatch($collection, [[1, 0, 0], [0, 1, 0]], 2);
        self::assertSame(['a', 'b'], [$batches[0][0]['id'], $batches[1][0]['id']]);
        $exact = $this->db->vectorSearchBatch(
            $collection,
            [[1, 0, 0]],
            2,
            filter: ['kind' => 'x'],
            includeVectors: true,
            options: ['exact' => true, 'namespace' => 'n1', 'explain' => true]
        );
        self::assertSame(['a'], array_column($exact[0], 'id'));
        self::assertEquals([1.0, 0.0, 0.0], $exact[0][0]['vector']);

        self::assertSame(4, $this->db->vectorCount($collection));
        self::assertSame(2, $this->db->vectorCount($collection, filter: ['kind' => 'x']));
        self::assertSame(2, $this->db->vectorUpdateByFilter($collection, ['kind' => 'x'], ['seen' => true]));
        self::assertTrue($this->db->vectorGet($collection, 'a')['metadata']['seen'] ?? false);
        self::assertSame(
            [['count' => 2, 'name' => 'n1'], ['count' => 1, 'name' => 'n2']],
            $this->db->vectorListPartitions($collection)['partitions']
        );

        self::assertSame(2, $this->db->vectorSearchMulti($collection, [[1, 0, 0], [0, 1, 0]], 3, fusion: FusionMethod::Max)[0]['matched']);
        $alike = $this->db->vectorSearchByExamples($collection, 2, positive: ['a', [0.0, 1.0, 0.0]], negative: ['c']);
        self::assertNotContains('a', array_column($alike, 'id'), 'an example named by id is left out');
        self::assertSame('a', $this->db->vectorSearchByExamples($collection, 1, positive: ['a'], excludeExamples: false)[0]['id']);

        self::assertSame(1, $this->db->vectorDeleteMany($collection, ['c', 'nobody']));
        self::assertSame(1, $this->db->vectorDeleteByFilter($collection, ['kind' => 'y']));
        $this->expectRefusal(fn () => $this->db->vectorDeleteByFilter($collection, []));
        self::assertSame(2, $this->db->vectorIndexStats($collection)['stored']);
        self::assertTrue($this->db->vectorRebuildIndex($collection)['rebuilt']);
        self::assertIsNumeric($this->db->vectorMeasureRecall($collection, sample: 2)['recall']);

        $this->db->vectorCopyCollection($collection, $collection . '_copy');
        $this->db->vectorRenameCollection($collection . '_copy', $collection . '_renamed');
        self::assertSame(2, $this->db->vectorCount($collection . '_renamed'));
        $this->db->vectorDropCollection($collection . '_renamed');
        $this->db->vectorDropCollection($collection);
    }

    public function testNamedVectorsAliasesConfigurationAndText(): void
    {
        $collection = self::unique('named');
        $this->db->vectorCreateCollection($collection, 3);
        $configured = $this->db->vectorSetCollectionConfig($collection, normalize: true, m: 8, efConstruction: 100);
        self::assertSame([true, 8], [$configured['normalize'], $configured['m']]);
        $this->db->vectorAddNamedVector($collection, 'title', 2, metric: VectorMetric::Dot);
        $this->db->vectorUpsertNamed($collection, 'n1', ['default' => [1.0, 0.0, 0.0], 'title' => [1.0, 0.0]], metadata: ['kind' => 'named']);
        self::assertSame(1, $this->db->vectorCount($collection));

        $alias = self::unique('alias');
        $this->db->vectorSetAlias($alias, collection: $collection);
        self::assertContains(['alias' => $alias, 'collection' => $collection], $this->db->vectorListAliases());
        self::assertSame(1, $this->db->vectorCount($alias), 'an operation naming the alias acts on the collection');
        $this->db->vectorSetAlias($alias);
        self::assertNotContains(['alias' => $alias, 'collection' => $collection], $this->db->vectorListAliases());
        $this->db->vectorDropCollection($collection);

        $embedded = $this->db->vectorEmbed(['hello world', 'goodbye'], 4);
        self::assertSame([4, 2], [$embedded['dimension'], count($embedded['vectors'])]);
        $texts = self::unique('text');
        $this->db->vectorCreateCollection($texts, 8);
        self::assertSame(2, $this->db->vectorUpsertText($texts, [
            ['id' => 't1', 'text' => 'the quick brown fox'],
            ['id' => 't2', 'text' => 'lazy dog'],
        ]));
        self::assertSame('the quick brown fox', $this->db->vectorGet($texts, 't1')['metadata']['text'] ?? null);
        $this->db->vectorDropCollection($texts);
    }

    public function testGraphsAreWrittenInBulkAndWalked(): void
    {
        $graph = self::unique('graph');
        $this->db->graphCreate($graph);
        $added = $this->db->graphAddMany($graph, nodes: [
            ['id' => 'a', 'labels' => ['Person'], 'properties' => ['name' => 'ada', 'age' => 36]],
            ['id' => 'b', 'labels' => ['Person'], 'properties' => ['name' => 'bob']],
            ['id' => 'c', 'labels' => ['Person'], 'properties' => ['name' => 'cy']],
            ['id' => 'd'],
            ['id' => 'e', 'labels' => ['City']],
        ], edges: [
            ['id' => 'e1', 'from' => 'a', 'to' => 'b', 'label' => 'KNOWS', 'properties' => ['w' => 1]],
            ['id' => 'e2', 'from' => 'b', 'to' => 'c', 'label' => 'KNOWS', 'properties' => ['w' => 2]],
            ['id' => 'e3', 'from' => 'c', 'to' => 'a', 'label' => 'KNOWS'],
            ['id' => 'e4', 'from' => 'a', 'to' => 'c', 'label' => 'LIKES'],
            ['id' => 'e5', 'from' => 'c', 'to' => 'd', 'label' => 'KNOWS'],
        ]);
        self::assertSame([5, 5], [$added['nodes'], $added['edges']]);

        $node = $this->db->graphUpdateNode($graph, 'a', properties: ['age' => null, 'city' => 'Pune'], addLabels: ['Admin']);
        self::assertSame(['Person', 'Admin'], $node['labels']);
        self::assertEquals(['city' => 'Pune', 'name' => 'ada'], $node['properties']);
        self::assertSame('LOVES', $this->db->graphUpdateEdge($graph, 'e4', properties: ['since' => 2020], label: 'LOVES')['label']);

        $walk = $this->db->graphDfs($graph, 'a');
        self::assertSame(['depth_first', 4], [$walk['order'], $walk['count']]);
        self::assertTrue($this->db->graphDfs($graph, 'a', direction: GraphDirection::Both, label: 'KNOWS', maxDepth: 1, limit: 2)['truncated']);
        $weak = $this->db->graphConnectedComponents($graph);
        self::assertSame([2, 4], [$weak['count'], $weak['largest']]);
        self::assertSame(3, $this->db->graphConnectedComponents($graph, kind: ComponentKind::Strong, label: 'KNOWS')['largest']);
        self::assertTrue($this->db->graphDetectCycle($graph)['hasCycle']);
        self::assertFalse($this->db->graphDetectCycle($graph, directed: false, label: 'LOVES')['hasCycle']);
        self::assertEquals(['KNOWS' => 4, 'LOVES' => 1], $this->db->graphStats($graph)['edgeTypes']);
        self::assertSame(5, $this->db->graphSchema($graph)['nodes']);
        $sub = $this->db->graphSubgraph($graph, ['a']);
        self::assertSame([3, 4], [$sub['node_count'], $sub['edge_count']]);

        self::assertSame(2, $this->db->graphKShortestPaths($graph, 'a', 'c', k: 2)['count']);
        $weighted = $this->db->graphKShortestPaths($graph, 'a', 'c', label: 'KNOWS', weightProperty: 'w');
        self::assertEquals(3.0, $weighted['paths'][0]['cost']);
        $paths = $this->db->graphAllPaths($graph, 'a', 'c');
        self::assertSame([true, 2], [$paths['complete'], $paths['count']]);
        foreach (CentralityMeasure::cases() as $measure) {
            self::assertCount(3, $this->db->graphCentrality($graph, $measure, limit: 3)['results']);
        }
        self::assertSame('louvain', $this->db->graphCommunities($graph)['algorithm']);
        self::assertSame(1, $this->db->graphTriangleCount($graph)['triangles']);
        self::assertCount(1, $this->db->graphNodeSimilarity($graph, 'a', metric: SimilarityMetric::Overlap, limit: 1)['results']);
        self::assertCount(2, $this->db->graphPageRank($graph, damping: 0.9, limit: 2)['ranks']);
        self::assertTrue($this->db->graphCheckConsistency($graph)['consistent']);

        $removed = $this->db->graphRemoveMany($graph, nodes: ['d', 'nobody'], edges: ['e4'], detach: true);
        self::assertSame([1, 2], [$removed['nodes_removed'], $removed['edges_removed']]);
        self::assertSame(4, $this->db->graphCopy($graph, $graph . '_copy')['nodes']);
        $this->expectRefusal(fn () => $this->db->graphCopy($graph, $graph . '_copy'));
        $this->db->graphDrop($graph . '_copy');
        $this->db->graphDrop($graph);
    }

    public function testGraphIndexesConstraintsCypherWritesAndTransactions(): void
    {
        $graph = self::unique('schema');
        $this->db->graphCreate($graph);
        $this->db->graphImportCsv(
            $graph,
            nodes: "id,labels,name\nx1,Person,xena\nx2,Person,yuri\n",
            edges: "id,from,to,label\nxe1,x1,x2,KNOWS\n"
        );
        $this->db->graphCreateNodeIndex($graph, 'by_name', ['name'], label: 'Person');
        $this->db->graphCreateConstraint($graph, 'unique_name', 'Person', 'name', ConstraintKind::Unique);
        $objects = $this->db->graphListSchemaObjects($graph);
        self::assertSame(['by_name'], array_column($objects['indexes'], 'name'));
        self::assertSame(['unique'], array_column($objects['constraints'], 'kind'));

        $found = $this->db->graphFindNodes($graph, label: 'Person', properties: ['name' => 'xena']);
        self::assertSame(1, $found['count']);
        self::assertStringContainsString('by_name', $found['plan']);
        $this->expectRefusal(fn () => $this->db->graphAddNode($graph, 'dup', ['Person'], ['name' => 'xena']));
        $this->expectRefusal(fn () => $this->db->graphCreateConstraint(
            $graph,
            'edge_since',
            'KNOWS',
            'since',
            ConstraintKind::Required,
            target: ConstraintTarget::Edge
        ));
        $this->db->graphDropSchemaObject($graph, 'unique_name');

        self::assertSame(1, $this->db->graphExecute($graph, "CREATE (n:Person {name: 'zed'})")['nodesCreated']);
        $txn = $this->db->graphBeginTransaction($graph);
        self::assertSame(1, $this->db->graphExecute($graph, "CREATE (n:Person {name: 'queued'})", txn: $txn)['queued']);
        self::assertSame(0, $this->db->graphFindNodes($graph, properties: ['name' => 'queued'])['count']);
        self::assertSame(1, $this->db->graphCommitTransaction($graph, $txn)['committed']);
        self::assertSame(1, $this->db->graphFindNodes($graph, properties: ['name' => 'queued'])['count']);

        $discarded = $this->db->graphBeginTransaction($graph);
        $this->db->graphExecute($graph, "CREATE (n:Person {name: 'never'})", txn: $discarded);
        $this->db->graphRollbackTransaction($graph, $discarded);
        self::assertSame(0, $this->db->graphFindNodes($graph, properties: ['name' => 'never'])['count']);
        $this->db->graphDrop($graph);
    }

    private function expectRefusal(callable $call, string $containing = ''): void
    {
        try {
            $call();
        } catch (ServerException $e) {
            if ($containing !== '') {
                self::assertStringContainsString($containing, $e->getMessage());
            }
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('the server must refuse this');
    }

    private static function unique(string $prefix): string
    {
        return 'php_' . $prefix . '_' . bin2hex(random_bytes(5));
    }
}
