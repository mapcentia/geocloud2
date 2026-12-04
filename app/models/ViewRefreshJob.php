<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\models;

use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Model;
use Override;
use PDOException;

/**
 * The queue of materialized view refreshes: settings.view_refresh_jobs
 * (docs/superpowers/specs/2026-12-04-views-api-design.md).
 *
 * A job is pending until app/scripts/view_refresh_worker.php claims it, running while
 * app/scripts/view_refresh_run.php refreshes the view, and then succeeded, failed or
 * cancelled. One job per view can be pending or running at a time.
 */
class ViewRefreshJob extends Model
{
    /** A running job without a heartbeat for this long is taken for dead and failed. */
    public const string STALE_RUNNING_INTERVAL = '10 minutes';
    /** A running job without a heartbeat for this long is shown as stale. */
    public const string STALE_FLAG_INTERVAL = '5 minutes';

    private const array STATUSES = ['pending', 'running', 'succeeded', 'failed', 'cancelled'];

    /**
     * @param bool $ownSession give this model a database session of its own. The run
     *        needs that for its bookkeeping: heartbeat and cancel must not share a
     *        session with anything that can sit in a transaction. Call close() when
     *        done; Model::disconnect() does not know this session.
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
        return parent::connectString() . ($this->ownSession ? " application_name=gc2_view_refresh_jobs" : "");
    }

    /** Releases a session of its own. */
    public function close(): void
    {
        if ($this->ownSession) {
            $this->unsetPdoConnection();
        }
    }

    /**
     * Queues one job per item, all or none.
     *
     * @param list<array{schema: string, view: string, concurrently?: bool}> $items
     * @return list<array<string, mixed>> the new rows, in the order given
     * @throws GC2Exception 409 JOB_ACTIVE when a view already has a pending or running job
     */
    public function queue(array $items, ?string $username): array
    {
        return $this->withTransaction(function () use ($items, $username) {
            $res = $this->prepare("INSERT INTO settings.view_refresh_jobs (schema_name, relation_name, concurrent, username)
                                   VALUES (:schema, :relation, :concurrent, :username) RETURNING *");
            $rows = [];
            foreach ($items as $item) {
                try {
                    $this->execute($res, [
                        'schema' => $item['schema'], 'relation' => $item['view'],
                        'concurrent' => !empty($item['concurrently']) ? 't' : 'f', 'username' => $username,
                    ]);
                } catch (PDOException $e) {
                    // view_refresh_jobs_active_idx: one pending or running job per view
                    if ($e->getCode() === '23505') {
                        throw new GC2Exception("A refresh of {$item['schema']}.{$item['view']} is already queued or running", 409, $e, "JOB_ACTIVE");
                    }
                    throw $e;
                }
                $rows[] = $this->fetchRow($res);
            }
            return $rows;
        });
    }

    /** @return array<string, mixed>|null */
    public function get(string $uuid): ?array
    {
        $res = $this->prepare("SELECT * FROM settings.view_refresh_jobs WHERE uuid = :uuid");
        $this->execute($res, ['uuid' => $uuid]);
        return $this->fetchRow($res) ?: null;
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(?string $status = null, ?string $schema = null, ?string $view = null): array
    {
        $where = [];
        $params = [];
        foreach (['status' => $status, 'schema_name' => $schema, 'relation_name' => $view] as $column => $value) {
            if ($value !== null) {
                $where[] = "$column = :$column";
                $params[$column] = $value;
            }
        }
        $res = $this->prepare("SELECT * FROM settings.view_refresh_jobs"
            . ($where ? " WHERE " . implode(" AND ", $where) : "")
            . " ORDER BY created DESC");
        $this->execute($res, $params);
        return $this->fetchAll($res, 'assoc');
    }

    /**
     * Takes the oldest pending job and marks it running on $host. A row another
     * session is claiming is skipped, not waited for.
     *
     * @return array<string, mixed>|null
     */
    public function claimOne(string $host): ?array
    {
        return $this->withTransaction(function () use ($host) {
            $res = $this->prepare("SELECT uuid FROM settings.view_refresh_jobs WHERE status = 'pending'
                                   ORDER BY created LIMIT 1 FOR UPDATE SKIP LOCKED");
            $this->execute($res);
            $row = $this->fetchRow($res);
            if (!$row) {
                return null;
            }
            $upd = $this->prepare("UPDATE settings.view_refresh_jobs
                                      SET status = 'running', started = now(), heartbeat = now(), host = :host
                                    WHERE uuid = :uuid RETURNING *");
            $this->execute($upd, ['host' => $host, 'uuid' => $row['uuid']]);
            return $this->fetchRow($upd) ?: null;
        });
    }

    /** @return int rows touched: 0 means the job is no longer running (reaped, finished) */
    public function heartbeat(string $uuid): int
    {
        $res = $this->prepare("UPDATE settings.view_refresh_jobs SET heartbeat = now() WHERE uuid = :uuid AND status = 'running'");
        $this->execute($res, ['uuid' => $uuid]);
        return $res->rowCount();
    }

    public function isCancelRequested(string $uuid): bool
    {
        $res = $this->prepare("SELECT cancel_requested FROM settings.view_refresh_jobs WHERE uuid = :uuid");
        $this->execute($res, ['uuid' => $uuid]);
        return ($this->fetchRow($res)['cancel_requested'] ?? null) !== null;
    }

    /**
     * @return string 'cancelled' (it was pending and is now cancelled), 'requested' (it is
     *         running; the run stops it) or 'noop' (it had finished)
     */
    public function requestCancel(string $uuid): string
    {
        return $this->withTransaction(function () use ($uuid) {
            $res = $this->prepare("SELECT status FROM settings.view_refresh_jobs WHERE uuid = :uuid FOR UPDATE");
            $this->execute($res, ['uuid' => $uuid]);
            $status = $this->fetchRow($res)['status'] ?? null;
            if ($status === 'pending') {
                $upd = $this->prepare("UPDATE settings.view_refresh_jobs
                                          SET status = 'cancelled', cancel_requested = now(), finished = now()
                                        WHERE uuid = :uuid");
                $this->execute($upd, ['uuid' => $uuid]);
                return 'cancelled';
            }
            if ($status === 'running') {
                $upd = $this->prepare("UPDATE settings.view_refresh_jobs SET cancel_requested = now() WHERE uuid = :uuid");
                $this->execute($upd, ['uuid' => $uuid]);
                return 'requested';
            }
            return 'noop';
        });
    }

    /** Ends a running job. A job that is not running is left as it is. */
    public function finish(string $uuid, string $status, ?string $error): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown view refresh job status: $status");
        }
        $res = $this->prepare("UPDATE settings.view_refresh_jobs
                                  SET status = :status, error = :error, finished = now()
                                WHERE uuid = :uuid AND status = 'running'");
        $this->execute($res, ['uuid' => $uuid, 'status' => $status, 'error' => $error]);
    }

    /** The refreshes this node is running, by the job table (not by process lists). */
    public function countRunningOnHost(string $host): int
    {
        $res = $this->prepare("SELECT count(*) FROM settings.view_refresh_jobs WHERE status = 'running' AND host = :host");
        $this->execute($res, ['host' => $host]);
        return (int)$res->fetchColumn();
    }

    public function hasPending(): bool
    {
        $res = $this->prepare("SELECT EXISTS (SELECT 1 FROM settings.view_refresh_jobs WHERE status = 'pending')");
        $this->execute($res);
        return (bool)$res->fetchColumn();
    }

    /**
     * Running jobs whose run has gone quiet. The caller cancels what is left of each
     * (ViewRefreshWorker::cancelOrphan) and then calls failStale().
     *
     * @return list<array<string, mixed>>
     */
    public function staleRunning(): array
    {
        $res = $this->prepare("SELECT * FROM settings.view_refresh_jobs
                                WHERE status = 'running'
                                  AND (heartbeat IS NULL OR heartbeat < now() - interval '" . self::STALE_RUNNING_INTERVAL . "')");
        $this->execute($res);
        return $this->fetchAll($res, 'assoc');
    }

    public function failStale(string $uuid): void
    {
        $res = $this->prepare("UPDATE settings.view_refresh_jobs
                                  SET status = 'failed', finished = now(),
                                      error = 'stale: no heartbeat from ' || COALESCE(host, 'unknown host')
                                WHERE uuid = :uuid AND status = 'running'");
        $this->execute($res, ['uuid' => $uuid]);
    }

    public function purgeFinished(int $keepDays): int
    {
        $res = $this->prepare("DELETE FROM settings.view_refresh_jobs
                                WHERE status IN ('succeeded', 'failed', 'cancelled')
                                  AND finished < now() - make_interval(days => :days)");
        $this->execute($res, ['days' => $keepDays]);
        return $res->rowCount();
    }

    /**
     * Shapes a row for output.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'uuid' => $row['uuid'],
            'schema' => $row['schema_name'],
            'view' => $row['relation_name'],
            'concurrently' => filter_var($row['concurrent'], FILTER_VALIDATE_BOOLEAN),
            'status' => $row['status'],
            'stale' => $row['status'] === 'running' && self::isStale($row['heartbeat'] ?? null),
            'error' => $row['error'],
            'username' => $row['username'],
            'host' => $row['host'],
            'created' => $row['created'],
            'started' => $row['started'],
            'finished' => $row['finished'],
            'heartbeat' => $row['heartbeat'],
            'cancel_requested' => $row['cancel_requested'],
            '_links' => [
                'self' => '/api/v4/views/refreshes/' . $row['uuid'],
                'view' => '/api/v4/schemas/' . $row['schema_name'] . '/views/' . $row['relation_name'],
            ],
        ];
    }

    private static function isStale(?string $heartbeat): bool
    {
        return $heartbeat === null || strtotime($heartbeat) < strtotime('-' . self::STALE_FLAG_INTERVAL);
    }

    public static function currentHost(): string
    {
        return gethostname() ?: ($_SERVER['SERVER_ADDR'] ?? 'unknown');
    }
}
