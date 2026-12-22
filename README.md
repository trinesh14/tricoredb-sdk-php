# tricoredb-sdk-php

Official PHP client for [TriCoreDB](https://hub.docker.com/r/trinesh14/tricoredb):
SQL, documents, vectors, graphs and cache over one native connection.

[![Packagist](https://img.shields.io/packagist/v/tricoredb/tricoredb?cacheSeconds=86400)](https://packagist.org/packages/tricoredb/tricoredb)
[![PHP](https://img.shields.io/badge/php-%3E%3D8.1-777bb4?logo=php&cacheSeconds=86400)](composer.json)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue?cacheSeconds=86400)](LICENSE)

- **No runtime dependencies.** PHP's own streams and `ext-json` are all it needs.
- **Server-side parameters.** Values never become part of the SQL text.
- **Exact values.** `Decimal` for money, `Bytes` for BLOBs, and a float that has
  already lost precision is refused rather than sent.
- **Transactions, TLS and mutual TLS.**

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Running a server](#running-a-server)
- [Quick start](#quick-start)
- [Connecting](#connecting)
- [SQL](#sql)
- [Parameters](#parameters)
- [Transactions](#transactions)
- [Cache](#cache)
- [Documents](#documents)
- [Vectors](#vectors)
- [Graphs](#graphs)
- [Operations added for server 0.1.0-rc.3](#operations-added-for-server-010-rc3)
- [Added in 1.0](#added-in-10)
- [LLM context](#llm-context)
- [Admin](#admin)
- [Errors](#errors)
- [TLS](#tls)
- [Connections in PHP applications](#connections-in-php-applications)
- [Testing](#testing)

## Requirements

- PHP **8.1** or later, with `ext-json`; `ext-openssl` for TLS.
- A TriCoreDB server speaking protocol 1.0 (`tricore-server` 0.1.0-rc.1 or
  later). See [Running a server](#running-a-server).

## Installation

```bash
composer require tricoredb/tricoredb
```

## Running a server

```bash
docker run --rm -p 8427:8427 trinesh14/tricoredb:1.0.0-rc.1
```

The image listens on 8427 and speaks the `tricore` protocol this package uses.
For credentials and configuration, see the image's own documentation.

## Quick start

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use TriCoreDb\Client;

$db = Client::connect(host: '127.0.0.1', port: 8427, user: 'admin', secret: 'secret');

$db->execute('CREATE TABLE people (id INT PRIMARY KEY, name TEXT, score DOUBLE)');
$db->execute('INSERT INTO people VALUES (?, ?, ?)', [1, 'ada', 9.5]);

$rows = $db->query('SELECT name, score FROM people WHERE id = ?', [1]);
echo $rows->value(0, 'name'); // ada

$db->close();
```

## Connecting

```php
$db = Client::connect(
    host: '127.0.0.1',
    port: 8427,
    user: 'admin',
    secret: getenv('TRICORE_SECRET'),
    database: 'main',
    connectTimeout: 10.0,     // TCP connect, TLS and login
    readTimeout: 30.0,        // each reply afterwards; null waits as long as the statement runs
    requestTimeoutMs: 5000,   // a deadline the server applies
);
```

When `readTimeout` fires, the connection is closed: the late reply would
otherwise be read as the answer to the next request. To make the **server** stop
the work, use `requestTimeoutMs`.

The handshake negotiates capabilities:

```php
use TriCoreDb\Protocol\Features;

$db->hasFeature(Features::SERVER_PARAMS); // ? placeholders bound by the server
$db->hasFeature(Features::SESSION_TXN);   // begin/commit as separate requests
```

A call that needs a capability the server did not grant throws **before
anything is sent**, rather than falling back to something weaker.

## SQL

```php
$rows = $db->query('SELECT id, name FROM people WHERE score > ?', [8]);

count($rows);             // how many rows
$rows->rows[0][1];        // by position
$rows->value(0, 'name');  // by column name
$rows->toAssoc();         // [['id' => '1', 'name' => 'ada']]
foreach ($rows as $row) { /* ... */ }
```

Cells are the server's own text rendering of each value, so a number arrives as
its digits and a SQL `NULL` arrives as the text `NULL`.

Writes go through `execute`, which reports how many rows changed:

```php
$db->execute('UPDATE people SET score = ? WHERE id = ?', [9.9, 1])->rowsAffected(); // 1
```

## Parameters

Values are bound by the server. This driver never writes them into the statement
text, because escaping and binding are not the same guarantee:

```php
$db->query('SELECT id FROM people WHERE name = ?', ["ada'; DROP TABLE people; --"]);
// finds nothing, drops nothing
```

| PHP | On the wire |
| --- | --- |
| `null`, `bool`, `int` | themselves |
| `float` | a JSON number; NaN, the infinities and floats that have already lost an integer are refused |
| `string` | text — PHP strings do not say whether they hold bytes |
| `Bytes` | `0x…` hex, for a BLOB column |
| `Decimal` | plain digits, so nothing is rounded (`new Decimal('10.25')`) |
| `DateTimeInterface` | ISO-8601 with microseconds and offset |
| `BackedEnum` | its value |

Anything else is refused by name, with the parameter's position. For a JSON
column, `json_encode` the value yourself.

## Transactions

```php
$db->transaction(function (Client $tx): void {
    $tx->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [100, 1]);
    $tx->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [100, 2]);
});
```

If the callback throws, the transaction is rolled back and the original
exception is rethrown. `begin()`, `commit()` and `rollback()` are there too, and
`inTransaction()` says where you are.

Session transactions need `SESSION_TXN`. Without it, send the whole script in one
request:

```php
$db->execute('BEGIN; UPDATE ...; COMMIT;');
```

## Cache

Cache values are bytes, and any PHP string is sent as it is.

```php
$db->cacheSet('sessions', 'abc', 'ada', ttlMs: 1_800_000);
$db->cacheGet('sessions', 'abc');   // 'ada', or null on a miss
```

A miss is `null`; a stored empty value is `''`. Redis-style calls cover lists,
sets, hashes and streams: `cacheRPush`, `cacheLRange`, `cacheSAdd`, `cacheHSet`,
`cacheHGetAll`, `cacheXAdd`, `cacheXRange` and the rest.

`cacheHGetAll` returns `[field, value]` pairs rather than a map, because PHP
would turn a numeric field name into an integer key.

## Documents

```php
use TriCoreDb\Accumulator;
use TriCoreDb\Filter;
use TriCoreDb\GroupKey;
use TriCoreDb\Stage;

$db->docCreateCollection('people');
$id = $db->docInsert('people', ['name' => 'ada', 'city' => 'Pune', 'visits' => 5]);

$found = $db->docFind('people', Filter::and(Filter::eq('city', 'Pune'), Filter::gt('visits', 4)));
$one = $db->docGet('people', $id);   // null when absent

$totals = $db->docAggregate('people', [
    Stage::group(GroupKey::field('city'), Accumulator::sum('total', 'visits')),
    Stage::sort([['field' => 'total', 'descending' => true]]),
]);

$db->docUpdateOne('people', $id, set: ['city' => 'Mumbai'], inc: ['visits' => 1]);
```

## Vectors

```php
$db->vectorCreateCollection('embeddings', 3);
$db->vectorUpsert('embeddings', 'a', [1, 0, 0], ['kind' => 'doc']);

$nearest = $db->vectorSearch('embeddings', [1, 0, 0], 5);
$nearest[0]['id'];     // 'a'
$nearest[0]['score'];  // higher is closer, for every metric
```

A vector whose length differs from the collection's dimension is refused, not
padded or truncated.

## Graphs

```php
use TriCoreDb\GraphDirection;

$db->graphCreate('social');
$db->graphAddNode('social', 'n1', ['Person'], ['name' => 'ada']);
$db->graphAddEdge('social', 'e1', 'n1', 'n2', 'KNOWS');

$db->graphNeighbors('social', 'n1');
$db->graphDegree('social', 'n1', GraphDirection::Both);
$db->graphShortestPath('social', 'n1', 'n3');   // ['found' => false, ...] when there is none
```

## Operations added for server 0.1.0-rc.3

These need a server at **0.1.0-rc.3 or later**. An older server does not know the
operation and answers it with an error, which this client raises like any other
refusal.

### Cache

| Method | Server operation | What it does |
| --- | --- | --- |
| `cacheSetFresh` | `Cache.SetFresh` | Store a value that answers as fresh for the given time and as stale after it, until its TTL (if any) ends |
| `cacheGetFresh` | `Cache.GetFresh` | Read with stale-while-revalidate and stampede protection |
| `cacheSetMissing` | `Cache.SetMissing` | Negative caching |
| `cacheWarm` | `Cache.Warm` | Cache warming |
| `cacheMGet` | `Cache.MGet` | Read many values in one request |
| `cacheMSet` | `Cache.MSet` | Write many values as one batch, all with the same optional TTL |
| `cacheSetIf` | `Cache.SetIf` | Write a value under a condition, with explicit control over the TTL |
| `cacheZAdd` | `Cache.ZAdd` | Add scored members to a sorted set, or re-score ones already there |
| `cacheZRem` | `Cache.ZRem` | Remove members from a sorted set, returning how many were present |
| `cacheZScore` | `Cache.ZScore` | The score of one member, or null when it is not in the set |
| `cacheZCard` | `Cache.ZCard` | How many members a sorted set holds |
| `cacheZRank` | `Cache.ZRank` | A member's position in the ordering, or null when it is absent |
| `cacheZRange` | `Cache.ZRange` | Members by rank, `start..=stop` inclusive |
| `cacheZRangeByScore` | `Cache.ZRangeByScore` | Members by score, between two bounds |
| `cacheZIncrBy` | `Cache.ZIncrBy` | Add to a member's score, creating it at that score when absent |
| `cacheLockAcquire` | `Cache.LockAcquire` | Take a lease on a lock, or refresh one already held by `owner` |
| `cacheLockRenew` | `Cache.LockRenew` | Extend a lease the caller still holds |
| `cacheLockRelease` | `Cache.LockRelease` | Give up a lock |
| `cacheSetBit` | `Cache.SetBit` | Set one bit of a string value, growing it with zero bytes if needed |
| `cacheGetBit` | `Cache.GetBit` | Read one bit |
| `cacheBitCount` | `Cache.BitCount` | Count the set bits, optionally within a byte range `(start, end)` with signed indices |
| `cacheBitPos` | `Cache.BitPos` | The position of the first bit equal to `bit`, optionally within a byte range, or -1 when there is none |
| `cacheBitOp` | `Cache.BitOp` | Combine several values bitwise and store the result at `dest` |
| `cachePfAdd` | `Cache.PfAdd` | Add elements to a HyperLogLog, creating it when absent |
| `cachePfCount` | `Cache.PfCount` | Estimated number of distinct elements |
| `cachePfMerge` | `Cache.PfMerge` | Merge several HyperLogLogs into `dest`, which is included as a source when it already exists |
| `cacheLMove` | `Cache.LMove` | Atomically pop an element from one end of `source` and push it onto one end of `destination` |
| `cacheExpireAt` | `Cache.ExpireAt` | Set the absolute instant an existing live key dies |
| `cacheStats` | `Cache.Stats` | What this node's cache is doing |
| `cacheFlushDatabase` | `Cache.FlushDatabase` | Delete every cache key in this database, across every namespace |
| `cacheAppend` | `Cache.Append` | Concatenate bytes onto what a key already holds, and return the new length |
| `cacheCompareAndSwap` | `Cache.CompareAndSwap` | Write only if the key still holds `expected` (null |
| `cacheGetDel` | `Cache.GetDel` | Read a key and delete it in one atomic step |
| `cacheGetSet` | `Cache.GetSet` | Write a value and return the one it replaced, atomically |
| `cacheGetEx` | `Cache.GetEx` | Read a key and change its expiry in the same atomic step |
| `cacheLTrim` | `Cache.LTrim` | Keep only the inclusive index range of a list, dropping everything outside it |
| `cacheSUnion` | `Cache.SUnion` | Every member of every named set, without duplicates |
| `cacheSInter` | `Cache.SInter` | The members present in every named set |
| `cacheSDiff` | `Cache.SDiff` | The members of the first set that are in none of the rest |
| `cacheSRandMember` | `Cache.SRandMember` | Random members of a set, without removing them |
| `cacheHIncrBy` | `Cache.HIncrBy` | Add to one hash field, atomically, returning its new value |
| `cachePipeline` | `Cache.Pipeline` | Run cache operations in order in one round trip, each exactly as if it had been sent alone |
| `cacheTransaction` | `Cache.Transaction` | Run cache operations in order holding the cache write lock, so no other writer interleaves with them |
| `cacheScriptLoad` | `Cache.ScriptLoad` | Store a script |
| `cacheScriptRun` | `Cache.ScriptRun` | Run a stored script with these arguments as one transaction |
| `cacheHotKeys` | `Cache.HotKeys` | The most frequently addressed keys on this node since it started, with estimated counts |
| `cachePurgeExpired` | `Cache.PurgeExpired` | Delete every expired cache key in this database now, rather than leaving it to compaction |
| `cacheBLPop` | `Cache.BLPop` | Pop the head of the first non-empty list among `keys`, waiting up to the timeout for one to receive an element |
| `cacheBRPop` | `Cache.BRPop` | Pop the tail of the first non-empty list among `keys`, waiting up to the timeout for one to receive an element |
| `cacheSetNamespaceLimit` | `Cache.SetNamespaceLimit` | Cap a namespace at `max_keys` live keys and `max_bytes` of values |
| `cacheGetNamespaceLimit` | `Cache.GetNamespaceLimit` | A namespace's limit and what it holds now |
| `cachePublish` | `Cache.Publish` | Append a message to a channel, returning the id it was given |
| `cachePoll` | `Cache.Poll` | The messages after id `after` on these channels (a trailing `*` is a pattern) |

### Documents

| Method | Server operation | What it does |
| --- | --- | --- |
| `docReplace` | `Document.Replace` | Swap a document's whole body for a new one |
| `docInsertMany` | `Document.InsertMany` | Insert several documents as one atomic batch |
| `docDeleteMany` | `Document.DeleteMany` | Delete every document a filter matches, returning how many went |
| `docRenameCollection` | `Document.RenameCollection` | Move a collection, with its documents and indexes, to a new name |
| `docPurgeExpired` | `Document.PurgeExpired` | Delete the documents a TTL index says have expired, now |
| `docExplain` | `Document.Explain` | Run a find and describe how it ran instead of returning its documents |
| `docBeginTransaction` | `Document.BeginTransaction` | Open a document transaction spanning requests, returning its id |
| `docCommitTransaction` | `Document.CommitTransaction` | Commit a document transaction |
| `docRollbackTransaction` | `Document.RollbackTransaction` | Discard a document transaction |
| `docRebuildIndex` | `Document.RebuildIndex` | Rebuild one index from the stored documents |
| `docSetCollectionOptions` | `Document.SetCollectionOptions` | Set a collection's options (`schema`, `defaults`, `versioned`), replacing any it had |
| `docGetCollectionOptions` | `Document.GetCollectionOptions` | A collection's options |
| `docBulkWrite` | `Document.BulkWrite` | Many inserts, updates, replaces and deletes on one collection, applied in order as one atomic batch |

### Vectors

| Method | Server operation | What it does |
| --- | --- | --- |
| `vectorEmbed` | `Vector.Embed` | Embed texts with the server's built-in embedder (deterministic feature hashing |
| `vectorUpsertText` | `Vector.UpsertText` | Embed each text at the collection's dimension and upsert the vectors as one atomic batch |
| `vectorSetAlias` | `Vector.SetAlias` | Point an alias at a collection; a null collection removes it |
| `vectorListAliases` | `Vector.ListAliases` | Every alias and the collection it names, as `{alias, collection}` |
| `vectorAddNamedVector` | `Vector.AddNamedVector` | Declare a named vector on a collection |
| `vectorUpsertNamed` | `Vector.UpsertNamed` | Write an item's vectors by name (`default` is the collection's own), each with the same metadata |
| `vectorUpsertMany` | `Vector.UpsertMany` | Write many vectors as one atomic batch |
| `vectorDeleteMany` | `Vector.DeleteMany` | Delete many vectors by id as one atomic batch, returning how many of the ids were present |
| `vectorSearchBatch` | `Vector.SearchBatch` | Run several query vectors against one collection in one request |
| `vectorDeleteByFilter` | `Vector.DeleteByFilter` | Delete every vector whose metadata matches a filter, as one atomic batch |
| `vectorUpdateByFilter` | `Vector.UpdateByFilter` | Merge `set` into the metadata of every vector matching a filter, as one atomic batch |
| `vectorCount` | `Vector.Count` | How many vectors a collection holds, or, with a filter, how many match it |
| `vectorListPartitions` | `Vector.ListPartitions` | The partitions of a collection |
| `vectorRenameCollection` | `Vector.RenameCollection` | Rename a collection, moving its catalog record and every vector with it |
| `vectorRebuildIndex` | `Vector.RebuildIndex` | Rebuild the collection's ANN index from its stored vectors and persist it, clearing every tombstone |
| `vectorIndexStats` | `Vector.IndexStats` | The shape of the collection's ANN index |
| `vectorMeasureRecall` | `Vector.MeasureRecall` | Measure the ANN index's recall |
| `vectorSearchMulti` | `Vector.SearchMulti` | Search with several query vectors and return one fused ranking |
| `vectorSetCollectionConfig` | `Vector.SetCollectionConfig` | Change a collection's configuration, returning it |
| `vectorCopyCollection` | `Vector.CopyCollection` | Copy a collection (configuration and every vector) to a new name |
| `vectorSearchByExamples` | `Vector.SearchByExamples` | Search with a query built from examples |

### Graphs

| Method | Server operation | What it does |
| --- | --- | --- |
| `graphAddMany` | `Graph.AddMany` | Write many nodes and edges as one unit |
| `graphRemoveMany` | `Graph.RemoveMany` | Delete many nodes and edges as one unit |
| `graphUpdateNode` | `Graph.UpdateNode` | Change an existing node in place, returning it |
| `graphUpdateEdge` | `Graph.UpdateEdge` | Change an existing edge in place, returning it |
| `graphCopy` | `Graph.CopyGraph` | Copy a graph (nodes, edges and schema) to a new name |
| `graphDfs` | `Graph.Dfs` | A bounded depth-first walk from a node |
| `graphConnectedComponents` | `Graph.ConnectedComponents` | Partition the graph's nodes into connected components, largest first |
| `graphDetectCycle` | `Graph.DetectCycle` | Whether the graph contains a cycle (`hasCycle`), and one `cycle` as evidence |
| `graphStats` | `Graph.GraphStats` | Counts describing a graph |
| `graphSubgraph` | `Graph.Subgraph` | The part of the graph within `max_depth` hops of the seeds |
| `graphSchema` | `Graph.GraphSchema` | What the graph's data looks like |
| `graphKShortestPaths` | `Graph.KShortestPaths` | The `k` cheapest loopless paths between two nodes, cheapest first (default 3, at most 20) |
| `graphAllPaths` | `Graph.AllPaths` | Every simple path between two nodes of at most `max_depth` edges (default 5, at most 10) |
| `graphCentrality` | `Graph.Centrality` | Betweenness, closeness or eigenvector centrality |
| `graphCommunities` | `Graph.Communities` | Communities by Louvain modularity optimisation, direction ignored, largest first, with the partition's `modularity` |
| `graphTriangleCount` | `Graph.TriangleCount` | Triangles and clustering coefficients, direction ignored |
| `graphNodeSimilarity` | `Graph.NodeSimilarity` | The nodes whose neighbour sets most resemble a node's, under `results` |
| `graphCheckConsistency` | `Graph.CheckConsistency` | Check a graph's stored records against each other and against the resident mirror |
| `graphCreateNodeIndex` | `Graph.CreateNodeIndex` | Index node properties for finding nodes |
| `graphCreateConstraint` | `Graph.CreateConstraint` | Enforce a rule on a property of every node (or, with target `edge`, every relationship) carrying a label |
| `graphDropSchemaObject` | `Graph.DropSchemaObject` | Drop an index or a constraint by name |
| `graphListSchemaObjects` | `Graph.ListSchemaObjects` | A graph's `indexes` and `constraints` |
| `graphFindNodes` | `Graph.FindNodes` | Nodes with a label (when given) whose properties equal the given values, in id order |
| `graphImportCsv` | `Graph.ImportCsv` | Import nodes and edges from CSV text as one atomic batch, so constraints apply |
| `graphPageRank` | `Graph.PageRank` | PageRank over edge direction |
| `graphExecute` | `Graph.Execute` | Run a Cypher write |
| `graphBeginTransaction` | `Graph.BeginTransaction` | Open a transaction on a graph, returning its id |
| `graphCommitTransaction` | `Graph.CommitTransaction` | Apply every statement queued in a graph transaction as one |
| `graphRollbackTransaction` | `Graph.RollbackTransaction` | Discard a graph transaction and its queued statements |
`docBulkWrite` takes its operations from `BulkOp` (`insert`, `updateOne`, `replace`,
`delete`), and a cache pipeline, transaction or script takes its from `CacheOp`:

```php
use TriCoreDb\BulkOp;
use TriCoreDb\CacheOp;

$db->docBulkWrite('people', [
    BulkOp::insert(['name' => 'ada'], 'a'),
    BulkOp::updateOne('a', set: ['city' => 'Pune']),
    BulkOp::delete('b'),
]); // every operation lands, or none does

$results = $db->cachePipeline([
    CacheOp::set('sessions', 'abc', 'ada'),
    CacheOp::get('sessions', 'abc'),
]); // [['ok' => ['Json' => ['set' => true]]], ['ok' => ['CacheValue' => [97, 100, 97]]]]
```

A document transaction is named in each call that runs inside it, and a graph
transaction queues Cypher writes until it commits:

```php
$txn = $db->docBeginTransaction();
$db->docInsert('people', ['name' => 'ada'], 'a', txn: $txn);
$db->docCommitTransaction($txn);

$graphTxn = $db->graphBeginTransaction('social');
$db->graphExecute('social', "CREATE (n:Person {name: 'ada'})", txn: $graphTxn);
$db->graphCommitTransaction('social', $graphTxn);
```

A result with one meaningful field comes back as that value; a larger one comes back
as the server's own JSON object, as an array with the server's field names.
Sorted-set bounds come from `ScoreBound` (a bare number is an inclusive bound) and
expiries from `CacheExpiry`; search `options` are the server's own names (`offset`,
`exact`, `using`, `namespace`, ...).

## Added in 1.0

The 1.0 series is shared by every TriCoreDB SDK, which carry the same surface. These
methods and builders join the PHP client in 1.0.

### Query cache

`queryCached` runs a query, caches its rows, and serves the cache on the next call
until the TTL runs out — cache-aside without a separate round of your own.

```php
$rows = $db->queryCached(
    'SELECT * FROM people WHERE city = ?',
    ['Pune'],
    ['ttlMs' => 30_000, 'stampede' => true],
);

$db->queryCacheInvalidate('SELECT * FROM people WHERE city = ?', ['Pune']);
```

The cache key is derived from the SQL, its parameters and an optional `scope`. Pass
`force` to skip the cached copy, `stampede` for single-flight refresh, or `key`,
`scope` and `namespace` to share or isolate entries. A cached payload that is not
rows is refused.

### Cache geospatial and stream groups

| Method | Server operation | What it does |
| --- | --- | --- |
| `cacheGeoAdd` | `Cache.GeoAdd` | Add members with longitude/latitude to a geo set |
| `cacheGeoPos` | `Cache.GeoPos` | The positions of named members, null where absent |
| `cacheGeoDist` | `Cache.GeoDist` | The distance in metres between two members |
| `cacheGeoSearch` | `Cache.GeoSearch` | Members within a radius or box of a centre, nearest first |
| `cacheXGroupCreate` | `Cache.XGroupCreate` | Create a consumer group on a stream |
| `cacheXReadGroup` | `Cache.XReadGroup` | Read new or pending entries as a group consumer |
| `cacheXAck` | `Cache.XAck` | Acknowledge delivered entries |
| `cacheXPending` | `Cache.XPending` | The entries delivered but not yet acknowledged |

Build geo arguments with `CacheGeo::member`, `point`, `radius` and `box`.

### Document filter and aggregation builders

`Filter` gains `nin`, `containsAll`, `exists`, `regex`, `prefix`, `text`,
`elemMatch`, `size`, `type`, `geoBox`, `geoNear`, `collated`, `or` and `not`.
`Stage` gains `set`, `unwind`, `unset`, `replaceRoot`, `bucket`, `lookup`, `facet`
and `graphLookup`.

### Vector distances

`vectorSearch` and the other search methods accept the `l1`, `linf` and `binary`
distances alongside the existing ones.

## LLM context

```php
use TriCoreDb\LlmSource;

$schema = $db->llmSchema();                        // TOON text
$bundle = $db->llmContext([
    LlmSource::sql('SELECT id, name FROM people'),
    LlmSource::documentFind('notes', limit: 50),
]);
```

## Admin

```php
$db->adminPing();    // a round trip through the whole pipeline
$db->adminStatus();  // what the server says about itself
$db->ping();         // the socket alone
```

## Errors

Every exception extends `TriCoreDb\Exception\TriCoreException`. Branch on
`getErrorCode()`, never on the message:

```php
use TriCoreDb\Exception\ConnectionException;
use TriCoreDb\Exception\ServerException;

try {
    $db->execute('INSERT INTO t VALUES (1)');
} catch (ServerException $e) {
    if ($e->isRedirect()) {
        // This node is not the leader. getLeaderHint() names the one that is,
        // when the cluster knows. This driver never follows it by itself: the
        // address may not be reachable from here, a new connection has to log
        // in again, and an open transaction cannot move nodes.
        $leader = $e->getLeaderHint();
    }
} catch (ConnectionException $e) {
    // the socket failed or was closed; this connection is unusable
}
```

| Exception | What happened |
| --- | --- |
| `ServerException` | the server processed the request and refused it; the connection is fine |
| `AuthenticationException` | the credentials were refused |
| `ProtocolException` | an ERROR frame, a refused handshake, or a stream that cannot be trusted |
| `ConnectionException` | the socket failed or was closed |
| `TimeoutException` | no reply within the read timeout; the connection is closed |
| `FeatureNotGrantedException` | a capability the server did not grant; nothing was sent |
| `InvalidValueException` | a value with no exact wire form; nothing was sent |

## TLS

```php
use TriCoreDb\TlsOptions;

$db = Client::connect(
    host: 'db.example.com',
    user: 'admin',
    secret: getenv('TRICORE_SECRET'),
    tls: new TlsOptions(caFile: '/etc/tricore/ca.pem'),
);
```

Mutual TLS needs both halves of the identity:

```php
new TlsOptions(
    caFile: '/etc/tricore/ca.pem',
    clientCertFile: '/etc/tricore/client.pem',
    clientKeyFile: '/etc/tricore/client.key',
);
```

Certificates are verified by default, with TLS 1.2 or later. Without `caFile`,
PHP's configured trust store is used. `dangerAcceptInvalidCerts: true` turns
verification off and is for a development server only.

## Connections in PHP applications

A connection lives as long as the PHP process that opened it. Under PHP-FPM or
`mod_php` that is one request: connect when you need the database and let the
connection close at the end. In a long-running worker (Swoole, RoadRunner,
FrankenPHP worker mode, a queue consumer) keep one connection per worker, and
reconnect after a `ConnectionException` or `TimeoutException`.

## Testing

```bash
composer install
composer test
```

The unit tests and the scripted-peer tests need no server: a peer run as its own
PHP process plays the answers a real cluster would send, including a
`not_leader` refusal and a frame that declares more bytes than it sends. The live
tests start their own `tricore-server` — point `TRICORE_SERVER_BIN` at the
binary, and without one they are **skipped** rather than failed.

## License

[Apache License 2.0](LICENSE)
