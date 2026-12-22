<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 * DB-event-trigger dispatcher. Drains settings.function_event_queue and enqueues
 * async invocations for subscribed functions; the function_worker executes them.
 * Run frequently from cron (granularity is one minute via crontab).
 *
 *   * * * * * php -f /var/www/geocloud2/app/scripts/function_event_dispatcher.php
 */

include_once(__DIR__ . "/../conf/App.php");
include_once(__DIR__ . "/../vendor/autoload.php");

use app\conf\App;
use app\inc\Cache;
use app\inc\Connection;
use app\inc\FunctionEventDispatcher;
use app\inc\Model;
use app\models\Database;

new App();
Cache::setInstance();

$only = $argv[1] ?? null;
$skip = ['rdsadmin', 'template1', 'template0', 'postgres', 'postgis_template'];

$database = new Database();
$dbs = $only ? [$only] : $database->listAllDbs()['data'];
$total = 0;

echo "EVENT DISPATCHER START: " . date('Y-m-d H:i:s') . "\n";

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
        $enqueued = new FunctionEventDispatcher($connection)->dispatch();
        if ($enqueued > 0) {
            echo "$db: enqueued=$enqueued\n";
            $total += $enqueued;
        }
    } catch (Throwable $e) {
        // Databases without the function tables (or transient errors) are skipped.
    } finally {
        // Release this database's PDO connection; the cache is per process.
        Model::disconnect($connection);
    }
}

echo "TOTAL: enqueued=$total\n";
