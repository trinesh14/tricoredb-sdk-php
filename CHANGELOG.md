# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0] - 2026-12-22

The SDK joins the 1.0 series shared by every TriCoreDB client. The surface is the
same one the 0.3.0 release documented, with the feature wave below added so the PHP
client matches the other languages operation for operation.

### Added

- `Client::queryCached()` and `Client::queryCacheInvalidate()`: cache-aside over a
  query. The result rows are kept in the cache under a key derived from the SQL, its
  bound parameters and an optional scope; a mandatory TTL bounds how long a hit is
  served. Pass `stampede: true` for single-flight refresh (stale-while-revalidate),
  `force: true` to skip the cached copy, or a `key`/`scope`/`namespace` to share or
  isolate entries. A cached payload that is not rows is rejected.
- Cache geospatial methods `cacheGeoAdd`, `cacheGeoPos`, `cacheGeoDist` and
  `cacheGeoSearch`, with the `CacheGeo` member/point/radius/box builders.
- Cache stream consumer groups: `cacheXGroupCreate`, `cacheXReadGroup`, `cacheXAck`
  and `cacheXPending`.
- Document filter builders `Filter::nin`, `containsAll`, `exists`, `regex`,
  `prefix`, `text`, `elemMatch`, `size`, `type`, `geoBox`, `geoNear`, `collated`,
  `or` and `not`.
- Document aggregation stage builders `Stage::set`, `unwind`, `unset`,
  `replaceRoot`, `bucket`, `lookup`, `facet` and `graphLookup`.
- `Vector` distances `l1`, `linf` and `binary`, and options on `vectorSearch`.

## [0.3.0] - 2026-10-13

Every method added here needs a server at **0.1.0-rc.3 or later**. An older server
does not know the operation and answers it with an error.

This release also carries following the leader, which the other SDKs released as
0.2.0; there was no PHP 0.2.0.

### Added — following the leader

- A request refused with `not_leader` is sent again: to the leader the refusal
  names (over a new connection that replaces the current one) or, while no leader
  is known, to the same node after a pause that doubles up to 2 s. On by default;
  `followLeader: false` (or `setFollowLeader(false)`) restores the previous
  behaviour, and `leaderRetries` (5) and `leaderRetryDelay` (0.25 s) bound it.
  Never inside a session transaction.
- `ErrorCode::OUTCOME_UNKNOWN`: a request that may or may not have been applied.
  It is never sent again.
- `Client::getAddress()`.
- A `not_leader` error message says whether the client already retried.

### Added

- 116 methods on `Client`, one for each operation the server gained since
  0.1.0-rc.2. The README lists every one beside the server operation it sends.
  - Cache (53): sorted sets, locks with fencing tokens, bitmaps, HyperLogLog,
    multi-key reads and writes, conditional and atomic read-and-change writes,
    stale-while-revalidate reads, list moves and blocking pops, set algebra,
    pipelines, transactions and scripts, publish and poll, namespace limits and
    statistics.
  - Documents (13): `docReplace`, `docInsertMany`, `docDeleteMany`, `docBulkWrite`,
    `docExplain`, collection options, renaming, index rebuilds and transactions
    spanning requests.
  - Vectors (21): batch upserts and deletes, batch, multi-query and by-example
    searches, named vectors, aliases, filters, counts, partitions, text embedding,
    index statistics and collection configuration.
  - Graphs (29): bulk writes, in-place updates, traversals and algorithms
    (components, cycles, k shortest paths, centrality, communities, PageRank and
    more), indexes and constraints, CSV import, Cypher writes and transactions.
- `BulkOp`, the four kinds of item a `docBulkWrite` takes, and `CacheOp`, the
  operations a cache pipeline, transaction or script runs.
- `ScoreBound`, `CacheExpiry` and the enums the new methods take.
- `$txn` on `request` and on the document reads and writes, naming the document
  transaction a call runs inside.

### Fixed

- `inTransaction()` stays true while an outer transaction is open. Since 2026-09-29
  the server opens a nested block when `BEGIN` is sent inside a transaction, and the
  `COMMIT` or `ROLLBACK` that ends the block (answered with `nested_depth`) leaves
  the outer transaction open. The client used to report the transaction as over.


## [0.1.0] - 2026-09-17

First release.

### Added

- `Client`: the native `tricore` wire protocol over TCP or TLS, with handshake
  feature negotiation and password authentication.
- SQL: `query` and `execute` with `?` placeholders bound **by the server**, plus
  one-request scripts and session transactions (`begin`, `commit`, `rollback`,
  `transaction`).
- Exact parameters: `Decimal` for decimal columns, `Bytes` for BLOBs,
  `DateTimeInterface` and backed enums.
- Cache (keys, lists, sets, hashes, streams), documents with filters and
  aggregation pipelines, vectors, graphs, LLM context export and the admin reads.
- Typed exceptions carrying the server's own error code and, for a redirect, a
  leader hint.
- TLS and mutual TLS through `TlsOptions`.
- No runtime dependencies beyond `ext-json`.

### Security

- A call that needs a capability the server did not grant — server-side
  parameters, session transactions — throws before anything is sent, instead of
  falling back to a weaker behaviour.
- A float that can no longer hold its integer exactly is refused rather than
  sent rounded.
- A frame's declared length is checked against the protocol's ceiling before a
  payload byte is read, so a wrong or hostile peer cannot make this client
  allocate what it claimed.
- A connection that timed out or lost frame alignment is closed rather than
  reused: a late reply can never be read as the answer to the next request.
- TLS verifies certificates by default, requires TLS 1.2 or later, and errors
  name a file's path, never its contents.

[Unreleased]: https://github.com/trinesh14/tricoredb-sdk-php/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/trinesh14/tricoredb-sdk-php/releases/tag/v0.1.0
