# Search index jobs — queued index builds with a worker — design

- **Date:** 2026-12-03
- **Status:** approved in chat 2026-12-03, spec for implementation
- **Related:** `app/api/v4/controllers/Search.php` (the synchronous build this
  complements), `2026-09-15-snapshot-api-design.md` and
  `2026-09-30-tileseeder-v4-design.md` (the queue and worker patterns this copies)

## Goal

Building the search index of a large relation becomes a queued job run by a
worker, so it does not depend on an HTTP request staying open for minutes, and so
that search keeps answering from the old index until the new one is complete.

## Why

`PUT /api/v4/schemas/{schema}/tables/{table}/search` builds the index inside the
request. On 2026-12-03 a build of a view with 2.6 million rows stopped on PHP's
30 second limit and left an index with part of the rows; nothing told the caller.
The limit is now lifted for that call, but four problems remain that a request
cannot solve:

1. A proxy or load balancer in front of PHP may cut a call that runs for minutes.
2. A killed process leaves a partial index and no record that the build failed.
3. Two builds of the same index can run at once.
4. The index is dropped before the build, so search is down while it runs and
   gone if it fails.

## Decisions

Decided by the user:

1. **A worker script builds the index**, like the snapshot worker.
2. **`PUT …/search` stays synchronous.** It is the simple call for small
   relations, and the SDK, the MCP tool `buildSearchIndex` and the existing tests
   rely on its `200` with the result.

My calls, open to correction:

3. **Build beside, then switch.** A job builds into a new index and moves the
   name `<database>_<schema>_<table>` to it in one atomic step when every row is
   in. The name becomes an OpenSearch alias. A failed or cancelled job changes
   nothing for searchers.
4. **The snapshot pattern, inline.** Rows in the tenant's `settings.search_jobs`,
   claimed with `FOR UPDATE SKIP LOCKED` by a cron tick that builds the index
   itself. Not the tile seeder's detached run: a build takes minutes, not hours.
   If builds start to queue behind each other across databases, moving to a
   detached run per job is a later change with no API impact.
5. **One active job per relation.** A second `POST` for a relation that has a
   `pending` or `running` job is `409`.
6. **Owner only**, as building and dropping are today.

## Non-goals

- Incremental indexing. A job rebuilds the whole relation.
- A percentage. A job reports rows indexed so far; the total of a view is not
  known without counting it.
- A recurring build. That stays a scheduler concern (a possible `index` flag on
  scheduler jobs, the way `snapshot` works, is a follow-up).
- Changing how search itself works, on any API version.

## 1. Resource and routes

```php
#[Controller(route: 'api/v4/search/jobs/[uuid]', scope: Scope::SUPER_USER_ONLY)]
```

| Method | Route | Behaviour |
|---|---|---|
| `POST` | `/api/v4/search/jobs` | One object or an array. Validates every relation, queues, answers **202** with `Location: /api/v4/search/jobs/<uuid[,uuid…]>`. |
| `GET` | `/api/v4/search/jobs` | List, newest first. Filters `?status=`, `?schema=`, `?table=`. |
| `GET` | `/api/v4/search/jobs/{uuid}` | One job (object) or several by comma separated uuids (array). |
| `DELETE` | `/api/v4/search/jobs/{uuid}` | Cancel. **204** for a `pending` job (cancelled outright) or a finished one (no-op), **202** for a `running` one (the worker acts on it). Every uuid is validated before anything is written. |

`OPTIONS` stubs for both the bare route and the uuid route.

Request body:

```json
{ "schema": "dar", "table": "adgangsadresser_view" }
```

Response (single job):

```json
{ "uuid": "…", "schema": "dar", "table": "adgangsadresser_view",
  "index": "mydb_dar_adgangsadresser_view",
  "status": "running", "stale": false, "indexed": 1250000,
  "errors": false, "errors_in": [], "error": null,
  "username": "mydb", "host": "ip-10-0-1-7",
  "created": "…", "started": "…", "finished": null, "heartbeat": "…",
  "cancel_requested": null,
  "_links": { "self": "/api/v4/search/jobs/…" } }
```

`index` is the name clients search, not the concrete index behind it. `errors`
and `errors_in` mean what they mean on the synchronous build: documents
OpenSearch rejected. `errors_in` is capped at 100 entries.

Errors:

| Status | Code | When |
|---|---|---|
| 400 | `INVALID_REQUEST` | Body fails validation |
| 400 | `INDEX_BUILD_ERROR` | The relation has no primary key (checked at `POST`, so the job is not queued) |
| 404 | `TABLE_NOT_FOUND` | The relation does not exist |
| 404 | `JOB_NOT_FOUND` | Unknown uuid |
| 409 | `JOB_ACTIVE` | The relation already has a `pending` or `running` job |
| 403 | `SUPER_USER_ONLY` | Caller is a sub-user |

A `POST` with an array is all or nothing: one bad entry queues none.

## 2. Status model

```
pending ──claim──> running ──┬──> succeeded   (alias moved)
                             ├──> failed      (error, or reaped as stale)
                             └──> cancelled   (cancel_requested honoured)
pending ──cancel──> cancelled
```

`stale` is computed: `status = 'running' AND heartbeat < now() -
SearchJob::STALE_RUNNING_INTERVAL` (**'10 minutes'**; the worker heartbeats after
every bulk request, a few times a second). The tick marks stale rows `failed`
with `error = 'stale: no heartbeat from <host>'` and deletes the half-built
index.

## 3. Table — `app/migration/Sql.php`

```sql
CREATE TABLE IF NOT EXISTS settings.search_jobs (
  uuid             UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
  schema_name      TEXT NOT NULL,
  relation_name    TEXT NOT NULL,
  status           VARCHAR(32) NOT NULL DEFAULT 'pending'
                   CHECK (status IN ('pending','running','succeeded','failed','cancelled')),
  build_index      TEXT,            -- concrete index being built
  indexed          BIGINT NOT NULL DEFAULT 0,
  errors           BOOLEAN NOT NULL DEFAULT FALSE,
  errors_in        JSONB,
  error            TEXT,
  username         VARCHAR(255),
  host             TEXT,
  created          TIMESTAMPTZ NOT NULL DEFAULT now(),
  started          TIMESTAMPTZ,
  finished         TIMESTAMPTZ,
  heartbeat        TIMESTAMPTZ,
  cancel_requested TIMESTAMPTZ
);
CREATE UNIQUE INDEX IF NOT EXISTS search_jobs_active_idx
  ON settings.search_jobs (schema_name, relation_name)
  WHERE status IN ('pending','running');
CREATE INDEX IF NOT EXISTS search_jobs_status_created_idx
  ON settings.search_jobs (status, created);
```

The partial unique index is what enforces decision 5; the controller turns the
unique violation into `409 JOB_ACTIVE`. Finished rows older than
`searchIndexer.keepDays` (default 30) are deleted by the tick.

## 4. Build beside, then switch

- **Search name:** `<database>_<schema>_<table>`, unchanged. Every search on v2
  and v4 keeps using it.
- **Build index:** `<search name>__b<unix time>`, recorded in `build_index`.
- **Switch:** one `POST /_aliases` with, in this order, `remove_index` for a
  concrete index that still carries the search name (one built by `PUT` or by
  v2), `remove` for the alias on the previous build index, and `add` for the
  alias on the new one. OpenSearch applies the actions atomically, so a search
  never sees a moment without an index.
- **After the switch:** refresh, then delete the previous build index.
- **On failure, cancel or stale:** delete the build index. The search name still
  points where it did.

Rows changed in the relation while a job runs are in the new index only if the
cursor had not passed them yet. Single-document updates through v2's notify
trigger land in the old index during a build and are not carried over. This is no
worse than today, where the index is empty during a build, and is recorded here
as a known limit.

### What else must understand the alias

An alias cannot be deleted as if it were an index, so three existing paths
change. All go through `app\opensearch\Client`:

- `Client::deleteIndex($name)`: when the name is an alias, delete the concrete
  indices behind it.
- `PUT …/search` (synchronous build): deletes through the above, then creates a
  concrete index with the search name as today. It answers `409 JOB_ACTIVE` when
  the relation has a `pending` or `running` job, so the two builders never race.
- `DELETE …/search`: deletes through the above.
- `app\models\Elasticsearch::delete($index)` called without a document id drops
  a whole index by name with its own curl call. Its callers are legacy; when the
  name is an alias it must drop the indices behind it too. Legacy code is touched
  only for this. (Deleting one document by id through the alias works as it is:
  the alias has a single index behind it.)

Correction 2026-12-03, while planning: an earlier draft said v2's `delete`
endpoint drops the index. It deletes one document by id and needs no change.

Reads need nothing: `_search`, `HEAD` and `_mapping` on an alias answer as on an
index. `app/models/Table.php` and `app/models/Layer.php` only ask whether the
search host is online and are unaffected (checked while planning).

## 5. Shared builder — `app/opensearch/IndexBuilder.php`

The body of `Search::put_index()` moves into a class both callers use:

```php
new IndexBuilder($connection, $client)
    ->build(schema: 'dar', relation: 'adgangsadresser_view',
            targetIndex: 'mydb_dar_adgangsadresser_view__b1764763200',
            onBulk: fn(int $indexed): bool => …);   // false stops the build
```

It composes settings and mapping (per-database analysis, per-column
`elasticsearch` metadata), creates `targetIndex` and bulk indexes the rows.
`onBulk` is called after every bulk request; the worker uses it to heartbeat,
write `indexed` and read `cancel_requested`. `PUT` passes the search name as
`targetIndex` and no callback.

`Sql_to_es::runSql()` gets two optional parameters for this, a target index name
and the callback; its existing callers are unaffected. It and
`Elasticsearch::createMapFromTable()` still take the database from the process
global, so the builder sets it (`Database::setDb`) as `put_index()` does today.
Threading a `Connection` through those two legacy classes is the right fix and
is left to the plan to size; it is not required for the worker, which handles
one database at a time in a CLI process.

## 6. Worker — `app/scripts/search_worker.php`

Cron every minute under `flock -n`, as the snapshot worker:

```
for each database in Database::listAllDbs() (minus the system databases):
    reap stale running rows; delete their build index
    delete finished rows older than keepDays
    up to searchIndexer.batchPerDb (default 1) times:
        claim one pending row (… ORDER BY created LIMIT 1 FOR UPDATE SKIP LOCKED)
        status='running', started=now(), host=<node>, build_index=<name>
        IndexBuilder->build(…, onBulk: heartbeat + indexed + cancel check)
        succeeded: switch alias, refresh, delete previous build index
        failed / cancelled: delete build index, record error
    Model::disconnect($connection)
```

No PHP time limit (CLI). SIGINT/SIGTERM handlers and a shutdown function mark a
row the process still owns as `failed` and delete its build index, so a killed
worker does not leave a row `running` until the reaper finds it.

The heartbeat update is conditional on `status = 'running'`; when it touches no
row the worker has lost the job (reaped), stops, and deletes its build index
without writing a status.

Optional first argument limits the run to one database, as the snapshot worker;
the api tests use that to run a job on demand.

Config, added to the template `docker/conf/gc2/App.php` with comments and read
with defaults:

```php
"searchIndexer" => [
    "batchPerDb" => 1,   // jobs built per database per tick
    "keepDays" => 30,    // finished job rows kept
],
```

Dockerfile: one cron line beside the snapshot worker's.

## 7. Cancel

1. `DELETE` on `pending`: `cancelled`, `finished = now()`, **204**.
2. `DELETE` on `running`: `cancel_requested = now()`, **202**. The worker sees it
   at the next bulk, stops, deletes the build index and writes `cancelled`.
3. `DELETE` on a finished job: no-op **204**.

## 8. OpenAPI and downstream

`OA\Schema` `SearchJob` and `SearchJobRequest`; operationIds `postSearchJob`,
`getSearchJob`, `deleteSearchJob`; `POST` body and `GET` response documented as
`oneOf` object or array. The description of `buildSearchIndex` says that large
relations should use a job.

Tell the SDK, the MCP server and the GC2 skills (`gc2-search`) about the three
operations, the `409 JOB_ACTIVE` on `PUT`, and that the index name may now be an
alias.

## 9. Tests

- **Unit:** `IndexBuilder` naming and the alias action list (given what currently
  carries the search name: nothing, a concrete index, a previous build index).
- **Api, `SearchJobV4ApiCest`** (own user, needs OpenSearch, runs the worker for
  its own database through the script's argument):
  - queue, run, `succeeded`, search finds the rows;
  - the old index answers searches while a job is `pending`, and after a rebuild
    the new rows are found;
  - a relation first built with `PUT` is taken over by a job and still searchable;
  - `PUT` after a job (alias in place) works; `DELETE …/search` on an alias works;
  - second `POST` for the same relation is `409`; `PUT` during a pending job is `409`;
  - cancel of a pending job; a job on a relation dropped after queueing ends
    `failed` and leaves the old index searchable;
  - sub-user is `403`; array `POST` with one bad entry queues none.
- `SearchV4ApiCest` and `SearchPublicV4ApiCest` must pass unchanged.

## 10. Rollout

Additive: a new table, a new route, a new cron line. An existing index becomes an
alias the first time a job builds its relation. Going back to an older build
after that is the one thing to know: the old `PUT` and `DELETE` delete by name
and fail on an alias, so such an index must be dropped by hand first.

## Left to the plan

- Whether to thread `Connection` through `Sql_to_es` and
  `Elasticsearch::createMapFromTable` now or keep the global.
- Bulk size and how often `indexed` is written (every bulk, or every N).
- Exact wording of OpenAPI descriptions.

## Deviations (recorded during implementation, 2026-12-03)

- **Four operationIds, not three.** The list read is `getSearchJobs`; one
  operationId cannot sit on two paths.
- **Names in the request body** must match `^[\p{L}\p{N}_\-]+$` and be at most 63
  characters. A relation named otherwise can only be built with `PUT`.
- **"No primary key" is now a real check.** `Model::getPrimeryKey()` answers `gid`
  for anything without a primary key; the builder verifies that the column
  exists. This also applies to `PUT`, which used to index such a relation with
  made-up document ids.
- **An empty relation** used to crash the bulk indexer on its last, empty bulk;
  fixed in the shared builder, for `PUT` as well.
- **Cleanup never drops a live index.** A failed or reaped job's build index is
  kept when the search name already points at it (a worker that died between the
  switch and the status write).
- **Worker memory limit** defaults to 512M (`memoryLimit` in `App.php`
  overrides), not the snapshot worker's 128M.
- **`Sql_to_es` and `createMapFromTable` keep the process-global database**
  (`Database::setDb`), as left open in "Left to the plan".
- **No `docs/pages` change:** the Sphinx pages do not document the Search API.
