<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 * Background worker for search index jobs (POST /api/v4/search/jobs). Drains pending
 * rows in settings.search_jobs across all databases: each job builds the relation's
 * search index beside the live one and then moves the search name over to it.
 * See docs/superpowers/specs/2026-12-03-search-index-jobs-design.md.
 *
 *   * * * * * flock -n /tmp/search_worker.lock php -f /var/www/geocloud2/app/scripts/search_worker.php
 *
 * Optional first argument limits the run to one database.
 */

include_once(__DIR__ . "/../conf/App.php");
include_once(__DIR__ . "/../vendor/autoload.php");

use app\conf\App;
use app\inc\Cache;
use app\inc\Connection;
use app\inc\Model;
use app\inc\SearchIndexWorker;
use app\models\Database;
use app\opensearch\Client;

new App();

// A build holds one bulk of rows at a time, but a row can be a large geometry.
ini_set('memory_limit', App::$param['memoryLimit'] ?? '512M');
set_time_limit(0);

Cache::setInstance();

$batchPerDb = max(1, (int)(App::$param['searchIndexer']['batchPerDb'] ?? 1));
$keepDays = max(1, (int)(App::$param['searchIndexer']['keepDays'] ?? 30));
$skip = ['rdsadmin', 'template1', 'template0', 'postgres', 'postgis_template', 'template_geocloud', 'mapcentia', 'gc2scheduler'];
$only = $argv[1] ?? null;

// A worker told to stop, or dying, with a job in hand: fail the job and drop what it
// had built, so the row does not say 'running' until the reaper finds it.
/** @var SearchIndexWorker|null $worker */
$worker = null;
$abandon = function (string $reason) use (&$worker): void {
    $worker?->abandonCurrent($reason);
};
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM] as $signal) {
        pcntl_signal($signal, function () use ($abandon): void {
            $abandon('worker stopped');
            exit(1);
        });
    }
}
register_shutdown_function(fn() => $abandon('worker stopped'));

$dbs = $only ? [$only] : new Database()->listAllDbs()['data'];
$totals = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'cancelled' => 0];
$client = new Client();

foreach ($dbs as $db) {
    if (in_array($db, $skip, true)) {
        continue;
    }
    $connection = new Connection(database: $db);
    if (!Database::isGc2($connection)) {
        // No settings schema: not a GC2 database, so there is nothing to do and no
        // reason to fail a query against it on every run.
        Model::disconnect($connection);
        continue;
    }
    try {
        $worker = new SearchIndexWorker($connection, $db, $client);
        $worker->housekeeping($keepDays);
        $summary = $worker->processPending($batchPerDb);
        if ($summary['processed'] > 0) {
            echo "SEARCH WORKER $db: processed={$summary['processed']} ok={$summary['succeeded']} failed={$summary['failed']} cancelled={$summary['cancelled']}\n";
            foreach ($totals as $k => $v) {
                $totals[$k] += $summary[$k];
            }
        }
    } catch (Throwable $e) {
        // The next tick tries again. A database that has not been migrated to the queue
        // yet is not worth a line every minute; anything else is.
        if ($only || !str_contains($e->getMessage(), 'search_jobs')) {
            echo "SEARCH WORKER $db: {$e->getMessage()}\n";
        }
    } finally {
        $worker?->close();
        $worker = null;
        // Release this database's PDO connection; the loop visits every database.
        Model::disconnect($connection);
    }
}

if ($totals['processed'] > 0) {
    echo "SEARCH WORKER TOTAL: processed={$totals['processed']} ok={$totals['succeeded']} failed={$totals['failed']} cancelled={$totals['cancelled']}\n";
}
