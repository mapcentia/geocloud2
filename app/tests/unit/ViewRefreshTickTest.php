<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\Connection;
use app\inc\ViewRefreshWorker;
use app\models\ViewRefreshJob;
use Codeception\Test\Unit;

/**
 * The cron tick (app/scripts/view_refresh_worker.php) and the run it spawns
 * (app/scripts/view_refresh_run.php), as processes, against mydb. Fixtures as in
 * ViewRefreshWorkerTest: materialized views named vrj_test_* in mydb.public.
 */
class ViewRefreshTickTest extends Unit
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
        if ((int)$this->other->query("SELECT count(*) FROM settings.view_refresh_jobs WHERE status IN ('pending', 'running')")->fetchColumn() > 0) {
            $this->markTestSkipped('mydb has refresh jobs of its own in the queue; a tick here would run them');
        }
    }

    protected function _after(): void
    {
        foreach ($this->uuids as $uuid) {
            $this->other->exec("SELECT pg_cancel_backend(pid) FROM pg_stat_activity WHERE application_name = 'gc2_view_refresh_$uuid'");
            $this->other->exec("DELETE FROM settings.view_refresh_jobs WHERE uuid = '$uuid'");
        }
        foreach ($this->views as $view) {
            $this->other->exec("DROP MATERIALIZED VIEW IF EXISTS public.\"$view\"");
        }
    }

    private function slowView(int $rows, float $seconds): string
    {
        $view = $this->views[] = 'vrj_test_' . uniqid();
        $this->other->exec("CREATE MATERIALIZED VIEW public.\"$view\" AS SELECT g, pg_sleep($seconds)::text AS s FROM generate_series(1, $rows) g WITH NO DATA");
        return $view;
    }

    private function queue(string $view): string
    {
        return $this->uuids[] = $this->jobs->queue([['schema' => 'public', 'view' => $view]], 'tester')[0]['uuid'];
    }

    private function row(string $uuid): array
    {
        return $this->other->query("SELECT * FROM settings.view_refresh_jobs WHERE uuid = '$uuid'")->fetch(PDO::FETCH_ASSOC);
    }

    private function populated(string $view): bool
    {
        return (bool)$this->other->query("SELECT ispopulated FROM pg_matviews WHERE schemaname = 'public' AND matviewname = '$view'")->fetchColumn();
    }

    private function script(string $name): string
    {
        return escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . "/scripts/$name");
    }

    private function tick(): string
    {
        exec($this->script('view_refresh_worker.php') . ' mydb 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        return implode("\n", $out);
    }

    /** Polls until the job's status is one of $statuses, at most $seconds. */
    private function waitFor(string $uuid, array $statuses, int $seconds): array
    {
        for ($i = 0; $i < $seconds * 5; $i++) {
            $row = $this->row($uuid);
            if (in_array($row['status'], $statuses, true)) {
                return $row;
            }
            usleep(200000);
        }
        return $this->row($uuid);
    }

    public function testTickRunsAPendingJobToSucceeded(): void
    {
        $view = $this->slowView(1, 0);
        $uuid = $this->queue($view);

        $out = $this->tick();

        $this->assertStringContainsString('spawned=1', $out);
        $this->assertSame('succeeded', $this->waitFor($uuid, ['succeeded', 'failed', 'cancelled'], 20)['status']);
        $this->assertTrue($this->populated($view));
    }

    public function testTickDoesNotExceedMaxConcurrent(): void
    {
        $live = $this->queue($this->slowView(1, 0));
        $this->other->exec("UPDATE settings.view_refresh_jobs SET status = 'running', started = now(), heartbeat = now(), host = " . $this->other->quote(ViewRefreshJob::currentHost()) . " WHERE uuid = '$live'");
        $waiting = $this->queue($this->slowView(1, 0));

        $out = $this->tick();

        $this->assertStringContainsString('running=1', $out);
        $this->assertStringContainsString('spawned=0', $out);
        $this->assertSame('pending', $this->row($waiting)['status']);
    }

    public function testTickReapsAStaleRun(): void
    {
        $uuid = $this->queue($this->slowView(1, 0));
        $this->other->exec("UPDATE settings.view_refresh_jobs SET status = 'running', started = now(), heartbeat = now() - interval '11 minutes', host = 'gone-host' WHERE uuid = '$uuid'");

        $out = $this->tick();

        $this->assertStringContainsString('reaped=1', $out);
        $row = $this->row($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('stale: no heartbeat', $row['error']);
    }

    public function testRunScriptStoppedBySigintFailsTheJob(): void
    {
        $view = $this->slowView(30, 1);
        $uuid = $this->queue($view);
        $this->other->exec("UPDATE settings.view_refresh_jobs SET status = 'running', started = now(), heartbeat = now(), host = 'test-host' WHERE uuid = '$uuid'");
        $out = [];
        exec($this->script('view_refresh_run.php') . ' --database=mydb --uuid=' . $uuid . ' > /dev/null 2>&1 & echo $!', $out);
        $pid = (int)end($out);
        $name = ViewRefreshWorker::applicationName($uuid);
        $active = fn() => (int)$this->other->query("SELECT count(*) FROM pg_stat_activity WHERE application_name = '$name' AND state = 'active'")->fetchColumn();
        for ($i = 0; $i < 50 && $active() === 0; $i++) {
            usleep(100000);
        }
        $this->assertSame(1, $active(), 'the refresh is running');

        posix_kill($pid, SIGINT);

        $row = $this->waitFor($uuid, ['failed', 'succeeded', 'cancelled'], 10);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('worker stopped', $row['error']);
        $this->assertFalse($this->populated($view));
        for ($i = 0; $i < 50 && $active() > 0; $i++) {
            usleep(100000);
        }
        $this->assertSame(0, $active(), 'the query was stopped with the run');
    }

    public function testRunScriptRefusesBadArguments(): void
    {
        $uuid = $this->queue($this->slowView(1, 0));
        foreach (['--database=mydb', '--database=mydb --uuid=not-a-uuid', "--uuid=$uuid", "--database='my;db' --uuid=$uuid"] as $args) {
            exec($this->script('view_refresh_run.php') . " $args 2>&1", $out, $code);
            $this->assertSame(2, $code, $args);
        }
        $this->assertSame('pending', $this->row($uuid)['status']);
    }

    public function testRunScriptExitsZeroOnAJobThatIsNotRunning(): void
    {
        $uuid = $this->queue($this->slowView(1, 0));
        exec($this->script('view_refresh_run.php') . " --database=mydb --uuid=$uuid 2>&1", $out, $code);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('skipped', implode("\n", $out));
        $this->assertSame('pending', $this->row($uuid)['status']);
    }
}
