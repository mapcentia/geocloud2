<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\models;

use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Model;
use Override;
use app\opensearch\AliasSwitch;
use PDOException;

/**
 * The search index job queue in settings.search_jobs
 * (docs/superpowers/specs/2026-12-03-search-index-jobs-design.md).
 *
 * A build of a relation's search index is a row: the API writes it 'pending', the
 * worker claims it to 'running', builds beside the live index and finalises the row.
 * Status, progress and a cancel request are all in the row, so the API answers from
 * any node.
 */
final class SearchJob extends Model
{
    /** The worker heartbeats after every bulk request, so this much silence means it is gone. */
    public const string STALE_RUNNING_INTERVAL = '10 minutes';

    private const array STATUSES = ['pending', 'running', 'succeeded', 'failed', 'cancelled'];
    private const int MAX_ERRORS_IN = 100;

    /**
     * @param bool $ownSession give this model a database session of its own. The worker
     *        needs that: the build reads the relation through a cursor, inside a
     *        transaction on the database's shared session, for as long as it runs. Job
     *        bookkeeping on that session would stay uncommitted until the build ends, so
     *        the API would see no progress, a cancel would wait on the row lock, and the
     *        outcome of a build that died with its transaction open would never be written.
     *        Call close() when done; Model::disconnect() does not know this session.
     */
    public function __construct(?Connection $connection = null, private readonly bool $ownSession = false)
    {
        parent::__construct(connection: $connection);
    }

    /**
     * Model caches one PDO per connection string. A session of its own is a cache entry
     * of its own: the extra parameter is valid libpq and only names the session.
     */
    #[Override]
    public function connectString(): string
    {
        return parent::connectString() . ($this->ownSession ? " application_name=gc2_search_jobs" : "");
    }

    /** Releases a session of its own. */
    public function close(): void
    {
        if ($this->ownSession) {
            $this->unsetPdoConnection();
        }
    }

    /**
     * Queues one job per relation, all or none.
     *
     * @param list<array{schema: string, table: string}> $relations
     * @return list<string> the uuids, in the order given
     * @throws GC2Exception 409 JOB_ACTIVE when a relation already has a pending or running job
     */
    public function queue(array $relations, ?string $username): array
    {
        return $this->withTransaction(function () use ($relations, $username) {
            $res = $this->prepare("INSERT INTO settings.search_jobs (schema_name, relation_name, username)
                                   VALUES (:schema, :relation, :username) RETURNING uuid");
            $uuids = [];
            foreach ($relations as $relation) {
                try {
                    $this->execute($res, ['schema' => $relation['schema'], 'relation' => $relation['table'], 'username' => $username]);
                } catch (PDOException $e) {
                    // search_jobs_active_idx: one pending or running job per relation
                    if ($e->getCode() === '23505') {
                        throw new GC2Exception("A build of {$relation['schema']}.{$relation['table']} is already queued or running", 409, $e, "JOB_ACTIVE");
                    }
                    throw $e;
                }
                $uuids[] = $this->fetchRow($res)['uuid'];
            }
            return $uuids;
        });
    }

    /** @return array<string, mixed>|null */
    public function get(string $uuid): ?array
    {
        $res = $this->prepare("SELECT * FROM settings.search_jobs WHERE uuid = :uuid");
        $this->execute($res, ['uuid' => $uuid]);
        return $this->fetchRow($res) ?: null;
    }

    /** @return array<int, array<string, mixed>> newest first */
    public function list(?string $status = null, ?string $schema = null, ?string $table = null): array
    {
        $where = [];
        $params = [];
        foreach (['status' => $status, 'schema_name' => $schema, 'relation_name' => $table] as $column => $value) {
            if ($value !== null) {
                $where[] = "$column = :$column";
                $params[$column] = $value;
            }
        }
        $res = $this->prepare("SELECT * FROM settings.search_jobs"
            . ($where ? " WHERE " . implode(" AND ", $where) : "")
            . " ORDER BY created DESC");
        $this->execute($res, $params);
        return $this->fetchAll($res, 'assoc');
    }

    /** Does the relation have a job that is queued or running? */
    public function hasActive(string $schema, string $table): bool
    {
        $res = $this->prepare("SELECT EXISTS (SELECT 1 FROM settings.search_jobs
                               WHERE schema_name = :s AND relation_name = :t AND status IN ('pending', 'running')) AS e");
        $this->execute($res, ['s' => $schema, 't' => $table]);
        return (bool)($this->fetchRow($res)['e'] ?? false);
    }

    /**
     * Takes the oldest pending row and marks it running. SKIP LOCKED lets several
     * nodes tick against one database without taking the same row.
     *
     * @param callable(array<string, mixed>): string $nameBuildIndex names the index the job builds into, from its row
     * @return array<string, mixed>|null
     */
    public function claimOne(string $host, callable $nameBuildIndex): ?array
    {
        return $this->withTransaction(function () use ($host, $nameBuildIndex) {
            $res = $this->prepare("SELECT * FROM settings.search_jobs WHERE status = 'pending'
                                   ORDER BY created LIMIT 1 FOR UPDATE SKIP LOCKED");
            $this->execute($res);
            $row = $this->fetchRow($res);
            if (!$row) {
                return null;
            }
            $upd = $this->prepare("UPDATE settings.search_jobs
                                      SET status = 'running', started = now(), heartbeat = now(), host = :host, build_index = :idx
                                    WHERE uuid = :uuid RETURNING *");
            $this->execute($upd, ['host' => $host, 'idx' => $nameBuildIndex($row), 'uuid' => $row['uuid']]);
            return $this->fetchRow($upd) ?: null;
        });
    }

    /**
     * Proof of life and progress from the worker.
     *
     * @return int rows updated: 1 while the row is still ours, 0 once it is no longer
     *         running (reaped as stale). The worker stops on 0 and writes no status.
     */
    public function heartbeat(string $uuid, int $indexed): int
    {
        $res = $this->prepare("UPDATE settings.search_jobs SET heartbeat = now(), indexed = :i
                                WHERE uuid = :uuid AND status = 'running'");
        $this->execute($res, ['uuid' => $uuid, 'i' => $indexed]);
        return $res->rowCount();
    }

    public function isCancelRequested(string $uuid): bool
    {
        $res = $this->prepare("SELECT cancel_requested FROM settings.search_jobs WHERE uuid = :uuid");
        $this->execute($res, ['uuid' => $uuid]);
        return ($this->fetchRow($res)['cancel_requested'] ?? null) !== null;
    }

    /**
     * 'cancelled' — the row was pending and is finished here and now.
     * 'requested' — it is running; the flag is set and its worker will act.
     * 'noop' — already finished, or unknown.
     */
    public function requestCancel(string $uuid): string
    {
        return $this->withTransaction(function () use ($uuid) {
            $res = $this->prepare("SELECT status FROM settings.search_jobs WHERE uuid = :uuid FOR UPDATE");
            $this->execute($res, ['uuid' => $uuid]);
            $status = $this->fetchRow($res)['status'] ?? null;
            if ($status === 'pending') {
                $upd = $this->prepare("UPDATE settings.search_jobs
                                          SET status = 'cancelled', cancel_requested = now(), finished = now()
                                        WHERE uuid = :uuid");
                $this->execute($upd, ['uuid' => $uuid]);
                return 'cancelled';
            }
            if ($status === 'running') {
                $upd = $this->prepare("UPDATE settings.search_jobs SET cancel_requested = now() WHERE uuid = :uuid");
                $this->execute($upd, ['uuid' => $uuid]);
                return 'requested';
            }
            return 'noop';
        });
    }

    /**
     * Finalises a row this process owns. Only a 'running' row is touched.
     *
     * @param array<int, mixed> $errorsIn documents OpenSearch rejected; the first 100 are kept
     */
    public function finish(string $uuid, string $status, ?string $error, int $indexed = 0, bool $errors = false, array $errorsIn = []): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown search job status: $status");
        }
        $res = $this->prepare("UPDATE settings.search_jobs
                                  SET status = :status, error = :error, finished = now(),
                                      indexed = GREATEST(indexed, :indexed), errors = :errors, errors_in = :errors_in
                                WHERE uuid = :uuid AND status = 'running'");
        $this->execute($res, [
            'uuid' => $uuid, 'status' => $status, 'error' => $error, 'indexed' => $indexed,
            'errors' => $errors ? 't' : 'f',
            'errors_in' => $errorsIn ? json_encode(array_slice(array_values($errorsIn), 0, self::MAX_ERRORS_IN)) : null,
        ]);
    }

    /**
     * Rows whose worker went away without finalising become 'failed' once the
     * heartbeat has been quiet past the stale window.
     *
     * @return array<int, array<string, mixed>> the reaped rows; the caller drops their build_index
     */
    public function reapStale(): array
    {
        $res = $this->prepare("UPDATE settings.search_jobs
                                  SET status = 'failed', finished = now(),
                                      error = 'stale: no heartbeat from ' || COALESCE(host, 'unknown host')
                                WHERE status = 'running'
                                  AND (heartbeat IS NULL OR heartbeat < now() - interval '" . self::STALE_RUNNING_INTERVAL . "')
                            RETURNING *");
        $this->execute($res);
        return $this->fetchAll($res, 'assoc');
    }

    /** Removes finished rows older than $keepDays. Pending and running rows are never removed. */
    public function purgeFinished(int $keepDays): int
    {
        $res = $this->prepare("DELETE FROM settings.search_jobs
                                WHERE status IN ('succeeded', 'failed', 'cancelled')
                                  AND finished < now() - make_interval(days => :days)");
        $this->execute($res, ['days' => $keepDays]);
        return $res->rowCount();
    }

    /**
     * The API shape. `index` is the name clients search, not the index being built.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row, string $database): array
    {
        $errorsIn = is_string($row['errors_in'] ?? null) ? json_decode($row['errors_in'], true) : null;
        return [
            'uuid' => $row['uuid'],
            'schema' => $row['schema_name'],
            'table' => $row['relation_name'],
            'index' => AliasSwitch::searchName($database, $row['schema_name'], $row['relation_name']),
            'status' => $row['status'],
            'stale' => $row['status'] === 'running' && self::isStale($row['heartbeat'] ?? null),
            'indexed' => (int)$row['indexed'],
            'errors' => filter_var($row['errors'], FILTER_VALIDATE_BOOLEAN),
            'errors_in' => is_array($errorsIn) ? $errorsIn : [],
            'error' => $row['error'],
            'username' => $row['username'],
            'host' => $row['host'],
            'created' => $row['created'],
            'started' => $row['started'],
            'finished' => $row['finished'],
            'heartbeat' => $row['heartbeat'],
            'cancel_requested' => $row['cancel_requested'],
            '_links' => ['self' => '/api/v4/search/jobs/' . $row['uuid']],
        ];
    }

    private static function isStale(?string $heartbeat): bool
    {
        if ($heartbeat === null) {
            return true;
        }
        return strtotime($heartbeat) < strtotime('-' . self::STALE_RUNNING_INTERVAL);
    }

    public static function currentHost(): string
    {
        return gethostname() ?: ($_SERVER['SERVER_ADDR'] ?? 'unknown');
    }
}
