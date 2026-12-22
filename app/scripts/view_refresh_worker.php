<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 * Cron tick for materialized view refreshes: reap what died, claim what waits, spawn
 * one view_refresh_run.php per job, return
 * (docs/superpowers/specs/2026-12-04-views-api-design.md, §3).
 *
 * It spawns rather than runs, as seed_worker.php does and for the same reason: a
 * refresh can last hours while a tick runs under flock -n and must let the next one
 * in. The cron line must be `flock -n -o <lockfile> php -f view_refresh_worker.php`:
 * without -o the spawned run inherits the lock's file descriptor and holds the lock
 * for as long as it refreshes, and every later tick is turned away.
 *
 * Capacity is per node and comes from the job table (running rows of this host), in
 * two passes so that the order databases are visited in does not matter: pass 1 reaps,
 * counts and notes where work waits in every database; pass 2 claims against the
 * node-wide count.
 *
 * Usage: php view_refresh_worker.php [database[,database...]]
 */

use app\conf\App;
use app\inc\Connection;
use app\inc\Model;
use app\inc\ViewRefreshWorker;
use app\models\Database;
use app\models\ViewRefreshJob;

include_once(__DIR__ . "/../conf/App.php");
include_once(__DIR__ . "/../vendor/autoload.php");
new App();

$only = null;
if (isset($argv[1])) {
    $only = array_values(array_filter(array_map('trim', explode(',', $argv[1])), fn($v) => $v !== ''));
    foreach ($only as $db) {
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $db)) {
            fwrite(STDERR, "The database argument may hold letters, digits, _ and - only\n");
            exit(2);
        }
    }
}

$maxConcurrent = (int)(App::$param['viewRefresher']['maxConcurrent'] ?? 1);
$maxHours = App::$param['viewRefresher']['maxHours'] ?? 12;
$keepDays = (int)(App::$param['viewRefresher']['keepDays'] ?? 30);
// Whole seconds: 0.5 hours as "0h" would be no timeout at all
$timeoutSeconds = max(1, (int)round($maxHours * 3600));
$runner = App::$param['path'] . 'app/scripts/view_refresh_run.php';
$host = ViewRefreshJob::currentHost();
// The run's own lines go where the container's log is read, when that is there
$log = is_writable('/proc/1/fd/1') ? '/proc/1/fd/1' : '/dev/null';

$skip = ['rdsadmin', 'template1', 'template0', 'postgres', 'postgis_template', 'template_geocloud', 'mapcentia', 'gc2scheduler'];
$databases = $only ?: new Database()->listAllDbs()['data'];

$reaped = 0;
$running = 0;
$spawned = 0;

// Pass 1: every database once
$pendingDatabases = [];
foreach ($databases as $database) {
    if (!$only && in_array($database, $skip, true)) {
        continue;
    }
    $connection = new Connection(database: $database);
    if (!Database::isGc2($connection)) {
        // No settings schema: not a GC2 database, so there is nothing to do and no
        // reason to fail a query against it on every run.
        Model::disconnect($connection);
        continue;
    }
    try {
        $jobs = new ViewRefreshJob(connection: $connection);
        $n = new ViewRefreshWorker($connection, $jobs)->reap();
        if ($n > 0) {
            echo "$database: reaped $n stale refresh run(s)\n";
            $reaped += $n;
        }
        // After the reap: a row just failed does not hold a slot
        $running += $jobs->countRunningOnHost($host);
        if ($jobs->hasPending()) {
            $pendingDatabases[] = $database;
        }
        $jobs->purgeFinished($keepDays);
    } catch (Throwable) {
        // A database without settings.view_refresh_jobs, or a passing error: the next
        // tick tries again.
    } finally {
        Model::disconnect($connection);
    }
}

// Pass 2: claim where work waits, against the node-wide count
$live = $running;
foreach ($pendingDatabases as $database) {
    if ($live >= $maxConcurrent) {
        break;
    }
    $connection = new Connection(database: $database);
    try {
        $jobs = new ViewRefreshJob(connection: $connection);
        while ($live < $maxConcurrent) {
            $row = $jobs->claimOne($host);
            if ($row === null) {
                break;
            }
            // setsid: a signal to the tick's process group must not reach the run
            $cmd = '/usr/bin/setsid /usr/bin/nohup /usr/bin/timeout -s SIGINT -k 60 ' . $timeoutSeconds . 's '
                . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner)
                . ' --database=' . escapeshellarg($database)
                . ' --uuid=' . escapeshellarg($row['uuid']);
            $out = [];
            exec($cmd . ' < /dev/null > ' . $log . ' 2>&1 & echo $!', $out);
            $pid = (int)trim($out[count($out) - 1] ?? '0');

            // exec() succeeds whenever the shell does. A short settle and a signal-0
            // probe tell a run from a shell that has already gone.
            usleep(200000);
            $status = $jobs->get($row['uuid'])['status'] ?? null;
            if (($pid > 0 && posix_kill($pid, 0)) || $status !== 'running') {
                // Alive, or already over: a quick refresh ends within the settle
                $live += $status === 'running' ? 1 : 0;
                $spawned++;
                echo "$database: started refresh {$row['uuid']} ({$row['schema_name']}.{$row['relation_name']})\n";
            } else {
                // Left running, the reaper would blame a lost heartbeat ten minutes
                // from now for a process that never was.
                $jobs->finish($row['uuid'], 'failed', 'could not start the run');
                echo "$database: FAILED to start refresh {$row['uuid']}\n";
            }
        }
    } catch (Throwable) {
        // As in pass 1
    } finally {
        Model::disconnect($connection);
    }
}

echo "VIEW REFRESH TICK: reaped=$reaped running=$running spawned=$spawned\n";
