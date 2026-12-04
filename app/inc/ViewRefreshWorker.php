<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\inc;

use app\models\ViewRefreshJob;
use PgSql\Connection as PgConnection;
use Throwable;

/**
 * Runs one refresh job of a materialized view to its end
 * (docs/superpowers/specs/2026-12-04-views-api-design.md, §3).
 *
 * REFRESH MATERIALIZED VIEW is one statement that blocks until it is done, which may be
 * hours. It is therefore sent asynchronously on a connection of its own, and while
 * PostgreSQL works this process keeps the job's heartbeat moving and listens for a
 * cancel, on the job model's session. The refresh connection carries the job's uuid as
 * application_name, so a run that died without stopping its query can be found and
 * cancelled by the reaper: PostgreSQL does not notice a dead client while it works.
 */
class ViewRefreshWorker
{
    private readonly ViewRefreshJob $jobs;
    private readonly bool $ownsJobs;
    /** The connection whose query is in flight, and its job */
    private ?PgConnection $pg = null;
    private ?string $current = null;
    private bool $cancelSent = false;
    /** The fallback cancel threw the results away: the outcome is not known */
    private bool $resultsDropped = false;

    public function __construct(private readonly Connection $connection, ?ViewRefreshJob $jobs = null, private readonly int $heartbeatSeconds = 10)
    {
        $this->ownsJobs = $jobs === null;
        $this->jobs = $jobs ?? new ViewRefreshJob($connection, ownSession: true);
    }

    public static function applicationName(string $uuid): string
    {
        return 'gc2_view_refresh_' . $uuid;
    }

    /**
     * Runs an already claimed job to its end.
     *
     * @return string the final status: succeeded, failed or cancelled; 'skipped' when
     *         the job is not running (not claimed, finished, unknown)
     */
    public function run(string $uuid): string
    {
        $job = $this->jobs->get($uuid);
        if (!$job || $job['status'] !== 'running') {
            return 'skipped';
        }
        $pg = @pg_connect(Model::connectStringFor($this->connection) . " application_name=" . self::applicationName($uuid), PGSQL_CONNECT_FORCE_NEW);
        if ($pg === false) {
            $this->jobs->finish($uuid, 'failed', 'Could not connect to the database');
            return 'failed';
        }
        $this->pg = $pg;
        $this->current = $uuid;
        $this->cancelSent = false;
        $this->resultsDropped = false;
        $lost = false;
        $cancel = false;
        try {
            // One query string is one implicit transaction: the timeout is lifted for the
            // refresh only, and nothing is left set on a pooled connection.
            $sql = 'SET LOCAL statement_timeout = 0; REFRESH MATERIALIZED VIEW '
                . (filter_var($job['concurrent'], FILTER_VALIDATE_BOOLEAN) ? 'CONCURRENTLY ' : '')
                . self::quote($job['schema_name']) . '.' . self::quote($job['relation_name']);
            if (!pg_send_query($pg, $sql)) {
                $this->jobs->finish($uuid, 'failed', pg_last_error($pg) ?: 'Could not send the refresh');
                return 'failed';
            }
            $socket = pg_socket($pg);
            $beat = time();
            $state = null;
            $message = null;
            while (true) {
                $read = [$socket];
                $write = $except = null;
                // An interrupted wait (a signal) answers false: the same as no data
                @stream_select($read, $write, $except, 1);
                if (!pg_consume_input($pg)) {
                    break;
                }
                // The query string holds two statements, so two results, and the first
                // (the SET) arrives early when PostgreSQL has a notice to send. The run
                // is over when there are no more results, not when one is ready.
                while (!pg_connection_busy($pg)) {
                    $result = pg_get_result($pg);
                    if ($result === false) {
                        break 2;
                    }
                    $code = pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
                    if ($state === null && $code) {
                        $state = $code;
                        $message = pg_result_error_field($result, PGSQL_DIAG_MESSAGE_PRIMARY) ?: pg_result_error($result);
                    }
                }
                if (time() - $beat >= $this->heartbeatSeconds) {
                    $beat = time();
                    // The row is no longer running: reaped, or finished by someone else.
                    // Either way the refresh is not this run's to carry on with.
                    $lost = $lost || $this->jobs->heartbeat($uuid) === 0;
                    $cancel = $cancel || $this->jobs->isCancelRequested($uuid);
                    if ($lost || $cancel) {
                        $this->cancelQuery();
                    }
                }
            }
            if ($state === null && pg_connection_status($pg) !== PGSQL_CONNECTION_OK) {
                $state = '08006';
                $message = 'The connection to the database was lost during the refresh';
            }
            if ($state === null && $this->resultsDropped) {
                $state = '57014';
                $message = 'The refresh was stopped';
            }
            if ($lost) {
                return 'failed';
            }
            $status = match (true) {
                $state === null => 'succeeded',
                $state === '57014' && $cancel => 'cancelled',
                default => 'failed',
            };
            // finish() only ends a running row, so what abandonCurrent() wrote stands
            $this->jobs->finish($uuid, $status, $status === 'failed' ? $message : null);
            return $this->jobs->get($uuid)['status'] ?? $status;
        } finally {
            // Closing a connection does not stop its query
            if (pg_connection_status($pg) === PGSQL_CONNECTION_OK && pg_connection_busy($pg)) {
                $this->cancelQuery();
            }
            $this->pg = null;
            $this->current = null;
            @pg_close($pg);
        }
    }

    /**
     * For signal and shutdown handlers: stops the query in flight and ends the job as
     * failed with the reason. Nothing in hand is not an error.
     */
    public function abandonCurrent(string $reason): void
    {
        if ($this->current === null) {
            return;
        }
        $this->cancelQuery();
        try {
            $this->jobs->finish($this->current, 'failed', $reason);
        } catch (Throwable $e) {
            error_log("view refresh: could not record '$reason' for $this->current: " . $e->getMessage());
        }
    }

    /**
     * Fails every running job whose run has gone quiet, after stopping what is left of
     * it in PostgreSQL. Without that, a refresh whose run was killed would carry on and
     * replace the view behind a job that says it failed.
     *
     * @return int jobs failed
     */
    public function reap(): int
    {
        $stale = $this->jobs->staleRunning();
        foreach ($stale as $row) {
            $this->cancelOrphan($row['uuid']);
            $this->jobs->failStale($row['uuid']);
        }
        return count($stale);
    }

    /** @return int backends signalled */
    public function cancelOrphan(string $uuid): int
    {
        $res = $this->jobs->prepare("SELECT pg_cancel_backend(pid) FROM pg_stat_activity
                                      WHERE datname = current_database() AND application_name = :name AND pid <> pg_backend_pid()");
        $this->jobs->execute($res, ['name' => self::applicationName($uuid)]);
        return count($res->fetchAll());
    }

    public function close(): void
    {
        if ($this->ownsJobs) {
            $this->jobs->close();
        }
    }

    /**
     * Asks PostgreSQL to stop the query in flight, once. Through the job session, and by
     * the refresh connection's name as the reaper does: pg_cancel_query() also reads and
     * throws away the results, and with them whether the refresh was stopped or had just
     * finished; and the backend pid the client knows is not the server's behind a pooler.
     */
    private function cancelQuery(): void
    {
        if ($this->pg === null || $this->current === null || $this->cancelSent) {
            return;
        }
        $this->cancelSent = true;
        try {
            $this->cancelOrphan($this->current);
        } catch (Throwable) {
            $this->resultsDropped = true;
            @pg_cancel_query($this->pg);
        }
    }

    private static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
