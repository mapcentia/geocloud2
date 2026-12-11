<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2024 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

ini_set("display_errors", "no");
//ini_set("display_errors", "yes");
error_reporting(E_ERROR | E_WARNING | E_PARSE | E_DEPRECATED | E_USER_DEPRECATED);

//error_reporting(E_ALL);

use app\api\v4\Controller;
use app\api\v4\Scope;
use app\conf\App;
use app\conf\Connection;
use app\controllers\Wms;
use app\exceptions\GC2Exception;
use app\exceptions\GraphQLException;
use app\exceptions\OwsException;
use app\exceptions\RPCException;
use app\exceptions\ServiceException;
use app\inc\Cache;
use app\inc\Input;
use app\inc\Jwt;
use app\inc\RateLimiter;
use app\inc\Redirect;
use app\inc\Response;
use app\inc\Route;
use app\inc\Route2;
use app\inc\Session;
use app\inc\Util;
use app\models\Database;

include_once('../app/vendor/autoload.php');
include_once("../app/conf/App.php");
include_once("../app/inc/Globals.php");

new App();

$memoryLimit = App::$param["memoryLimit"] ?? "128M";
ini_set("memory_limit", $memoryLimit);
ini_set("max_execution_time", "30");

// Set session back-end. PHP will use default port if not set explicit
if (!empty(App::$param["sessionHandler"]["type"]) && App::$param["sessionHandler"]["type"] != "files") {
    if (App::$param["sessionHandler"]["type"] == "redis") {
        if (!empty(App::$param['sessionHandler']["host"])) {
            $u = parse_url(App::$param['sessionHandler']["host"]);
        } else {
            throw new GC2Exception("Session handler host not set", 500, null, "SESSION_HANDLER_ERROR");
        }
        $scheme = $u['scheme'] ?? 'tcp';
        $host = $u['host'] ?? $u['path'] ?? 'redis';
        $port = $u['port'] ?? 6379;
        $fullUrl = $scheme . '://' . $host . ':' . $port;
        $db = empty(App::$param["sessionHandler"]["db"]) ? "" : "?database=" . App::$param["sessionHandler"]["db"];
        $fullUrl .= $db;
        ini_set("session.save_handler", 'redis');
        ini_set("session.save_path", $fullUrl);
    } elseif (App::$param["sessionHandler"]["type"] == "redisCluster") {
        if (!empty(App::$param['sessionHandler']["seeds"])) {
            $seeds = App::$param['sessionHandler']["seeds"];
            $stream = !empty(App::$param['sessionHandler']["tls"]) ? "stream[verify_peer]=0" : "";
        } else {
            throw new GC2Exception("Session handler seeds not set", 500, null, "SESSION_HANDLER_ERROR");
        }
        $seedsStr = implode("&seed[]=", $seeds);
        $path = "seed[]=" . $seedsStr . "&timeout=2&read_timeout=2&failover=error&persistent=0&" . $stream;
        ini_set("session.save_handler", 'rediscluster');
        ini_set("session.save_path", $path);
    } else {
        throw new GC2Exception('Session type must be either file, redis or redisCluster', 500, null, 'CACHE_ERROR');
    }

}

// Get start time of script
$executionStartTime = microtime(true);

// Reserve some memory in case of the memory limit is reached
$memoryReserve = str_repeat('*', 1024 * 1024);

// Register a shutdown callback if fatal an error occurs
register_shutdown_function(function () {
    global $memoryReserve;
    global $executionStartTime;
    $memoryReserve = null; // Free memory reserve
    if ((!is_null($err = error_get_last())) && (!in_array($err['type'], [E_NOTICE, E_WARNING, E_DEPRECATED, E_USER_DEPRECATED]))) {
        $code = "500";
        $response = new Response();
        $body = [
            "message" => $err["message"],
            "file" => $err["file"],
            "line" => $err["line"],
            "code" => $code . " " . Util::httpCodeText($code),
            "execute_time" => microtime(true) - $executionStartTime,
            "memory_peak_usage" => round(memory_get_peak_usage() / 1024) . " KB",
            "success" => false,
        ];
        header("HTTP/1.0 $code " . Util::httpCodeText($code));
        echo $response->toJson($body);
    } elseif (!empty($err["message"])) {
        error_log($err["message"]);
    }
    return false;
});

// Setup Cache
Cache::setInstance();

function setHeaders(): void
{
    ob_start();
    // Legacy WFS/WMS/OWS is served from the block below, outside $handler(), and
    // this script then runs on to $handler() anyway -- which calls setHeaders()
    // again. By then GmlWriter has streamed and flushed the response, so the
    // headers are long committed and every header() below is five warnings in the
    // error log per request, with no other effect. Setting them is only possible,
    // and only means anything, before the first byte goes out.
    if (headers_sent()) {
        return;
    }
    // Write Access-Control-Allow-Origin if origin is white listed
    $http_origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if (isset(App::$param["AccessControlAllowOrigin"]) && in_array($http_origin, App::$param["AccessControlAllowOrigin"])) {
        header("Access-Control-Allow-Origin: " . $http_origin);
    } elseif (isset(App::$param["AccessControlAllowOrigin"]) && App::$param["AccessControlAllowOrigin"][0] == "*") {
        header("Access-Control-Allow-Origin: *");
    }
    // Range/If-Range let browser clients (and DuckDB-wasm) fetch byte ranges of
    // snapshot Parquet files; the exposed headers let scripts read the sizes,
    // ranges and ETags those responses carry.
    header("Access-Control-Allow-Headers: Origin, Content-Type, Authorization, X-Requested-With, Accept, Session, Cache-Control, Range, If-Range");
    header("Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges, ETag, Last-Modified, Location, Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset");
    header("Access-Control-Allow-Credentials: true");
    header("Access-Control-Allow-Methods: GET, PUT, POST, DELETE, HEAD, OPTIONS");
}

// Setup host
App::$param['protocol'] = App::$param['protocol'] ?? Util::protocol();
// The host as App.php sets it, before the request fills in a default: /api/v4/options gives
// it to clients as the address browsers use, and a caller on an internal address must not
// get that address back. Kept once, so a resident worker does not pick up the default
// of an earlier request.
if (!array_key_exists('configuredHost', App::$param)) {
    App::$param['configuredHost'] = App::$param['host'] ?? null;
}
App::$param['host'] = App::$param['host'] ?? App::$param['protocol'] . "://" . $_SERVER['SERVER_NAME'] . ($_SERVER['SERVER_PORT'] != "80" && $_SERVER['SERVER_PORT'] != "443" ? ":" . $_SERVER["SERVER_PORT"] : "");
App::$param['userHostName'] = App::$param['userHostName'] ?? App::$param['host'];

// Handle OWS outside handler function
$owsServed = false;
try {
    if (Input::getPath()->part(1) == "wfs") {
        $owsServed = true;
        setHeaders();
        if (!empty(Input::getCookies()["PHPSESSID"])) {
            Session::start();
        }
        // Support of legacy user@database notation in URI. The user part (before @) will be completely ignored
        $dbSplit = explode("@", Input::getPath()->part(2));
        // User is either from basic auth, session or URI. The latter is same as database
        $user = Input::getAuthUser() ?? Session::getUser() ?? $dbSplit[1] ?? $dbSplit[0];
        $db = $dbSplit[1] ?? $dbSplit[0];
        // parentUser is superuser
        $parentUser = $user == $db;
        Database::setDb($db);
        Connection::$param["postgisschema"] = Input::getPath()->part(3);
        include_once("app/wfs/server.php");
        \app\wfs\bootstrap_legacy_wfs($db, $user, $parentUser);
    } elseif (Input::getPath()->part(1) == "wms" || Input::getPath()->part(1) == "ows") {
        $owsServed = true;
        setHeaders();
        if (!empty(Input::getCookies()["PHPSESSID"])) { // Do not start session if no cookie is set
            Session::start();
        }
        $dbSplit = explode("@", Input::getPath()->part(2));
        Database::setDb($dbSplit[1] ?? $dbSplit[0]);
        new Wms();
    }
} catch (OwsException|ServiceException $exception) {
    ob_clean();
    header('Content-Type:text/xml; charset=UTF-8', TRUE);
    echo $exception->getReport();
    flush();
}

// A legacy WFS/WMS/OWS request is completely served above: the response has been
// streamed and flushed. Everything below -- reflecting over 60 v4 controller
// classes to collect their routes, globbing the extension and auth route files,
// $handler() -- then runs against a response that is already on the wire. It
// cannot change it (Route::miss() and the v4 branch both check headers_sent())
// and it cannot set a header (see setHeaders()); it only costs time. Measured on
// the dev container (Apache + opcache) with a legacy GetFeature of 2 features, 100
// requests per arm, interleaved: median 49 ms with this tail, 38 ms without.
//
// Not under FrankenPHP worker mode: there this file's top level runs once, at
// worker start-up, and has to reach the frankenphp_handle_request() loop at the
// bottom or no worker ever starts. (Legacy OWS is not served from inside that
// loop at all, so it only works under a per-request SAPI in the first place --
// a separate limitation, not something this guard introduces.)
if ($owsServed && !function_exists('frankenphp_handle_request')) {
    return;
}

// Collect all Route2 routes
$routes = [];
foreach (glob(dirname(__FILE__) . "/../app/auth/api/controllers/*.php") as $filename) {
    $className = 'app\\auth\\api\\controllers\\' . basename($filename, '.php');
    try {
        $rc = new ReflectionClass($className);
        $classAttrs = $rc->getAttributes();
        foreach ($classAttrs as $attribute) {
            $listener = $attribute->newInstance();
            if ($listener::class == Controller::class) {
                $routes[$className] = $listener;
            }

        }
    } catch (ReflectionException) {
        // We skip not class files
    }
}
foreach (glob(dirname(__FILE__) . "/../app/api/v4/controllers/*.php") as $filename) {
    $className = 'app\\api\\v4\\controllers\\' . basename($filename, '.php');
    try {
        $rc = new ReflectionClass($className);
        $classAttrs = $rc->getAttributes();
        foreach ($classAttrs as $attribute) {
            $listener = $attribute->newInstance();
            if ($listener::class == Controller::class) {
                $routes[$className] = $listener;
            }

        }
    } catch (ReflectionException) {
        // We skip not class files
    }
}

// Start routing
$handler = static function () use ($routes) {
    setHeaders();
    try {
        if (in_array(Input::getPath()->part(1), ['api', 'auth', 'signin', 'signup', 'signout', 'forgot', 'activation', 'device', 'github', 'google', 'gitlab', 'openid'])) {

            if ($db = Input::getPath()->part(4)) {
                Database::setDb($db); // Default
            }

            //======================
            // V1
            //======================
            Route::add("api/v1/extent");
            Route::add("api/v1/schema");
            Route::add("api/v1/setting");
            Route::add("api/v1/user");
            Route::add("api/v1/legend", function () {
                Session::start();
                Database::setDb(Input::getPath()->part(5));
            });
            Route::add("api/v1/baselayerjs");
            Route::add("api/v1/staticmap");
            Route::add("api/v1/getheader");
            Route::add("api/v1/decodeimg");
            Route::add("api/v1/loriot");
            Route::add("api/v1/session/[action]", function () {
                Session::start();
                Database::setDb("mapcentia");
            });
            Route::add("api/v1/sql", function () {
                if (empty(Input::get("key"))) {
                    Session::start();
                }
                $db = Input::getPath()->part(4);
                $dbSplit = explode("@", $db);
                if (sizeof($dbSplit) == 2) {
                    $db = $dbSplit[1];
                }
                Database::setDb($db);
            });
            Route::add("api/v1/elasticsearch/{action}/{user}/[indices]/[type]", function () {
                $r = func_get_arg(0);
                if ($r["action"] == "river") { // Only start session if no API key is provided
                    Session::start();
                }
                Database::setDb($r["user"]);
            });
            Route::add("api/v1/meta/{user}/[query]", function () {
                Session::start();
            });
            Route::add("api/v1/ckan", function () {
                Session::start();
            });

            //======================
            // V2
            //======================
            Route::add("api/v2/sql/{user}/[method]", function () {
                if ((empty(Input::get("key")) || Input::get("key") == "null") && empty(json_decode(Input::getBody() ?? '{}')->key)) { // Only start session if no API key is provided
                    Session::start();
                }
                $r = func_get_arg(0);
                $db = $r["user"];
                $dbSplit = explode("@", $db);
                if (sizeof($dbSplit) == 2) {
                    $db = $dbSplit[1];
                }
                Database::setDb($db);
            });
            Route::add("api/v2/elasticsearch/{action}/{user}/{schema}/[rel]/[id]", function () {
                if (Route::getParam("action") == "river") {
                    Session::start(); // So we can create a session log from the indexing
                }
                Database::setDb(Route::getParam("user"));
            });
            Route::add("api/v2/feature/{user}/{layer}/{srid}/[key]", function () {
                $db = Route::getParam("user");
                $dbSplit = explode("@", $db);
                if (sizeof($dbSplit) == 2) {
                    $db = $dbSplit[1];
                }
                Database::setDb($db);
            });
            Route::add("api/v2/keyvalue/{user}/[key]", function () {
                $db = Route::getParam("user");
                $dbSplit = explode("@", $db);
                if (sizeof($dbSplit) == 2) {
                    $db = $dbSplit[1];
                }
                Database::setDb($db);
            });
            Route::add("api/v2/preparedstatement/{user}", function () {
                $db = Route::getParam("user");
                $dbSplit = explode("@", $db);
                if (sizeof($dbSplit) == 2) {
                    $db = $dbSplit[1];
                }
                Database::setDb($db);
            });
            Route::add("api/v2/qgis/{action}/{user}", function () {
                Database::setDb(Route::getParam("user"));
            });
            Route::add("api/v2/mapfile/{action}/{user}/{schema}", function () {
                Database::setDb(Route::getParam("user"));
            });
            Route::add("api/v2/mapcachefile/{action}/{user}", function () {
                Database::setDb(Route::getParam("user"));
            });
            Route::add("api/v2/sqlwrapper/{user}", function () {
                Database::setDb(Route::getParam("user"));
            });
            Route::add("api/v2/session", function () {
                Session::start();
                Database::setDb("mapcentia");
            });
            Route::add("api/v2/user/[userId]/[action]", function () {
                Session::start();
            });
            Route::add("api/v2/user/[userId]", function () {
                Session::start();
            });
            Route::add("api/v2/user", function () {
                Session::start();
            });
            Route::add("api/v2/database", function () {
                Session::start();
            });
            Route::add("api/v2/configuration/[userId]/[configurationId]", function () {
                Session::start();
            });
            Route::add("api/v2/stat", function () {
                Session::start();
            });

            //======================
            // V3 with OAuth
            //======================
            Route::add("api/v3/oauth", function () {
                Database::setDb("mapcentia");
            });
            Route::add("api/v3/admin/{action}/", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });
            Route::add("api/v3/tileseeder/{action}/{uuid}", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });
            Route::add("api/v3/tileseeder/", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });
            Route::add("api/v3/scheduler/{uuid}", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb("gc2scheduler");
                } else {
                    echo Response::toJson($jwt);
                }
            });
            Route::add("api/v3/scheduler", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb("gc2scheduler");
                } else {
                    echo Response::toJson($jwt);
                }
            });

            Route::add("api/v3/grid", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });

            Route::add("api/v3/sql", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });

            Route::add("api/v3/xmlworkspace/[layer]", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });

            Route::add("api/v3/view/[schema]", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });
            Route::add("api/v3/foreign", function () {
                $jwt = Jwt::validate();
                if ($jwt["success"]) {
                    if (!$jwt["data"]["superUser"]) {
                        throw new GC2Exception(Response::SUPER_USER_ONLY['message'], 400);
                    }
                    Database::setDb($jwt["data"]["database"]);
                } else {
                    echo Response::toJson($jwt);
                }
            });

            if (headers_sent()) {
                return;
            }
            //==========================
            // V4 with OAuth and Route2
            //==========================
            $Route2 = new Route2();
            // Rate limit per JWT token for all API v4 routes. OWS (tile/GetMap) traffic — the
            // v4 OWS endpoint and the OGC API map endpoints — gets a higher, separately
            // configurable limit and its own counter bucket, so heavy image traffic can't 429
            // ordinary v4 calls.
            $requestPathForLimit = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
            $isOws = Input::getPath()->part(1) === 'api'
                && Input::getPath()->part(2) === 'v4'
                && (Input::getPath()->part(3) === 'ows'
                    || (Input::getPath()->part(3) === 'ogc' && str_ends_with(rtrim((string)$requestPathForLimit, '/'), '/map')));
            $rateLimit = RateLimiter::consume(
                Input::getJwtToken(),
                $isOws
                    ? (App::$param['apiV4']['owsRateLimitPerMinute'] ?? 1200)
                    : (App::$param['apiV4']['rateLimitPerMinute'] ?? 1200),
                $isOws ? 'ows' : 'api'
            );
            if ($rateLimit !== null) {
                // Tell the client where its budget stands, so it can pace itself and, on a
                // 429, wait exactly as long as needed instead of guessing.
                header("X-RateLimit-Limit: {$rateLimit['limit']}");
                header("X-RateLimit-Remaining: {$rateLimit['remaining']}");
                header("X-RateLimit-Reset: {$rateLimit['reset']}");
                if ($rateLimit['exceeded']) {
                    header("Retry-After: {$rateLimit['reset']}");
                    throw RateLimiter::exceeded();
                }
            }
            // At this point we just validate the token, but we do not yet know if the user is allowed to access the API
            try {
                $jwt = Jwt::validate();
                $Route2->jwt = $jwt;
                $validationError = null;
            } catch (\Throwable $e) {
                error_log('JWT-DEBUG validate failed: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                $jwt = null;
                $validationError = $e;
            }

            // Route candidates are dispatched most-specific first (fewest omitted
            // trailing segments), so a parent route (…/tables/{table}) is not shadowed
            // by a child whose optional tail can be omitted (…/tables/{table}/columns/[column]).
            $requestUriForOrder = trim(strtok($_SERVER["REQUEST_URI"], '?'), "/");
            // First, go through PUBLIC routes before validating the token
            $publicRoutes = array_filter($routes, fn($r) => $r->getScope() == Scope::PUBLIC);
            foreach (Route2::orderBySpecificity($publicRoutes, $requestUriForOrder) as $c => $r) {
                // Once a route has answered, the rest must not even be constructed: a
                // constructor may have effects of its own (the auth controllers start a
                // session, which overwrote the Cache-Control of the answer already made).
                if ($Route2->isMatched) {
                    break;
                }
                if ($jwt) $Route2->jwt = $jwt;
                $Route2->add($r->getRoute(), new $c($Route2, new \app\inc\Connection()));
            }
            // Then go through non-PUBLIC routes
            if (!$Route2->isMatched) {
                if ($validationError) {
                    throw $validationError;
                }
                $Route2->jwt = $jwt;
                $conn = new \app\inc\Connection(user: $jwt["data"]["uid"] ?? null, database: $jwt["data"]["database"] ?? null);
                $nonPublicRoutes = array_filter($routes, fn($r) => $r->getScope() != Scope::PUBLIC);
                foreach (Route2::orderBySpecificity($nonPublicRoutes, $requestUriForOrder) as $c => $r) {
                    if ($Route2->isMatched) {
                        break;
                    }
                    $Route2->add($r->getRoute(), new $c($Route2, $conn));
                }
            }
            if ($Route2->isMatched) {
                return;
            }
            $Route2->miss();

        } elseif (Input::getPath()->part(1) == "admin") {
            Session::start();
            Session::authenticate(App::$param['userHostName'] . "/dashboard/");
            $_SESSION['postgisschema'] = Input::getPath()->part(3) ?: "public";
            include_once("admin.php");
        } elseif (Input::getPath()->part(1) == "controllers") {
            Session::start();

            Route::add("controllers/subuser/[user]");

            Session::authenticate(null);

            Database::setDb($_SESSION['parentdb']);
            Connection::$param["postgisschema"] = $_SESSION['postgisschema'];

            Route::add("controllers/cfgfile");
            Route::add("controllers/classification/");
            Route::add("controllers/database/");
            Route::add("controllers/layer/");
            Route::add("controllers/mapfile");
            Route::add("controllers/tinyowsfile");
            Route::add("controllers/mapcachefile");
            Route::add("controllers/setting");
            Route::add("controllers/table/");
            Route::add("controllers/tile/");
            Route::add("controllers/tilecache/");
            Route::add("controllers/mapcache/");
            Route::add("controllers/session/");
            Route::add("controllers/osm/");
            Route::add("controllers/upload/vector");
            Route::add("controllers/upload/bitmap");
            Route::add("controllers/upload/raster");
            Route::add("controllers/upload/qgis");
            Route::add("controllers/upload/processvector");
            Route::add("controllers/upload/processbitmap");
            Route::add("controllers/upload/processraster");
            Route::add("controllers/upload/processqgis");
            Route::add("controllers/logstash");
            Route::add("controllers/drawing");
            Route::add("controllers/job", function () {
                Database::setDb("gc2scheduler");
            });
            Route::add("controllers/workflow");
            Route::add("controllers/qgis/");

        } elseif (!Input::getPath()->part(1)) {
            if (!empty(App::$param["redirectTo"])) {
                Redirect::to(App::$param["redirectTo"]);
            } else {
                Redirect::to("/dashboard/");
            }
        } else {
            foreach (glob(dirname(__FILE__) . "/../app/extensions/**/routes/*.php") as $filename) {
                include($filename);
            }
            foreach (glob(dirname(__FILE__) . "/../app/auth/routes/*.php") as $filename) {
                include($filename);
            }
            Route::miss();
        }
    } catch (PDOException $exception) {
        $response["success"] = false;
        $response["message"] = $exception->getMessage();
        $response["code"] = 400; // We assume it's a bad request
        $response["sql_state"] = $exception->getCode();
        if (getenv('MODE_ENV') == 'dev') {
            $response["file"] = $exception->getFile();
            $response["line"] = $exception->getLine();
            $response["trace"] = $exception->getTraceAsString();
        }
    } catch (GC2Exception $exception) {
        $response["success"] = false;
        $response["message"] = $exception->getMessage();
        $response["code"] = $exception->getCode();
        $response["errorCode"] = $exception->getErrorCode();
        if (getenv('MODE_ENV') == 'dev') {
            $response["file"] = $exception->getFile();
            $response["line"] = $exception->getLine();
            $response["trace"] = $exception->getTraceAsString();
        }
    } catch (RPCException $exception) {
        echo Response::toJson($exception->getResponse());
    } catch (GraphQLException $exception) {
        echo Response::toJson($exception->getResponse());
    } catch (Throwable $exception) {
        $response["success"] = false;
        $response["message"] = $exception->getMessage();
        $response["file"] = $exception->getFile();
        $response["code"] = $exception->getCode();
        if (getenv('MODE_ENV') == 'dev') {
            $response["file"] = $exception->getFile();
            $response["line"] = $exception->getLine();
            $response["trace"] = $exception->getTraceAsString();
        }
    } finally {
        if (!empty($response)) {
            echo Response::toJson($response);
        }
        return;
    }
};

if (function_exists('frankenphp_handle_request')) {
    ignore_user_abort(true);
    $maxRequests = (int)($_SERVER['MAX_REQUESTS'] ?? 500);
    // Default true: clear session-level Postgres state between worker
    // iterations (temp tables, SET, LISTEN, prepared statements, plans).
    // Set workerDiscardSessionState to false in App config to disable
    // — e.g. when running behind PgBouncer in transaction pooling mode
    // where the pooler issues RESET ALL itself.
    $discardSessionState = App::$param['workerDiscardSessionState'] ?? true;
    error_log("Starting worker");
    for ($nbRequests = 0; !$maxRequests || $nbRequests < $maxRequests; ++$nbRequests) {
        try {
            $keepRunning = frankenphp_handle_request($handler);
        } finally {
            // Safety net: roll back any transaction left open on a cached
            // PDO before the worker reuses the connection on the next
            // request. Route2 already does this per dispatch, but worker
            // mode persists Model::$PdoConnections across requests so we
            // also clean up here in case a non-v4 path opened one.
            \app\inc\Model::rollbackAllOpenTransactions();
            if ($discardSessionState) {
                \app\inc\Model::resetSessionStateAllConnections();
            }
        }
        error_log($keepRunning);
        // Call the garbage collector to reduce the chances of it being triggered in the middle of a page generation
        gc_collect_cycles();
        if (!$keepRunning) break;
    }
} else {
    $handler();
}