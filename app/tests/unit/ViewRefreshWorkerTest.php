<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\Connection;
use app\inc\Model;
use app\inc\ViewRefreshWorker;
use app\models\ViewRefreshJob;
use Codeception\Test\Unit;

/**
 * One run of a refresh job (app/inc/ViewRefreshWorker.php) against real PostgreSQL:
 * the REFRESH is one blocking statement, and the run must still heartbeat, hear a
 * cancel and be stoppable while it waits. Materialized views named vrj_test_* in
 * mydb.public, made slow with pg_sleep(), are created and dropped here.
 */
class ViewRefreshWorkerTest extends Unit
{
    private Connection $connection;
    private ViewRefreshJob $jobs;
    private PDO $other;
    /** @var list<string> */
    private array $views = [];
    /** @var list<string> */
    private array $uuids = [];

    protected function _before(): void
    {
        $this->connection = new Connection(database: 'mydb');
        $this->jobs = new ViewRefreshJob(connection: $this->connection);
        $c = $this->connection;
        $this->other = new PDO("pgsql:dbname=$c->database;host=$c->host;port=$c->port", $c->user, $c->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    protected function _after(): void
    {
        foreach ($this->uuids as $uuid) {
            $this->other->exec("SELECT pg_cancel_backend(pid) FROM pg_stat_activity WHERE application_name = '" . ViewRefreshWorker::applicationName($uuid) . "'");
            $this->other->exec("DELETE FROM settings.view_refresh_jobs WHERE uuid = '$uuid'");
        }
        foreach ($this->views as $view) {
            $this->other->exec("DROP MATERIALIZED VIEW IF EXISTS public." . $this->q($view));
        }
    }

    private function q(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /** A materialized view without data whose refresh takes $rows × $seconds. */
    private function slowView(int $rows, float $seconds, string $suffix = ''): string
    {
        $view = $this->views[] = 'vrj_test_' . uniqid() . $suffix;
        $this->other->exec("CREATE MATERIALIZED VIEW public." . $this->q($view) . " AS SELECT g, pg_sleep($seconds)::text AS s FROM generate_series(1, $rows) g WITH NO DATA");
        return $view;
    }

    /** A job for the view, already claimed (running), as the tick hands it to a run. */
    private function runningJob(string $view, bool $concurrently = false, bool $claim = true): string
    {
        $uuid = $this->uuids[] = $this->jobs->queue([['schema' => 'public', 'view' => $view, 'concurrently' => $concurrently]], 'tester')[0]['uuid'];
        if ($claim) {
            $this->other->exec("UPDATE settings.view_refresh_jobs SET status = 'running', started = now(), heartbeat = now(), host = 'test-host' WHERE uuid = '$uuid'");
        }
        return $uuid;
    }

    private function row(string $uuid): array
    {
        return $this->other->query("SELECT *, extract(epoch from now() - heartbeat) AS quiet FROM settings.view_refresh_jobs WHERE uuid = '$uuid'")->fetch(PDO::FETCH_ASSOC);
    }

    private function populated(string $view): bool
    {
        return (bool)$this->other->query("SELECT ispopulated FROM pg_matviews WHERE schemaname = 'public' AND matviewname = " . $this->other->quote($view))->fetchColumn();
    }

    /** Runs SQL against mydb from another process, $after seconds from now. */
    private function later(int $after, string $sql): void
    {
        $c = $this->connection;
        $php = 'sleep(' . $after . '); (new PDO(getenv("VRJ_DSN"), getenv("VRJ_USER"), getenv("VRJ_PW")))->exec(getenv("VRJ_SQL"));';
        putenv("VRJ_DSN=pgsql:dbname=$c->database;host=$c->host;port=$c->port");
        putenv("VRJ_USER=$c->user");
        putenv("VRJ_PW=$c->password");
        putenv("VRJ_SQL=$sql");
        exec('php -r ' . escapeshellarg($php) . ' > /dev/null 2>&1 &');
    }

    private function worker(int $heartbeatSeconds = 1): ViewRefreshWorker
    {
        return new ViewRefreshWorker($this->connection, heartbeatSeconds: $heartbeatSeconds);
    }

    public function testARefreshPopulatesTheViewAndSucceeds(): void
    {
        $view = $this->slowView(1, 0);
        $uuid = $this->runningJob($view);
        $this->assertFalse($this->populated($view));

        $this->assertSame('succeeded', $this->worker()->run($uuid));

        $row = $this->row($uuid);
        $this->assertSame('succeeded', $row['status']);
        $this->assertNotNull($row['finished']);
        $this->assertNull($row['error']);
        $this->assertTrue($this->populated($view));
    }

    public function testHeartbeatMovesWhileTheRefreshRuns(): void
    {
        $view = $this->slowView(3, 1);
        $uuid = $this->runningJob($view);
        $this->other->exec("UPDATE settings.view_refresh_jobs SET heartbeat = now() - interval '1 hour' WHERE uuid = '$uuid'");

        $this->assertSame('succeeded', $this->worker()->run($uuid));

        $this->assertLessThan(10, (float)$this->row($uuid)['quiet'], 'the heartbeat was written during the refresh');
    }

    public function testACancelFromAnotherSessionStopsTheRefresh(): void
    {
        $view = $this->slowView(30, 1);
        $uuid = $this->runningJob($view);
        $this->later(2, "UPDATE settings.view_refresh_jobs SET cancel_requested = now() WHERE uuid = '$uuid'");

        $start = microtime(true);
        $status = $this->worker()->run($uuid);

        $this->assertSame('cancelled', $status);
        $this->assertLessThan(15, microtime(true) - $start, 'the refresh was stopped, not waited for');
        $this->assertSame('cancelled', $this->row($uuid)['status']);
        $this->assertFalse($this->populated($view), 'a cancelled refresh leaves the view as it was');
    }

    /**
     * PostgreSQL sends a notice as it is raised, and with it the result of the SET that
     * precedes the REFRESH. The run must keep waiting, heartbeating and listening: it
     * is not over until the last result is in.
     */
    public function testANoticeDuringTheRefreshDoesNotEndTheWait(): void
    {
        $view = $this->views[] = 'vrj_test_' . uniqid();
        // ST_IsValid() raises a NOTICE for a self-intersecting polygon
        $this->other->exec("CREATE MATERIALIZED VIEW public.\"$view\" AS SELECT g, ST_IsValid('POLYGON((0 0,1 1,1 0,0 1,0 0))'::geometry) AS v, pg_sleep(1)::text AS s FROM generate_series(1, 30) g WITH NO DATA");
        $uuid = $this->runningJob($view);
        $this->later(2, "UPDATE settings.view_refresh_jobs SET cancel_requested = now() WHERE uuid = '$uuid'");

        $start = microtime(true);
        $status = $this->worker()->run($uuid);

        $this->assertSame('cancelled', $status);
        $this->assertLessThan(15, microtime(true) - $start, 'the cancel was heard while the refresh ran');
        $this->assertFalse($this->populated($view));
    }

    public function testAnUnpopulatedViewCannotBeRefreshedConcurrently(): void
    {
        $view = $this->slowView(1, 0);
        $uuid = $this->runningJob($view, concurrently: true);

        $this->assertSame('failed', $this->worker()->run($uuid));

        $row = $this->row($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('CONCURRENTLY', $row['error']);
    }

    public function testADroppedViewFailsWithTheReason(): void
    {
        $view = $this->slowView(1, 0);
        $uuid = $this->runningJob($view);
        $this->other->exec("DROP MATERIALIZED VIEW public." . $this->q($view));

        $this->assertSame('failed', $this->worker()->run($uuid));

        $this->assertStringContainsString('does not exist', $this->row($uuid)['error']);
    }

    public function testANameThatNeedsQuotingIsRefreshed(): void
    {
        $view = $this->slowView(1, 0, '_Æ"x');
        $uuid = $this->runningJob($view);

        $this->assertSame('succeeded', $this->worker()->run($uuid));
    }

    public function testRunSkipsAJobThatIsNotRunning(): void
    {
        $view = $this->slowView(1, 0);
        $uuid = $this->runningJob($view, claim: false);

        $this->assertSame('skipped', $this->worker()->run($uuid));

        $this->assertSame('pending', $this->row($uuid)['status']);
        $this->assertFalse($this->populated($view));
        $this->assertSame('skipped', $this->worker()->run('00000000-0000-0000-0000-000000000000'));
    }

    /** The reaper took the job (or someone finished it): the run must not carry on refreshing. */
    public function testALostJobCancelsItsQuery(): void
    {
        $view = $this->slowView(30, 1);
        $uuid = $this->runningJob($view);
        $this->later(2, "UPDATE settings.view_refresh_jobs SET status = 'failed', error = 'stale: no heartbeat', finished = now() WHERE uuid = '$uuid'");

        $start = microtime(true);
        $status = $this->worker()->run($uuid);

        $this->assertNotSame('succeeded', $status);
        $this->assertLessThan(15, microtime(true) - $start);
        $this->assertFalse($this->populated($view));
        $this->assertSame('stale: no heartbeat', $this->row($uuid)['error'], 'the row is not this run\'s to rewrite');
    }

    /** What a signal handler does: stop the query in flight and say why. */
    public function testAbandonCurrentStopsTheQueryInFlight(): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->markTestSkipped('needs pcntl');
        }
        $view = $this->slowView(30, 1);
        $uuid = $this->runningJob($view);
        $worker = $this->worker();
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, fn() => $worker->abandonCurrent('worker stopped'));
        pcntl_alarm(2);

        $start = microtime(true);
        $status = $worker->run($uuid);
        pcntl_signal(SIGALRM, SIG_DFL);

        $this->assertSame('failed', $status);
        $this->assertLessThan(15, microtime(true) - $start);
        $row = $this->row($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('worker stopped', $row['error']);
        $this->assertFalse($this->populated($view));
        $worker->abandonCurrent('again');   // nothing in hand: no error, no change
        $this->assertSame('worker stopped', $this->row($uuid)['error']);
    }

    /**
     * A run killed without a signal leaves its backend refreshing: PostgreSQL does not
     * notice a dead client. The reaper must stop it before it calls the job failed, or
     * the view would be replaced behind a job that says it failed.
     */
    public function testReaperCancelsTheOrphanedBackend(): void
    {
        $view = $this->slowView(1, 0);
        $uuid = $this->runningJob($view);
        $name = ViewRefreshWorker::applicationName($uuid);
        // The orphan: a backend under the run's name, busy, with nobody heartbeating
        $php = '$c = pg_connect(getenv("VRJ_PG")); pg_query($c, "SELECT pg_sleep(60)");';
        putenv('VRJ_PG=' . Model::connectStringFor($this->connection) . " application_name=$name");
        exec('php -r ' . escapeshellarg($php) . ' > /dev/null 2>&1 &');
        $active = fn() => (int)$this->other->query("SELECT count(*) FROM pg_stat_activity WHERE application_name = '$name' AND state = 'active'")->fetchColumn();
        for ($i = 0; $i < 50 && $active() === 0; $i++) {
            usleep(100000);
        }
        $this->assertSame(1, $active(), 'the orphan is running');
        $this->other->exec("UPDATE settings.view_refresh_jobs SET heartbeat = now() - interval '11 minutes' WHERE uuid = '$uuid'");

        $this->assertGreaterThanOrEqual(1, $this->worker()->reap());

        $row = $this->row($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('stale: no heartbeat', $row['error']);
        for ($i = 0; $i < 50 && $active() > 0; $i++) {
            usleep(100000);
        }
        $this->assertSame(0, $active(), 'the orphaned query was cancelled');
    }

    public function testReapLeavesALiveRunAlone(): void
    {
        $view = $this->slowView(1, 0);
        $uuid = $this->runningJob($view);
        $this->worker()->reap();
        $this->assertSame('running', $this->row($uuid)['status']);
    }
}
