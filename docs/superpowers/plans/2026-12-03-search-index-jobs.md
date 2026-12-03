# Search Index Jobs Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Queue search index builds as jobs that a cron worker runs, building beside the live index and switching an alias when the build is complete.

**Architecture:** A new v4 resource `api/v4/search/jobs/[uuid]` writes rows to `settings.search_jobs`. `app/scripts/search_worker.php` claims rows per database and runs them through `SearchIndexWorker`, which uses a shared `IndexBuilder` (also used by the synchronous `PUT …/search`) and an alias-aware `opensearch\Client`.

**Tech Stack:** PHP 8.4, PostgreSQL, OpenSearch/Elasticsearch over Guzzle, Codeception (unit + api), cron under `flock`.

**Spec:** `docs/superpowers/specs/2026-12-03-search-index-jobs-design.md`

## Global Constraints

- Work on branch `feat/search-index-jobs` in the main checkout (the dev container serves it). No worktree.
- Commit per task with a conventional prefix (`feat(search): …`); body explains why; end with the session's attribution line. Never push. Never stage `app/conf/App.php` or `docker/docker-compose.yml`.
- Tests run in the container: `docker exec -w /var/www/geocloud2/app docker-dev-1 php vendor/bin/codecept run <unit|api> <Name>`. Read the result before committing; do not pipe it through anything that hides the exit status.
- `PUT /api/v4/schemas/{schema}/tables/{table}/search` stays synchronous and keeps its `200` body (`index`, `message`, `errors`, `errors_in`).
- Search name is `<database>_<schema>_<table>`; build index is `<search name>__b<unix time>`.
- Statuses: `pending`, `running`, `succeeded`, `failed`, `cancelled`. `SearchJob::STALE_RUNNING_INTERVAL = '10 minutes'`.
- Config defaults: `searchIndexer.batchPerDb` = 1, `searchIndexer.keepDays` = 30, read as `App::$param['searchIndexer']['batchPerDb'] ?? 1`.
- Error codes: `INVALID_REQUEST` 400, `INDEX_BUILD_ERROR` 400, `TABLE_NOT_FOUND` 404, `JOB_NOT_FOUND` 404, `JOB_ACTIVE` 409, `SUPER_USER_ONLY` 403.
- v4 rules from `AGENTS.md` apply: thread `$this->connection`, bound parameters, quoted identifiers, `OA\*` attributes on every action, lists are bare arrays, `snake_case` fields.
- Test fixtures create their own user and database; no `DROP`/`DELETE` against shared databases.
- `SearchV4ApiCest` and `SearchPublicV4ApiCest` must pass unchanged after every task that touches `Search.php`, `Client.php` or `Sql_to_es.php`.

## Review Focus

1. **A relation whose first index was built by `PUT` or by v2 (a concrete index carries the search name).** A job must take it over without a moment where search fails. Pinned in Task 2 (action list) and Task 6 (`shouldTakeOverAnIndexBuiltWithPut`).
2. **A table or schema name containing characters OpenSearch rejects in index names (upper case, spaces).** The synchronous build already fails on these with OpenSearch's reason; a job must end `failed` with that reason, not hang `running`. Pinned in Task 5 (`testBuilderExceptionEndsFailedAndDropsBuildIndex`).
3. **The search host is down when the worker claims a job.** The job must end `failed` with a readable error and the old index must still be what the alias points at. Pinned in Task 5 (same test, with a Guzzle connect exception).
4. **A relation dropped between `POST` and the worker's claim.** `failed`, old index still searchable. Pinned in Task 6 (`shouldFailWhenRelationIsGoneAndKeepOldIndex`).
5. **Two build indices from the same second** (a job re-queued right after a failure). The name must not collide with a leftover index. Pinned in Task 2 (`testBuildIndexNameAvoidsExistingIndex`).

---

## File Structure

| File | Responsibility |
|---|---|
| `app/opensearch/Client.php` (modify) | Alias-aware delete; alias lookup; atomic alias update |
| `app/opensearch/AliasSwitch.php` (create) | Pure: build-index name and the `_aliases` action list |
| `app/opensearch/IndexBuilder.php` (create) | Compose settings+mapping, create target index, bulk index rows |
| `app/models/Sql_to_es.php` (modify) | Optional target index and per-bulk callback |
| `app/models/Elasticsearch.php` (modify) | `delete($index)` without id goes through the alias-aware client |
| `app/migration/Sql.php` (modify) | `settings.search_jobs` |
| `app/models/SearchJob.php` (create) | Queue model: queue, get, list, claim, heartbeat, cancel, finish, reap, purge, present |
| `app/inc/SearchIndexWorker.php` (create) | Run pending jobs of one database |
| `app/scripts/search_worker.php` (create) | Cron entry: loop databases |
| `app/api/v4/controllers/SearchJobs.php` (create) | The v4 resource |
| `app/api/v4/controllers/Search.php` (modify) | `put_index` uses `IndexBuilder`; `409` while a job is active |
| `docker/conf/gc2/App.php`, `docker/Dockerfile` (modify) | Config block; cron line |
| `app/tests/unit/OpenSearchClientTest.php` (modify), `AliasSwitchTest.php`, `SearchIndexWorkerTest.php` (create) | Unit tests |
| `app/tests/api/SearchJobV4ApiCest.php` (create) | Api tests |
| `CHANGELOG.md`, `docs/pages` if search is documented there (modify) | Docs |

---

### Task 1: Alias-aware OpenSearch client

**Files:**
- Modify: `app/opensearch/Client.php`, `app/models/Elasticsearch.php:91-110`
- Test: `app/tests/unit/OpenSearchClientTest.php`

**Interfaces:**
- Produces:
  - `Client::aliasTargets(string $name): array` — list of concrete index names the alias points at; `[]` when `$name` is not an alias (including when it is a concrete index or does not exist). Uses `GET /_alias/<name>`; 404 means `[]`.
  - `Client::updateAliases(array $actions): void` — `POST /_aliases` with `{"actions": $actions}`; throws `OpenSearchException` on non-2xx.
  - `Client::deleteIndex(string $index): void` — unchanged signature; when `aliasTargets($index)` is non-empty it deletes each target instead of the name.

- [ ] **Step 1: Write the failing tests** in `OpenSearchClientTest.php`, using the existing `clientWith([...responses])` helper and Guzzle history middleware to assert the requests made:

```php
public function testAliasTargetsListsIndicesBehindAlias(): void
{
    $client = $this->clientWith([new Response(200, [], '{"db_s_t__b1":{"aliases":{"db_s_t":{}}}}')]);
    $this->assertSame(['db_s_t__b1'], $client->aliasTargets('db_s_t'));
}
public function testAliasTargetsEmptyOn404(): void
{
    $client = $this->clientWith([new Response(404, [], '{"error":"alias [db_s_t] missing","status":404}')]);
    $this->assertSame([], $client->aliasTargets('db_s_t'));
}
public function testDeleteIndexDeletesTargetsWhenNameIsAlias(): void
{
    // responses: alias lookup, then one DELETE
    // assert the DELETE went to .../db_s_t__b1 and no DELETE went to .../db_s_t
}
public function testDeleteIndexDeletesNameWhenNotAlias(): void
{
    // responses: alias lookup 404, DELETE 200; assert DELETE .../db_s_t
}
public function testUpdateAliasesPostsActionsAndThrowsOnError(): void
{
    // 200: body sent is {"actions":[...]} ; 400: expectException(OpenSearchException::class)
}
```

If `clientWith` does not expose request history, extend it to return the history array by reference.

- [ ] **Step 2: Run** `codecept run unit OpenSearchClientTest` — expect the five new tests to fail (methods missing).
- [ ] **Step 3: Implement** the three methods in `Client.php`.
- [ ] **Step 4:** In `app/models/Elasticsearch.php::delete($index, $id = null)`, when `$id` is null, call `new \app\opensearch\Client()->deleteIndex($index)` and return the same response array shape the method returns today for a successful delete (read the method's tail for the shape; keep `json` as the string `{"acknowledged":true}`). The `$id` branch is unchanged.
- [ ] **Step 5: Run** `codecept run unit OpenSearchClientTest`, then `codecept run api SearchV4ApiCest` and `SearchPublicV4ApiCest` — all pass.
- [ ] **Step 6: Commit** `feat(search): alias-aware index delete and alias updates in the OpenSearch client`.

---

### Task 2: Build-index name and alias actions

**Files:**
- Create: `app/opensearch/AliasSwitch.php`
- Test: `app/tests/unit/AliasSwitchTest.php`

**Interfaces:**
- Produces (all static, pure):
  - `AliasSwitch::searchName(string $database, string $schema, string $relation): string` → `"{$database}_{$schema}_{$relation}"`.
  - `AliasSwitch::buildIndexName(string $searchName, int $time, callable $exists): string` → `"{$searchName}__b{$time}"`; while `$exists($name)` is true, increment `$time` by one and try again.
  - `AliasSwitch::actions(string $searchName, string $newIndex, array $currentAliasTargets, bool $concreteIndexHasName): array` — the `_aliases` action list, in the spec's order.

- [ ] **Step 1: Write the failing tests:**

```php
public function testBuildIndexName(): void
{
    $this->assertSame('db_s_t__b100', AliasSwitch::buildIndexName('db_s_t', 100, fn() => false));
}
public function testBuildIndexNameAvoidsExistingIndex(): void
{
    $taken = ['db_s_t__b100', 'db_s_t__b101'];
    $this->assertSame('db_s_t__b102', AliasSwitch::buildIndexName('db_s_t', 100, fn($n) => in_array($n, $taken, true)));
}
public function testActionsForFirstBuild(): void
{
    $this->assertSame(
        [['add' => ['index' => 'db_s_t__b2', 'alias' => 'db_s_t']]],
        AliasSwitch::actions('db_s_t', 'db_s_t__b2', [], false));
}
public function testActionsTakeOverConcreteIndex(): void
{
    $this->assertSame([
        ['remove_index' => ['index' => 'db_s_t']],
        ['add' => ['index' => 'db_s_t__b2', 'alias' => 'db_s_t']],
    ], AliasSwitch::actions('db_s_t', 'db_s_t__b2', [], true));
}
public function testActionsReplacePreviousBuild(): void
{
    $this->assertSame([
        ['remove' => ['index' => 'db_s_t__b1', 'alias' => 'db_s_t']],
        ['add' => ['index' => 'db_s_t__b2', 'alias' => 'db_s_t']],
    ], AliasSwitch::actions('db_s_t', 'db_s_t__b2', ['db_s_t__b1'], false));
}
```

- [ ] **Step 2: Run** `codecept run unit AliasSwitchTest` — fails (class missing).
- [ ] **Step 3: Implement** `AliasSwitch`.
- [ ] **Step 4: Run** — passes.
- [ ] **Step 5: Commit** `feat(search): build-index naming and alias switch actions`.

---

### Task 3: Shared IndexBuilder; `PUT` uses it

**Files:**
- Create: `app/opensearch/IndexBuilder.php`
- Modify: `app/models/Sql_to_es.php` (`runSql`), `app/api/v4/controllers/Search.php` (`put_index`)
- Test: `app/tests/api/SearchV4ApiCest.php` (existing, unchanged, is the regression test)

**Interfaces:**
- Consumes: `Client` (Task 1).
- Produces:
  - `Sql_to_es::runSql($q, $schema, $rel, $priKey, $db, ?string $index = null, ?callable $onBulk = null)` — `$index` overrides `"{$db}_{$schema}_{$rel}"`; `$onBulk(int $indexedSoFar): bool` is called after every bulk request and after the final one; a `false` return stops the loop, closes the cursor, rolls back and returns `['success' => false, 'message' => 'Stopped', 'code' => 499, 'stopped' => true]`. Existing callers pass neither and behave as before.
  - `new IndexBuilder(Connection $connection, Client $client)`
  - `IndexBuilder::build(string $database, string $schema, string $relation, string $targetIndex, ?callable $onBulk = null): array` — returns `['indexed' => int, 'errors' => bool, 'errors_in' => array, 'message' => ?string]`. Creates `$targetIndex` (settings from `Setting::getSearchAnalysis()` through `SettingsComposer::compose`, mappings from `Elasticsearch::createMapFromTable("$schema.$relation", modern: true)`), bulk indexes through `Sql_to_es("4326")`, refreshes. Calls `\app\models\Database::setDb($database)` first, with the comment that explains why (moved from `put_index`). Does **not** delete an existing index; the caller decides. Throws `GC2Exception(…, 400, …, 'INDEX_BUILD_ERROR')` when the relation has no primary key, when OpenSearch rejects the index, or when `runSql` reports failure; throws `IndexBuildStopped` (a small exception class in the same file's namespace, `app\opensearch\IndexBuildStopped`) when `runSql` returns `stopped`.
  - `IndexBuilder::primaryKey(string $schema, string $relation): ?string` — the primary key column or null; used by the controller at `POST` time.

- [ ] **Step 1:** Add the two optional parameters to `Sql_to_es::runSql`. `indexedSoFar` is the row counter `$i` after the bulk. Note the existing off-by-one at `is_int($i / $bulkSize)` (it posts a bulk on row 0): leave the batching as it is.
- [ ] **Step 2:** Create `IndexBuilder` by moving the body of `Search::put_index()` (from `Database::setDb` to the refresh) into `build()`. Have `runSql` also return `'indexed' => $i` in its success array and take `indexed` from that, not from the message text.
- [ ] **Step 3:** Rewrite `Search::put_index()` to: `assertOwner()`; keep `set_time_limit(0)` and `ignore_user_abort(true)`; `$client->deleteIndex($index)` if it exists; `IndexBuilder->build(...)` with `targetIndex` = the search name; on any `Throwable` from `build`, `$client->deleteIndex($index)` and rethrow (wrap non-`GC2Exception` as `INDEX_BUILD_ERROR` 400). Response body unchanged: `index`, `message`, `errors`, `errors_in`.
- [ ] **Step 4: Run** `codecept run api SearchV4ApiCest` and `SearchPublicV4ApiCest` — both pass (9 and 10 tests).
- [ ] **Step 5: Commit** `refactor(search): one index builder for the synchronous build and the coming worker`.

---

### Task 4: Queue table and SearchJob model

**Files:**
- Modify: `app/migration/Sql.php` (append, with a comment pointing at the spec)
- Create: `app/models/SearchJob.php`
- Test: `app/tests/unit/SearchJobTest.php`

**Interfaces:**
- Produces `class SearchJob extends Model` (constructor `(?Connection $connection = null)`), modelled on `app/models/SeedJob.php` — read it first and reuse its transaction and presenter style:
  - `const STALE_RUNNING_INTERVAL = '10 minutes';`
  - `queue(array $relations, ?string $username): array` — `$relations` is a list of `['schema' => , 'table' => ]`; inserts all in one transaction; returns the uuids. A unique violation on `search_jobs_active_idx` (SQLSTATE `23505`) becomes `GC2Exception("A build of <schema>.<table> is already queued or running", 409, null, 'JOB_ACTIVE')` and nothing is inserted.
  - `get(string $uuid): ?array`, `list(?string $status, ?string $schema, ?string $table): array` (newest first)
  - `hasActive(string $schema, string $table): bool`
  - `claimOne(string $host, callable $nameBuildIndex): ?array` — `SELECT … WHERE status='pending' ORDER BY created LIMIT 1 FOR UPDATE SKIP LOCKED`, then sets `status='running', started=now(), heartbeat=now(), host, build_index = $nameBuildIndex($row)`; returns the updated row or null.
  - `heartbeat(string $uuid, int $indexed): int` — `UPDATE … SET heartbeat=now(), indexed=:i WHERE uuid=:u AND status='running'`; returns affected rows.
  - `isCancelRequested(string $uuid): bool`
  - `requestCancel(string $uuid): string` — returns `'cancelled'` (was pending, now cancelled), `'requested'` (running, flag set) or `'noop'` (already finished).
  - `finish(string $uuid, string $status, ?string $error, int $indexed = 0, bool $errors = false, array $errorsIn = []): void` — only when the row is still `running`; `errors_in` capped at 100 entries.
  - `reapStale(): array` — marks stale running rows `failed` with `error = 'stale: no heartbeat from <host>'`; returns the reaped rows (the worker needs their `build_index`).
  - `purgeFinished(int $keepDays): int`
  - `static present(array $row): array` — the spec's response fields; `schema`/`table` from `schema_name`/`relation_name`; `index` is the search name (pass the database through a second parameter: `present(array $row, string $database)`); `stale` computed; `errors` cast `(bool)`; `errors_in` decoded, `[]` when null; `_links.self` = `/api/v4/search/jobs/<uuid>`.
  - `static currentHost(): string` (as `SeedJob`).

- [ ] **Step 1: Add the DDL** from spec §3 to `app/migration/Sql.php`, each statement its own `$sqls[]` entry with `IF NOT EXISTS`.
- [ ] **Step 2: Apply it** to the dev databases the way the repo applies migrations (see how `settings.seed_jobs` reached them: `app/migration/run.php` or the startup hook; use the same entry point, do not hand-run DDL against `mydb`).
- [ ] **Step 3: Write failing unit tests** in `SearchJobTest.php`, against a scratch database the test creates through the existing unit-test helpers (see `ModelDisconnectTest`/`ConfigurationModelTest` for how unit tests obtain a `Connection`):

```php
testQueueThenGetIsPending()                    // status 'pending', indexed 0
testSecondQueueForSameRelationIs409()          // GC2Exception code 409, errorCode JOB_ACTIVE; row count still 1
testQueueArrayIsAllOrNothing()                 // [a, a] → 409 and zero rows for a
testClaimOneMarksRunningAndNamesBuildIndex()   // status 'running', build_index === 'x__b1', second claimOne() === null
testHeartbeatReturnsZeroWhenNotRunning()
testRequestCancelOnPendingRunningFinished()    // 'cancelled' / 'requested' / 'noop'
testFinishOnlyTouchesRunningRow()
testReapStaleFailsOldHeartbeat()               // set heartbeat = now() - interval '11 minutes' by SQL; error starts with 'stale: no heartbeat from'
testQueueAgainAfterFinishIsAllowed()
testPresentShape()                             // keys exactly as spec §1; stale false; index === '<db>_s_t'
```

- [ ] **Step 4: Run** `codecept run unit SearchJobTest` — fails. **Implement** `SearchJob`. **Run** — passes.
- [ ] **Step 5: Commit** `feat(search): search_jobs queue table and model`.

---

### Task 5: Worker

**Files:**
- Create: `app/inc/SearchIndexWorker.php`, `app/scripts/search_worker.php`
- Modify: `docker/conf/gc2/App.php` (the `searchIndexer` block from spec §6, with comments), `docker/Dockerfile` (cron line beside the snapshot worker's: `* * * * * sudo -u www-data flock -n /tmp/search_worker.lock php -f /var/www/geocloud2/app/scripts/search_worker.php > /proc/1/fd/1 2>&1`)
- Test: `app/tests/unit/SearchIndexWorkerTest.php`

**Interfaces:**
- Consumes: `SearchJob` (Task 4), `IndexBuilder`/`IndexBuildStopped` (Task 3), `AliasSwitch` (Task 2), `Client` (Task 1).
- Produces:
  - `new SearchIndexWorker(Connection $connection, string $database, Client $client, ?IndexBuilder $builder = null, ?SearchJob $jobs = null)` — the optional arguments are for tests.
  - `SearchIndexWorker::processPending(int $limit): array` — `['processed' => int, 'succeeded' => int, 'failed' => int, 'cancelled' => int]`.
  - `SearchIndexWorker::housekeeping(int $keepDays): void` — `reapStale()` and delete each reaped row's `build_index`; `purgeFinished($keepDays)`.
  - `SearchIndexWorker::abandonCurrent(string $reason): void` — for the script's signal/shutdown handlers: if a job is in hand, delete its build index and `finish(…, 'failed', $reason)`.

Run of one claimed job, in this order:
1. `$searchName = AliasSwitch::searchName(...)`; build index named at claim time with `AliasSwitch::buildIndexName($searchName, time(), fn($n) => $client->indexExists($n))`.
2. `builder->build(database, schema, relation, buildIndex, onBulk)` where `onBulk($n)` returns `false` when `jobs->heartbeat($uuid, $n) === 0` (job lost) or `jobs->isCancelRequested($uuid)`.
3. Success: `$targets = $client->aliasTargets($searchName)`; `$concrete = $targets === [] && $client->indexExists($searchName)`; `$client->updateAliases(AliasSwitch::actions($searchName, $buildIndex, $targets, $concrete))`; `$client->refresh($searchName)`; delete each of `$targets`; `finish(succeeded, …)`.
4. `IndexBuildStopped`: delete build index; if cancel was requested `finish(cancelled)`, else (job lost) write nothing.
5. Any other `Throwable`: delete build index (ignore a failure to delete); `finish(failed, $e->getMessage())`.

- [ ] **Step 1: Write failing unit tests** with a fake `IndexBuilder` (subclass overriding `build`) and a `Client` built on a Guzzle mock handler; `SearchJob` on a scratch database as in Task 4:

```php
testSuccessSwitchesAliasAndDeletesPreviousBuild()
    // alias targets ['db_s_t__b1'] → _aliases body equals AliasSwitch::actions(...,['db_s_t__b1'],false);
    // DELETE db_s_t__b1 sent; job status 'succeeded', indexed === builder's count
testSuccessTakesOverConcreteIndex()
    // alias lookup 404, HEAD db_s_t 200 → actions start with remove_index; no separate DELETE of db_s_t
testBuilderExceptionEndsFailedAndDropsBuildIndex()
    // builder throws GC2Exception('invalid_index_name_exception …') → status 'failed', error contains that text,
    // DELETE of the build index sent, no POST /_aliases sent
    // second case: builder throws GuzzleHttp\Exception\ConnectException → 'failed', error non-empty, no POST /_aliases
testCancelDuringBuildEndsCancelled()
    // fake builder calls $onBulk after requestCancel(); expects false; status 'cancelled'; no POST /_aliases
testLostJobWritesNothing()
    // fake builder: mark the row failed by SQL, then call $onBulk → false; row stays as the SQL left it
testProcessPendingRespectsLimit()            // 2 pending, limit 1 → processed 1, one still pending
testHousekeepingDeletesBuildIndexOfReapedJob()
```

- [ ] **Step 2: Run** `codecept run unit SearchIndexWorkerTest` — fails. **Implement** `SearchIndexWorker`. **Run** — passes.
- [ ] **Step 3: Write `search_worker.php`** on the shape of `app/scripts/snapshot_worker.php`: same includes, `Cache::setInstance()`, the same `$skip` list, optional `$argv[1]` to limit to one database; per database: `new Connection(database: $db)`, `housekeeping($keepDays)`, `processPending($batchPerDb)`, echo a line when something was processed, swallow `Throwable` per database (a database without the table is skipped), `Model::disconnect($connection)` in `finally`. Install `pcntl_signal` handlers for SIGINT/SIGTERM (with `pcntl_async_signals(true)`) and a `register_shutdown_function`, each calling `abandonCurrent('worker stopped')` on the worker in hand.
- [ ] **Step 4: Verify by hand:** queue a row with SQL in a test database of your own, run `docker exec docker-dev-1 php /var/www/geocloud2/app/scripts/search_worker.php <db>`; expected output names the database with `processed=1 ok=1`, and `curl localhost:9200/_alias/<search name>` shows one `__b…` index.
- [ ] **Step 5: Commit** `feat(search): worker that builds queued search indexes beside the live one`.

The cron line only takes effect after an image rebuild; say so in the commit body. The api tests in Task 6 run the script themselves.

---

### Task 6: v4 resource `search/jobs`, and `409` on `PUT`

**Files:**
- Create: `app/api/v4/controllers/SearchJobs.php`
- Modify: `app/api/v4/controllers/Search.php` (`put_index`: `409 JOB_ACTIVE` when `SearchJob::hasActive`; OpenAPI description of `buildSearchIndex` gains "For a large relation queue a job with POST /api/v4/search/jobs instead."; add `#[OA\Response(response: 409, …)]`)
- Test: `app/tests/api/SearchJobV4ApiCest.php`

**Interfaces:**
- Consumes: `SearchJob`, `IndexBuilder::primaryKey` .
- Produces: routes and shapes of spec §1. `#[Controller(route: 'api/v4/search/jobs/[uuid]', scope: Scope::SUPER_USER_ONLY)]`, `#[AcceptableMethods(['GET','POST','DELETE','HEAD','OPTIONS'])]`. operationIds `postSearchJob`, `getSearchJob`, `deleteSearchJob`. Schemas `SearchJob`, `SearchJobRequest`. Read `app/api/v4/controllers/Tileseeder.php` first and follow its structure for assert, uuid validation (`^[0-9a-f-]{36}(,[0-9a-f-]{36})*$`), list/one/many reads, and the 202/204 choice on `DELETE` (202 if any uuid was `running`).

`POST` validation order, all before any insert: body shape (`getAssert`: `schema` and `table` required strings, no other fields) → each relation exists (`404 TABLE_NOT_FOUND`) → each has a primary key (`400 INDEX_BUILD_ERROR`) → `queue()`.

- [ ] **Step 1: Write the Cest** (own user as in `SearchV4ApiCest::shouldPrepareUserSchemaAndLayer`, one schema, tables `poi` and `nokey`; a private helper `runWorker()` that does `exec('php /var/www/geocloud2/app/scripts/search_worker.php ' . escapeshellarg($this->userId), $out, $code)` and asserts `$code === 0`; a helper `waitFor(string $uuid, array $statuses)` polling `GET` up to 30 s, because a cron tick may have claimed the job first):

```php
shouldPrepare()
shouldQueueRunAndSearch()
    // POST {schema, table:'poi'} → 202, Location /api/v4/search/jobs/<uuid>; GET → status pending|running|succeeded,
    // index === '<db>_<schema>_poi', indexed is int; runWorker(); waitFor succeeded; indexed === row count;
    // POST …/tables/poi/search match Findme → 1 hit
shouldKeepOldIndexSearchableWhileJobIsPending()
    // insert a second row; POST job; before runWorker: search finds 1 hit (old index); after: 2 hits
shouldTakeOverAnIndexBuiltWithPut()
    // table 'putbuilt': PUT …/search → 200; POST job; runWorker; succeeded; search → hits;
    // then PUT …/search again → 200 and search → hits (PUT on an alias); DELETE …/search → 200; search → 404 INDEX_NOT_FOUND
shouldRejectSecondJobAndPutWhileActive()
    // POST job → 202; POST same → 409 JOB_ACTIVE; PUT …/search → 409 JOB_ACTIVE; DELETE job → 204; GET → cancelled
    // (if a cron tick already made it running/succeeded, skip the assertions that need 'pending' with $scenario->skip)
shouldRejectBadRequests()
    // unknown table → 404 TABLE_NOT_FOUND; 'nokey' → 400 INDEX_BUILD_ERROR; extra field → 400;
    // array [poi, nosuch] → 404 and GET list shows no new job for poi; unknown uuid → 404 JOB_NOT_FOUND; malformed uuid → 400
shouldQueueArrayAndReadSeveral()
    // POST [a, b] → 202, Location has two uuids; GET /jobs/<u1>,<u2> → array of 2; GET /jobs → bare array, newest first;
    // ?status=pending and ?table= filter
shouldFailWhenRelationIsGoneAndKeepOldIndex()
    // table 'gone' built by a job first; queue a second job; drop the table through DELETE /api/v4/schemas/{s}/tables/gone
    // (the test's own table); runWorker; job 'failed' with non-empty error.
    // Old index kept: recreate table 'gone' with the same columns and primary key, then search it → 200 with the
    // hit from the first build (the alias still points at the first build index)
shouldForbidSubUser()            // sub-user token → 403 SUPER_USER_ONLY on POST, GET and DELETE
shouldAnswerPreflight()          // OPTIONS on /jobs and /jobs/<uuid> with Access-Control-Request-Method → 2xx
shouldCleanUp()                  // DELETE …/search for the indexes the test built
```

- [ ] **Step 2: Run** `codecept run api SearchJobV4ApiCest` — fails (route missing).
- [ ] **Step 3: Implement** the controller and the `409` in `put_index`.
- [ ] **Step 4: Run** `SearchJobV4ApiCest`, `SearchV4ApiCest`, `SearchPublicV4ApiCest` — all pass.
- [ ] **Step 5: Check the OpenAPI document** builds and lists the three operations: `curl -s localhost:8080/api/v4/api.json | grep -c 'SearchJob'` (use the path `swagger.php` is served at in this repo) — expect a non-zero count and no PHP warning in `docker logs docker-dev-1`.
- [ ] **Step 6: Commit** `feat(search): v4 search index jobs`.

---

### Task 7: Changelog, docs, downstream

**Files:**
- Modify: `CHANGELOG.md` (Unreleased → Added: the jobs resource and worker; Changed: `PUT …/search` answers `409 JOB_ACTIVE` while a job is active, and a search index name may be an alias), `docs/pages` where the Search API is documented (grep for `buildSearchIndex` or `/search`), the spec (record any deviation made during implementation under a "Deviations" heading)

- [ ] **Step 1:** Write the changelog entries and the docs section (routes, body, statuses, cancel, "old index answers until the switch", the known limit on changes during a build).
- [ ] **Step 2: Run the full api suite** in the foreground: `docker exec -w /var/www/geocloud2/app docker-dev-1 php vendor/bin/codecept run api`. Expected: no failures other than ones that fail on master too; list any that do.
- [ ] **Step 3: Commit** `docs(search): search index jobs`.
- [ ] **Step 4: Tell downstream** (SDK session, and note for MCP/skills): operationIds `postSearchJob`, `getSearchJob`, `deleteSearchJob`; `409 JOB_ACTIVE` on `buildSearchIndex`; index name may be an alias; needs an image rebuild for the cron line.
