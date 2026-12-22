<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 * Creates one of the GC2 system databases (if missing) and applies its migrations:
 *
 *   systemdatabase.php?db=mapcentia     the global user database
 *   systemdatabase.php?db=gc2scheduler  the scheduler's job and run registry
 *
 * GET shows the state of the database; nothing is changed before the form is posted.
 */


ini_set("display_errors", "no");

use app\conf\App;
use app\conf\Connection as ConnConf;
use app\inc\Connection;
use app\inc\Model;
use app\migration\Sql;
use app\models\Database;

include_once("../../app/inc/Model.php");
include_once("../../app/inc/Connection.php");
include_once("../../app/inc/Util.php");
include_once("../../app/models/Database.php");
include_once("../../app/conf/App.php");
include_once("../../app/conf/Connection.php");
include_once("../../app/migration/Sql.php");

new App();

include("./check.php");

// The databases this page may create. The name goes into CREATE DATABASE, which
// takes no bound parameter, so only these literal keys ever reach SQL.
$systemDatabases = [
    'mapcentia' => [
        'title' => 'User database',
        'description' => 'Stores the GC2 users and related metadata.',
        'baseSql' => __DIR__ . '/sql/createUserTable.sql',
        'migrations' => fn(): array => Sql::mapcentia(),
        // Tables that must exist afterwards, or the setup did not succeed
        'tables' => ['users'],
    ],
    'gc2scheduler' => [
        'title' => 'Scheduler database',
        'description' => 'Stores the scheduler jobs and the registry of their runs.',
        'baseSql' => __DIR__ . '/sql/createSchedulerTable.sql',
        'migrations' => fn(): array => Sql::gc2scheduler(),
        'tables' => ['jobs', 'started_jobs'],
    ],
];

$name = (string)($forcedSystemDatabase ?? $_GET['db'] ?? $_POST['db'] ?? '');
if (!isset($systemDatabases[$name])) {
    header('HTTP/1.0 404 Not Found');
    echo "<h1>404 Not Found</h1>\n";
    exit;
}
$def = $systemDatabases[$name];

$h = fn($s): string => htmlspecialchars((string)$s);
$hasSqlState = fn(Throwable $e, string $state): bool => stripos((string)$e->getCode(), $state) !== false || stripos($e->getMessage(), $state) !== false;

$messages = [];
$errors = [];
$steps = [];            // [label, ok, error message] per SQL statement that was run
$needsElevated = false;
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

// Elevated Postgres credentials for this request only
if ($isPost) {
    if (!empty($_POST['pg_user'])) {
        ConnConf::$param['postgisuser'] = trim((string)$_POST['pg_user']);
    }
    if (!empty($_POST['pg_password'])) {
        ConnConf::$param['postgispw'] = (string)$_POST['pg_password'];
    }
}

// Step 1: the cluster's default database, to see whether the system database exists
$cluster = null;
$exists = false;
try {
    $cluster = new Database();
    $cluster->connect();
    $exists = (bool)($cluster->doesDbExist($name)['success'] ?? false);
} catch (Throwable $e) {
    $cluster = null;
    $needsElevated = true;
    $errors[] = "Connection to cluster failed: " . $e->getMessage();
}

// Step 2: create it
if ($isPost && $cluster && !$exists) {
    try {
        // CREATE DATABASE cannot run in a transaction block, hence the PG connection
        $cluster->execQuery("CREATE DATABASE \"$name\" WITH ENCODING='UTF8' TEMPLATE=template0 CONNECTION LIMIT=-1", 'PG');
        $messages[] = "Database '$name' created.";
        $exists = true;
    } catch (Throwable $e) {
        if ($hasSqlState($e, '42P04') || stripos($e->getMessage(), 'already exists') !== false) { // duplicate_database
            $exists = true;
        } else {
            $needsElevated = true;
            $errors[] = "Failed to create database '$name': " . $e->getMessage();
        }
    }
}

// Step 3: base table and migrations
$missingTables = $def['tables'];
if ($exists) {
    $connection = new Connection(database: $name);
    try {
        $db = new Model($connection);
        $db->connect();
        if ($isPost) {
            $run = function (string $label, string $sql) use ($db, &$steps): void {
                try {
                    $db->execQuery($sql, 'PDO', 'transaction');
                    $steps[] = [$label, true, null];
                } catch (Throwable $e) {
                    // Most migrations are not idempotent, so on a database that already has
                    // them a failure here just means "already applied"
                    $steps[] = [$label, false, $e->getMessage()];
                }
            };
            $baseSql = @file_get_contents($def['baseSql']);
            if ($baseSql) {
                $run('Base table', $baseSql);
            }
            foreach ($def['migrations']() as $i => $sql) {
                $run('Migration ' . ($i + 1), $sql);
            }
        }
        // What counts is the result, not the individual statements
        $missingTables = [];
        foreach ($def['tables'] as $table) {
            $res = $db->prepare("SELECT to_regclass(:t)");
            $db->execute($res, ['t' => 'public.' . $table]);
            if ($res->fetchColumn() === null) {
                $missingTables[] = $table;
            }
        }
        if ($isPost && !$missingTables) {
            $messages[] = "Migrations completed for '$name'.";
        } elseif ($isPost) {
            $needsElevated = true;
            $errors[] = "Setup of '$name' is incomplete; missing table(s): " . implode(', ', $missingTables) . ". Hover the failed steps below for the reason, and retry, if needed with elevated credentials.";
        }
    } catch (Throwable $e) {
        $needsElevated = true;
        $errors[] = "Could not connect to '$name': " . $e->getMessage();
    } finally {
        Model::disconnect($connection);
    }
}

$done = $isPost && $exists && !$missingTables && !$errors;
if (!$exists) {
    $status = "Database '$name' does not exist.";
    $button = 'Create database and run migrations';
} elseif ($missingTables) {
    $status = "Database '$name' exists, but is not set up (missing table(s): " . implode(', ', $missingTables) . ").";
    $button = 'Run migrations';
} else {
    $status = "Database '$name' exists and is set up. Run the migrations again after an upgrade of GC2.";
    $button = 'Run migrations';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $h($def['title']) ?> setup</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <script>
        document.documentElement.setAttribute('data-bs-theme', (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'))
    </script>
</head>
<body class="d-flex flex-column min-vh-100">
<main class="container py-4 flex-grow-1">
    <h1 class="mb-3"><?= $h($def['title']) ?> setup</h1>
    <p class="text-muted"><?= $h($def['description']) ?> This tool creates the <strong><?= $h($name) ?></strong>
        database (if missing) and applies its migrations. If the default credentials do not have the privileges,
        enter a PostgreSQL user that has and retry.</p>

    <?php foreach ($messages as $m): ?>
        <div class="alert alert-success" role="alert"><?= $h($m) ?></div>
    <?php endforeach; ?>
    <?php foreach ($errors as $e): ?>
        <div class="alert alert-danger" role="alert"><?= $h($e) ?></div>
    <?php endforeach; ?>

    <?php if ($steps): ?>
        <div class="card mb-4">
            <div class="card-header">Migration progress</div>
            <div class="card-body">
                <?php foreach ($steps as [$label, $ok, $error]): ?>
                    <span class="badge <?= $ok ? 'text-bg-success' : 'text-bg-secondary' ?> me-1 mb-1"
                          title="<?= $h($label . ($error ? ': ' . $error : '')) ?>"><?= $ok ? 'OK' : 'SKIP' ?></span>
                <?php endforeach; ?>
                <div class="form-text mt-2">SKIP usually means the change was already applied. Hover a badge for
                    details.</div>
            </div>
        </div>
    <?php endif; ?>

    <div class="card mb-4<?= $needsElevated ? ' border-warning' : '' ?>">
        <div class="card-header<?= $needsElevated ? ' bg-warning-subtle' : '' ?>">
            <?= $needsElevated ? 'Elevated privileges may be required' : 'Status' ?>
        </div>
        <div class="card-body">
            <?php if (!$done): ?>
                <p class="mb-3"><?= $h($status) ?></p>
            <?php endif; ?>
            <form method="post" action="systemdatabase.php?db=<?= urlencode($name) ?>">
                <?php if ($needsElevated): ?>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="pg_user" class="form-label">PostgreSQL user</label>
                            <input type="text" class="form-control" id="pg_user" name="pg_user"
                                   value="<?= $h(ConnConf::$param['postgisuser'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="pg_password" class="form-label">Password</label>
                            <input type="password" class="form-control" id="pg_password" name="pg_password">
                        </div>
                    </div>
                <?php endif; ?>
                <button type="submit" class="btn <?= $done ? 'btn-outline-secondary' : 'btn-primary' ?>">
                    <?= $h($done ? 'Run migrations again' : ($needsElevated ? 'Retry' : $button)) ?></button>
                <a class="btn <?= $done ? 'btn-success' : 'btn-secondary' ?>" href="index.php">Back to overview</a>
            </form>
        </div>
    </div>
</main>
</body>
</html>
