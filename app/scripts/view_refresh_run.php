<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 * One refresh of a materialized view: the run that view_refresh_worker.php spawns for
 * a job it has claimed (docs/superpowers/specs/2026-12-04-views-api-design.md, §3).
 *
 * Stopped by a signal (the tick wraps it in `timeout -s SIGINT`, so that includes a
 * run that exceeds maxHours), it cancels the refresh in PostgreSQL and ends the job as
 * failed with "worker stopped". Killed outright, it can do neither: the tick's reaper
 * then finds the backend by its application_name and cancels it.
 *
 * Usage: php view_refresh_run.php --database=<db> --uuid=<uuid>
 * Exit code: 0 succeeded, cancelled or skipped; 1 failed; 2 bad arguments.
 */

use app\conf\App;
use app\inc\Connection;
use app\inc\ViewRefreshWorker;

include_once(__DIR__ . "/../conf/App.php");
include_once(__DIR__ . "/../vendor/autoload.php");
new App();

$options = getopt("", ["database:", "uuid:"]);
$database = $options["database"] ?? null;
$uuid = $options["uuid"] ?? null;
if (!is_string($database) || !preg_match('/^[A-Za-z0-9_\-]+$/', $database)) {
    fwrite(STDERR, "--database is required and may hold letters, digits, _ and - only\n");
    exit(2);
}
if (!is_string($uuid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
    fwrite(STDERR, "--uuid is required and must be a UUID\n");
    exit(2);
}

$worker = new ViewRefreshWorker(new Connection(database: $database));

// abandonCurrent() does nothing when no refresh is in hand, so a normal end passes
// through the shutdown function untouched.
register_shutdown_function(fn() => $worker->abandonCurrent('worker stopped'));
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM, SIGHUP, SIGQUIT] as $signal) {
        pcntl_signal($signal, function () use ($worker) {
            $worker->abandonCurrent('worker stopped');
            exit(1);
        });
    }
}

$job = new \app\models\ViewRefreshJob(new Connection(database: $database))->get($uuid);
$status = $worker->run($uuid);
$worker->close();
$what = $job ? "{$job['schema_name']}.{$job['relation_name']}" : $uuid;
echo "VIEW REFRESH $database $what: $status\n";
exit($status === 'failed' ? 1 : 0);
