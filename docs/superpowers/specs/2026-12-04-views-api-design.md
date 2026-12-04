# Views and materialized view refresh in v4 — design

Status: approved 2026-12-04
Date: 2026-12-04

## Intent

v4 can list, rename, drop and describe views and materialized views through the
Table API, but it cannot create one or change its definition, and it cannot
refresh a materialized view. Today that takes the old GUI (`/controllers/layer`)
or raw SQL, and v3 has only a synchronous "refresh every materialized view in
these schemas" call that runs inside the request.

This adds the two missing pieces:

1. A view resource: create a view or a materialized view from a SELECT, and
   replace the definition of a plain view.
2. Refresh jobs: a materialized view is refreshed by a queued job that a worker
   script runs from cron, the way search index jobs are built. A refresh can
   take minutes or hours and must not live inside an HTTP request.

For the database owner only.

## Goals

- Create a view or a materialized view in a schema from a name and a SELECT.
- A materialized view is always created `WITH NO DATA`. It holds nothing until
  its first refresh job has run.
- Replace the definition of a plain view (`CREATE OR REPLACE VIEW`).
- Read a view's definition, whether it is materialized, and whether it is
  populated.
- Queue, watch and cancel a refresh of a materialized view, with the same job
  contract clients already know from search index jobs: `202`, `status`,
  `heartbeat`, `stale`, `DELETE` to cancel.

## Non-goals

- Drop, rename, comments, columns and privileges of a view. They stay in the
  Table API (`/api/v4/schemas/{schema}/tables/{table}`), which already handles
  views and materialized views.
- Changing the definition of an existing materialized view. PostgreSQL has no
  `CREATE OR REPLACE MATERIALIZED VIEW`; it would mean drop and create, which
  loses data, indexes and privileges and fails when other views depend on it.
  The API refuses and tells the caller to drop and create (decided by Martin).
- Scheduling refreshes. A caller (or the scheduler, later) posts a job when it
  wants one.
- Refreshing in dependency order, or "refresh all in schema". One job, one view.
- Sub-user access.
- The star-view store (`/api/v4/views/backup`, `/restore`) and v3
  `View` are not touched.

## Anti-goals

- A refresh that is running must never look dead, and a dead one must never
  look running for ever. That is why the worker needs a real heartbeat.
- A request must never be able to run more than the one statement it is for.
  The definition is SQL written by the caller; it must not be a way to stack a
  second statement behind the `CREATE`.
- A failed or cancelled refresh leaves the view as it was (PostgreSQL does this
  by itself: the refresh is one transaction).

## Constraints

- AGENTS.md v4 rules: one controller per resource, explicit `Connection`,
  response helpers, `GC2Exception` with stable codes, `oneOf` single/list,
  OpenAPI attributes on every action, `OPTIONS` stubs, an api Cest that
  provisions its own user.
- Background work: cron line under `flock -n`, `Model::disconnect()` per
  database, heartbeat rows that can be reaped.
- `REFRESH MATERIALIZED VIEW` is one blocking statement. PDO cannot do anything
  else on the session while it runs.
- Schema change goes into `app/migration/Sql.php`, idempotent.

## Approaches

How a refresh job stays observable and stoppable while one statement runs:

**A. Asynchronous query with a real heartbeat (chosen).** The worker sends the
`REFRESH` with `pg_send_query()` on a `pg_connect()` connection and waits in a
loop. Each turn of the loop it writes the heartbeat and looks for a cancel
request on the job model's own PDO session; on cancel it calls
`pg_cancel_query()`. Same contract as search index jobs. Costs: one statement
runs through the `pg_*` functions instead of PDO.

**B. No heartbeat, backend pid in the job row.** The worker stores
`pg_backend_pid()` and runs the refresh blocking. Liveness is a lookup in
`pg_stat_activity`, cancel is `pg_cancel_backend()` from the API. Simpler
worker, but `stale` becomes a lookup instead of a time limit, the API cancels
another session's query, and a pid can be reused.

**C. Neither.** `running` until done, dead jobs cleared after a fixed time. A
long refresh cannot be told from a dead one and nothing can be stopped.

Martin chose A: clients meet the same job model as for search indexes and
snapshots.

## Design

### 1. View resource

File `app/api/v4/controllers/SchemaView.php`, class `SchemaView`. The
uncommitted `View2.php` on the same route is deleted first (Martin's own
earlier start on this feature; nothing of it is kept). Route
`api/v4/schemas/{schema}/views/[view]`, `Scope::SUPER_USER_ONLY`, methods
`GET`, `POST`, `PATCH`, `HEAD`, `OPTIONS`. `DELETE` and `PUT` answer
`405 METHOD_NOT_ALLOWED`.

Resource (`#[OA\Schema(schema: 'SchemaView')]`):

| Field | Type | |
|---|---|---|
| `name` | string | View name, without schema |
| `definition` | string | The SELECT, as PostgreSQL stores it (`pg_get_viewdef`) |
| `materialized` | boolean | |
| `populated` | boolean, nullable | For a materialized view: whether it holds data (`pg_matviews.ispopulated`). `null` for a plain view. Read-only |
| `_links` | object | `self`, and `table` pointing at the Table API resource |

`GET /api/v4/schemas/{schema}/views` — bare array of every view and
materialized view in the schema, ordered by name.
`GET …/views/{view}` — one name gives an object, a comma list an array
(`getResponse($rows, single: count($rows) === 1)`). `404 VIEW_NOT_FOUND` when
a name is not a view or materialized view in the schema (a table is not a
view). operationId `getView`.

`POST /api/v4/schemas/{schema}/views` — body `{name, definition,
materialized?}` (`materialized` defaults to `false`), one object or an array
of objects. `201` with `Location: /api/v4/schemas/{schema}/views/<n1,n2>`.
operationId `postView`.
- Plain view: `CREATE VIEW "<schema>"."<name>" AS <definition>`.
- Materialized: `CREATE MATERIALIZED VIEW … AS <definition> WITH NO DATA`.
- An array is created in one transaction, in the order given (so a later view
  may select from an earlier one); one failure creates none.
- After creation the schema's missing layer rows are inserted
  (`Layer::insertDefaultMeta($schema)`), as table creation does, so the view
  is a layer straight away.
- Errors: `400 INPUT_VALIDATION_ERROR` (body shape), `400 INVALID_NAME`,
  `400 INVALID_DEFINITION` (PostgreSQL rejected the statement; its message is
  passed on), `409 RELATION_EXISTS` (a relation of that name exists in the
  schema, whatever its kind), `404 SCHEMA_NOT_FOUND`.

`PATCH /api/v4/schemas/{schema}/views/{view}` — body `{definition}` only, on
exactly one view. `303` with `Location`. operationId `patchView`.
- Plain view: `CREATE OR REPLACE VIEW … AS <definition>`. PostgreSQL only
  allows a replacement that keeps the existing columns (same names, types and
  order; new columns at the end). Anything else is its error, passed on as
  `400 INVALID_DEFINITION`.
- Materialized view: `409 MATERIALIZED_VIEW_NOT_REPLACEABLE`, message
  "The definition of a materialized view cannot be replaced. Drop it
  (DELETE /api/v4/schemas/{schema}/tables/{view}) and create it again."
- `404 VIEW_NOT_FOUND` when the name is not a view. PATCH never creates.
- After a replacement the relation's cached metadata is cleared the way the
  Table API clears it on a column change, since columns may have been added.

Name: `^[\p{L}\p{N}_]+$` (unicode), at most 63 characters, not starting with a
digit; always double-quoted in SQL. The schema comes from the route and goes
through the existing schema check.

**One statement only.** The definition is concatenated into the `CREATE`
statement, so it must not be able to end that statement and start another.
The statement is therefore sent with `pg_query_params()` (no parameters) on a
`pg_connect()` connection of the controller's own, opened with
`PGSQL_CONNECT_FORCE_NEW` from the threaded `Connection` and closed in a
`finally`. That is the extended query protocol, where PostgreSQL refuses more
than one command ("cannot insert multiple commands into a prepared
statement"). PDO is not used for it: `Model` runs PDO with emulated prepares,
where a stacked statement would run, and with emulation off PDO rewrites `?`,
which breaks the jsonb operators `?`, `?|` and `?&` in a definition.

Every create and replace runs inside `BEGIN … COMMIT` on that connection, a
single view too, so the statement stays on one backend behind a
transaction-pooling PgBouncer. `insertDefaultMeta` and cache clearing run
after the commit, on the model's usual session.

A single trailing semicolon and surrounding whitespace are trimmed first. No
attempt is made to parse or restrict the SELECT beyond that: the caller is the
database owner, who can run the same SQL through the SQL API. This is a
recorded deviation from AGENTS.md §3 ("never interpolate request input into
SQL"): a view definition cannot be a bound parameter.

Whether a name is a view, a materialized view or something else is read from
`pg_class.relkind` directly, not from `Model::isTableOrView()`, whose cache
can still call a relation a view after it was dropped and created again as a
materialized view.

### 2. Refresh jobs

Table `settings.view_refresh_jobs` (in `app/migration/Sql.php`), modelled on
`settings.search_jobs`:

```
uuid UUID PK default uuid_generate_v4()
schema_name TEXT NOT NULL
relation_name TEXT NOT NULL
concurrently BOOLEAN NOT NULL DEFAULT FALSE
status VARCHAR(32) NOT NULL DEFAULT 'pending'   -- pending|running|succeeded|failed|cancelled
error TEXT
username VARCHAR(255)
host TEXT
created TIMESTAMPTZ NOT NULL DEFAULT now()
started, finished, heartbeat, cancel_requested TIMESTAMPTZ
```
Partial unique index on `(schema_name, relation_name) WHERE status IN
('pending','running')`: one active refresh per view. Index on
`(status, created)`.

Model `app/models/ViewRefreshJob.php`, same shape as `SearchJob`: `queue`,
`get`, `list`, `claimOne` (`FOR UPDATE SKIP LOCKED`), `heartbeat`,
`isCancelRequested`, `requestCancel`, `finish`, `reapStale`, `purgeFinished`,
`present`, with the `ownSession` constructor flag (the worker's bookkeeping
must not share a session with anything else). `STALE_RUNNING_INTERVAL` is
`'10 minutes'`.

Controller `app/api/v4/controllers/ViewRefresh.php`, route
`api/v4/views/refreshes/[uuid]`, `Scope::SUPER_USER_ONLY`, methods `GET`,
`POST`, `DELETE`, `HEAD`, `OPTIONS`.

Resource `ViewRefresh`: `uuid`, `schema`, `view`, `concurrently`, `status`,
`stale` (running with a heartbeat older than five minutes), `error`,
`username`, `host`, `created`, `started`, `finished`, `heartbeat`,
`cancel_requested`, `_links.self`, `_links.view`.

- `POST /api/v4/views/refreshes` — `{schema, view, concurrently?}`, one object
  or an array. `202` with `Location: /api/v4/views/refreshes/<uuid[,uuid]>`
  and the job(s) as body. operationId `postViewRefresh`. Errors:
  `404 VIEW_NOT_FOUND`, `400 NOT_MATERIALIZED` (a plain view or a table),
  `409 JOB_ACTIVE`, `400 INPUT_VALIDATION_ERROR`. Every item is validated
  before any is queued.
- `GET /api/v4/views/refreshes` — bare array, newest first, filters `status`,
  `schema`, `view`. operationId `getViewRefreshes`.
- `GET …/refreshes/{uuid}` — one uuid an object, a comma list an array.
  `404 JOB_NOT_FOUND`. operationId `getViewRefresh`.
- `DELETE …/refreshes/{uuid}` — a pending job is cancelled at once (`204`); a
  running job gets `cancel_requested` and the worker stops it (`202`); a
  finished job is `204`. operationId `deleteViewRefresh`.

`concurrently: true` asks for `REFRESH MATERIALIZED VIEW CONCURRENTLY`, which
keeps the view readable during the refresh but needs a unique index and a view
that is already populated. That is not checked at `POST`; when PostgreSQL
refuses, the job ends `failed` with its reason.

### 3. Worker

Built like the tile seeder, not like the search worker (decided by Martin): a
refresh can last hours, and one long refresh must not hold back every other
refresh on the server.

- `app/scripts/view_refresh_worker.php` is the cron tick. It follows
  `app/scripts/seed_worker.php`: visit every database once to reap stale jobs
  and add up the refreshes running on this node (`count(*) WHERE status =
  'running' AND host = :host`, from the job table, not from process lists);
  then, while that total is under `viewRefresher.maxConcurrent`, claim the
  oldest pending job and spawn one detached run for it. `Model::disconnect()`
  per database. Optional database argument, as the other workers have.
- `app/scripts/view_refresh_run.php <database> <uuid>` runs one claimed job
  to its end, using `app/inc/ViewRefreshWorker.php`. It is spawned as
  `setsid nohup timeout -s SIGINT -k 60 <maxHours>h php … > /proc/1/fd/1 2>&1 &`,
  exactly as `seed_worker.php` spawns `seed_run.php`. Signal and shutdown
  handlers finish the job row.
- Cron line in `docker/Dockerfile`:
  `* * * * * sudo -u www-data flock -n -o /tmp/view_refresh_worker.lock php -f …/view_refresh_worker.php > /proc/1/fd/1 2>&1`
  (`-o` so a spawned run does not inherit the lock, as for the seeder).
- Settings block `viewRefresher` in `docker/conf/gc2/App.php`:
  `maxConcurrent` (default 1, per node: the cost is load on PostgreSQL),
  `maxHours` (default 12; a run that exceeds it is stopped by `timeout` and
  ends `failed`), `keepDays` (default 30).

Per run (the tick has already claimed the job: `running`, `started`, `host`,
first heartbeat):
1. Read the job; stop if it is no longer `running` on this host.
2. Open a `pg_connect()` connection to the job's database with
   `PGSQL_CONNECT_FORCE_NEW` and `application_name=gc2_view_refresh_<uuid>`,
   so the backend that runs this job can be found again.
3. `pg_send_query()` with `SET LOCAL statement_timeout = 0; REFRESH
   MATERIALIZED VIEW [CONCURRENTLY] "<schema>"."<view>"` as one query string
   (identifiers quoted; nothing else is interpolated). One simple query is one
   implicit transaction, so the timeout setting neither leaks onto a pooled
   connection nor lands on another backend than the refresh.
4. Loop until `pg_connection_busy()` is false, waiting on the connection's
   socket with a timeout of about one second. Every ten seconds: write the
   heartbeat and read `cancel_requested` on the job model's own PDO session.
   On a cancel request: `pg_cancel_query()`, then keep looping until the
   server has answered.
   If the heartbeat write touches no row (the job was reaped or is no longer
   this worker's), cancel the query too, as `SearchIndexWorker` does.
5. Read every result. No error: `succeeded`. SQLSTATE `57014` (query
   cancelled) after a cancel request: `cancelled`. Any other error: `failed`
   with PostgreSQL's message.
6. Close the `pg` connection.

A view dropped between `POST` and the claim fails with PostgreSQL's "does not
exist" as the job's error. SIGTERM/SIGINT (also from `timeout`): cancel the
query, finish the job `failed` with "worker stopped". Housekeeping each tick: `reapStale()` marks
`running` rows with no heartbeat for ten minutes as `failed` ("stale: no
heartbeat"). A worker that died without a signal (SIGKILL, out of memory)
leaves its backend running: PostgreSQL does not notice a dead client until it
writes to it, so the refresh would run on and commit behind a job that says
`failed`. Before it marks a row, the reaper therefore cancels the orphan:
`SELECT pg_cancel_backend(pid) FROM pg_stat_activity WHERE datname =
current_database() AND application_name = 'gc2_view_refresh_<uuid>'`. No such
backend is the normal case and not an error. `purgeFinished(keepDays)`.

PgBouncer in transaction mode: the design avoids what breaks there (session
`SET`, statements outside a transaction, session state between statements),
and PgBouncer forwards cancel requests. It is tested against a direct
connection only; the pooled path is by construction, not by test.

### 4. Tests

- Unit `ViewRefreshJobTest`: the model against a dev database, as
  `SearchJobTest` does (own rows only).
- Unit `ViewRefreshWorkerTest` against real PostgreSQL, with a materialized
  view whose SELECT calls `pg_sleep()` so it runs for a few seconds: the
  heartbeat moves while it runs (read from another session), a cancel from
  another session stops it and leaves the view unpopulated, a dropped view
  fails with a reason, a plain success populates.
- Api `SchemaViewV4ApiCest`: create plain and materialized (unpopulated),
  array create in order, replace a plain view, refuse replacing a
  materialized one, refuse a stacked statement, a definition with the jsonb
  `?` operator, `409 RELATION_EXISTS`, the view shows up in the Table API and
  as a layer, sub-user `403`. An unpopulated materialized view cannot be
  selected from; the test reads it through the Table API (single and list)
  and the layer API before its first refresh, and any of those that fail on
  it are made to tolerate it.
- The route `api/v4/views/refreshes` coexists with `View`'s
  `api/v4/views/(action)` only because `View` has no `<verb>_refreshes`
  method; a comment in `View.php` says so and the Cest's first request
  proves it.
- Api `ViewRefreshV4ApiCest`: queue, run the tick for the test database and
  wait for the spawned run, see `succeeded` and `populated: true`; `JOB_ACTIVE`;
  `NOT_MATERIALIZED`; cancel a pending job; `concurrently` on an unpopulated
  view ends `failed` with the reason.

### 5. Docs and downstream

`CHANGELOG.md` entry. Tell the SDK, MCP server and skills sessions: new
operations `getView`, `postView`, `patchView`, `postViewRefresh`,
`getViewRefresh`, `getViewRefreshes`, `deleteViewRefresh`; the cron line needs
an image rebuild; the migration must run before the endpoints work.

## Calls made by the author (not decided by Martin)

- File and class name `SchemaView` (asked for: "another name than View2").
- operationIds `getView`, `postView`, `patchView` (approved). The uncommitted
  `View2.php` with its `getViews` was Martin's own start on this feature and
  is deleted, not carried over.
- Refresh jobs live at `/api/v4/views/refreshes`, next to
  `/api/v4/views/backup` and `/restore` (checked: the two routes coexist).
- DDL goes through `pg_query_params()` on its own connection, not PDO.
- The reaper cancels an orphaned refresh by `application_name`.
- Body-shape errors use `INPUT_VALIDATION_ERROR`, which `validateRequest()`
  emits; the controller's own checks use the codes listed above.
- No `docs/pages` change: the Sphinx pages do not describe the v4 API.
- `concurrently` is an explicit field, validated by PostgreSQL at run time.
- `RELATION_EXISTS` is one code for any existing relation of that name.
- Created views become layers at once (`insertDefaultMeta`), without a
  default class or mapfile rewrite.
- Heartbeat every ten seconds, `stale` flag after five minutes, reaped after
  ten.
- `maxConcurrent` 1 and `maxHours` 12 as defaults, the tile seeder's values.

## Deviations

Recorded during implementation (2026-12-04).

- **Job table column.** The flag is stored as `concurrent`. `CONCURRENTLY` is a
  reserved word in PostgreSQL and cannot be a column name unquoted. The API field is
  `concurrently`, as designed.
- **405 for unsupported verbs.** An unlisted method is `406 NOT_ACCEPTABLE` in this
  framework. `SchemaView` lists `DELETE` and `PUT`, and `ViewRefresh` lists `PATCH` and
  `PUT`, in `AcceptableMethods` so that they reach the controller, which answers `405
  METHOD_NOT_ALLOWED` with where to go instead.
- **Cancelling the query.** The run cancels its refresh from the job session, by the
  refresh connection's `application_name` (`pg_cancel_backend` over `pg_stat_activity`,
  as the reaper does), not with `pg_cancel_query()`. PHP's `pg_cancel_query()` also
  reads and discards the results, so the run could not tell a stopped refresh from one
  that had just finished; and behind PgBouncer the pid the client knows is not the
  server's. `pg_cancel_query()` is the fallback when the job session fails, and the
  refresh then counts as stopped.
- **Waiting for the refresh.** The query string gives two results (the `SET LOCAL` and
  the `REFRESH`). PostgreSQL sends the first early when it has a notice to deliver, so
  the run waits until there are no more results, not until one is ready.
- **Name rule.** `INVALID_NAME` applies to the name a view is created under. Names in
  the path of `GET`/`PATCH …/views/{view}` and in a refresh request are only looked up
  (bound and quoted), so a view made with SQL under another kind of name can be read and
  refreshed; an unknown one is `404 VIEW_NOT_FOUND`.
- **NUL byte.** A definition containing a NUL byte is `400 INVALID_DEFINITION`: libpq
  ends the statement there, which would drop `WITH NO DATA`.
- **Relation check.** `Database::doesRelationExist()` now takes SQLSTATE `55000` (a
  materialized view that has not been populated) as existing. Without it the Table and
  layer APIs answered `404` for a new materialized view, and it could not be dropped or
  renamed before its first refresh.
- **List filter.** An unknown `status` on `GET /api/v4/views/refreshes` is `400
  INVALID_REQUEST`, not an empty list.
- **Cache.** `Table::clearRelationCache()` is new and public; the view controller calls
  it after create and replace. `clearCacheOnSchemaChanges()` stays private.

## Left to the builder

- How `SchemaView` clears metadata caches after a replacement (follow
  `Table`'s `clearCacheOnSchemaChanges`).
- Whether shared job code between `SearchJob` and `ViewRefreshJob` is worth
  extracting; duplication is acceptable.
- The exact socket wait in the worker loop (`pg_socket()` + `stream_select()`
  or a short sleep with `pg_consume_input()`).
