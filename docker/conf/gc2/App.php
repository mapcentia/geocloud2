<?php
namespace app\conf;


/**
 * Class App
 * @package app\conf
 */
class App
{
    /**
     * @var array<mixed>
     */
    static $param = array(

        "memoryLimit" => "512M",

        // The public address of this server: scheme, host name and port, no trailing slash.
        // Used in links, sign-in redirects and as token issuer, and given to map clients
        // by /api/v4/options. Without it the address of each request is used, and
        // /api/v4/options gives null.
        // "host" => "https://gc2.example.com",

        //Server path where GeoCLoud is installed.
        "path" => "/var/www/geocloud2/",

        // When creating new databases use this db as template
        "databaseTemplate" => "template_geocloud",

        "SqlApiSettings" => [
            "statement_timeout" => 120,
            // Rows the SQL API pulls from its server-side cursor per round trip.
            // Each FETCH costs the database ~7-11 us of CPU on its own, so 1 made
            // fetch overhead 87% of the database's CPU on a 200k-row geometry
            // export. Raising it above 100 gains almost nothing and costs process
            // RSS: a batch lives in libpq's buffer, outside PHP's memory_limit, and
            // rows can be large (33 kB each for dagi sogne -> +37 MB at 1000).
            // Default 100, clamped to 1..10000.
            "fetchSize" => 100,
        ],

        // Legacy WFS (/wfs/{database}/{schema}).
        "wfsSettings" => [
            // As SqlApiSettings.fetchSize, for GetFeature's cursor. Separate because
            // WFS rows carry full GML geometry and are typically much larger than a
            // SQL API row, so the two want different batch sizes.
            "fetchSize" => 100,
        ],

        // Rate limit per token on /api/v4. Calls without a token are not counted. Every
        // limited response carries X-RateLimit-Limit, X-RateLimit-Remaining and
        // X-RateLimit-Reset (seconds); a refused call is 429 RATE_LIMIT_EXCEEDED with
        // Retry-After (seconds).
        "apiV4" => [
            // "fixed" counts per calendar minute. "sliding" counts over the last
            // rateLimitWindowSeconds seconds.
            "rateLimitMode" => "fixed",
            "rateLimitWindowSeconds" => 60, // only used if mode is sliding
            // Calls allowed per window (per minute in fixed mode; despite the name, per
            // rateLimitWindowSeconds in sliding mode). 0 or less disables the limit.
            "rateLimitPerMinute" => 1200,
            // Same, for map image traffic (/api/v4/ows and the OGC API /map endpoints),
            // which is counted separately.
            "owsRateLimitPerMinute" => 1200,
        ],

        "sessionHandler" => [
            "type" => "redis",
            "host" => "redis:6379", // without tcp:
            "db" => 1,
        ],

        // Internal cache system
        "appCache" => [
            "type" => "redis",
            "host" => "redis:6379", // without tcp:
            "ttl" => 3600,
            "db" => 0,
        ],

        // AWS credentials used by the snapshot worker (and other S3 features).
        "s3" => [
            // S3 endpoint host used by MapCache S3 caches; not needed for snapshots.
            "host" => "",
            "id" => "",
            "secret" => "",
            "region" => "eu-west-1",
        ],

        // Parquet snapshots (POST /api/v4/snapshots, GET .../relations/{relation}/snapshots).
        // storage: "s3" (credentials from the "s3" block) or "local" (localPath).
        // download: "proxy" streams through GC2; "redirect" answers with a short-lived
        // presigned URL (s3 only). Leave bucket/localPath empty to disable.
        "snapshot" => [
            "storage" => "s3",
            "bucket" => "",
            "prefix" => "",
            "region" => "eu-west-1",
            "localPath" => "",
            "download" => "proxy",
            "urlTtl" => 300,
            // Output formats produced when a request does not name any: ids from
            // SnapshotFormat (parquet, flatgeobuf).
            "formats" => ["parquet"],
        ],

        // Search index jobs (POST /api/v4/search/jobs, app/scripts/search_worker.php).
        // batchPerDb: jobs built per database per worker tick. keepDays: how long
        // finished job rows are kept.
        "searchIndexer" => [
            "batchPerDb" => 1,
            "keepDays" => 30,
        ],

        // Tile seeder (docs/superpowers/specs/2026-09-30-tileseeder-v4-design.md).
        // maxConcurrent is per node: the cost is CPU and cache writes on that node.
        "tileseeder" => [
            "maxConcurrent" => 1,
            "maxThreads" => 4,
            "maxPending" => 20,
            "maxHours" => 12,
            "cancelGraceSeconds" => 10,
            "logTailBytes" => 8192,
            // Node-local seed log files only (app/tmp/<db>/seed/*.log), not the log
            // tail the API serves, which lives in the job row. Not a guarantee: the
            // pre-existing clean_tmp_dir.php cron (daily) removes everything under
            // app/tmp older than 4 hours, so on the standard image a seed log never
            // survives much more than a day, whatever this says.
            "keepLogHours" => 72,
            "seedBinary" => "/usr/local/bin/mapcache_seed",
        ],

        // Materialized view refresh jobs (docs/superpowers/specs/2026-12-04-views-api-design.md).
        // maxConcurrent is per node: the cost is load on PostgreSQL. A run that exceeds
        // maxHours is stopped and its job ends failed.
        "viewRefresher" => [
            "maxConcurrent" => 1,
            "maxHours" => 12,
            "keepDays" => 30,
        ],

        // MapCache config
        // In Docker use the names of the containers
        "mapCache" => [
            // MapCache host URL.
            "host" => "http://mapcache:5555",

            // WMS backend for MapCache. Define gc2core host seen from MapCache container.
            "wmsHost" => "http://gc2core:80",

            // Default cache back-end: "sqlite", "disk", "mbtiles", "memcache" or "s3".
            // A layer or a schema can name another one. "mbtiles" writes one file
            // per tileset and grid: app/wms/mapcache/mbtiles/<db>/<tileset>/<grid>.mbtiles
            // It only holds image tiles; the vector tilesets (.mvt, .json) stay in sqlite.
            "type" => "disk",
        ],

        // Encrypt api key in database
        "encryptSettings" => false,

        // Map attribution
        "mapAttribution" => "Powered by <a href=\"http://geocloud.mapcentia.com\">MapCentia</a> ",

        // Master password for admin. MD5 hashed.
        "masterPw" => null,

        // HTTP Basic auth for WFS/OWS is checked against the primary auth system
        // (the user's login password in the users table) first. When true, it also
        // falls back to the legacy per-database "viewer" password in settings.viewer.
        // Set to false to disable the viewer fallback entirely once it is no longer used.
        "httpBasicViewerFallback" => true,

        // Available baselayer
        "baseLayers" => array(
            array("id" => "osm", "name" => "OSM"),
        ),

        // Bing key
        "bingApiKey" => 'your_bing_map_key',

        //Force a locale. If not set it'll set set from the browsers language settings.
        //"locale" => "en_US",

        // Default EPSG when uploading data files. If not set it defaults to 4326.
        "epsg" => "4326",

        // Default encoding when uploading data files. If not set it defaults to UTF8
        "encoding" => "UTF8",

        // Logo
        "loginLogo" => "/assets/images/MapCentia_500.png",

        // If true, low layer sort id puts the layer on top
        "reverseLayerOrder" => false,

        // Trust these IPs
        "trustedAddresses" => array(
        //  "127.0.0.1/32"
        ),

        // Enable Elasticsearch indexing in GUI
        "esIndexingInGui" => true,

        //Show workflow options
        "enableWorkflow" => array(
            "*" => true,
        ),

        // Enable gc2scheduler
        "gc2scheduler" => array(
            "test" => true,
            // Maximum number of scheduler jobs importing at the same time (advisory-lock run slots).
            "maxJobs" => 20,
            // Minimum seconds between two runs of the same job (0 = off); a run inside the window is recorded as skipped.
            "minInterval" => 0,

            // The two switches below turn parts of the scheduler's automatic WFS
            // 2.0.0 paging off for every job in every database, without editing the
            // job rows -- a way to get failing WFS 2.0.0 imports running again.
            // Both are off switches, not defaults: true leaves each job in charge,
            // false overrides it. See app/inc/WfsPaging.php and get.php.

            // false: never send sortBy. A job that already set use_sortby false
            // stays off whichever way this is set.
            "useSortBy" => true,

            // false: no startIndex/count paging at all. The job then fetches the
            // whole GetFeature response in one request and ogr2ogr reads it with
            // GDAL's GML driver instead of GMLAS, which is what a WFS 1.x job has
            // always done, and the run report's downloadType becomes URL.
            // Careful: a WFS with a hard feature limit answers with that many
            // features and no more, so the job succeeds with truncated data. Paging
            // is what guarantees the whole relation.
            "useCount" => true,

            // Forward proxy for imports from the listed source hosts, for
            // providers that only answer clients in their own country or from
            // an allow-listed address. Only a job whose URL host matches goes
            // through the proxy; every other job is fetched directly.
            // url: as libcurl takes it, credentials included.
            // hosts: "wfs.example.dk" (that host), "*.example.dk" (its
            // sub-domains, not example.dk itself) or "*" (every host).
            // Left out or with an empty hosts list: no proxy.
            //"proxy" => array(
            //    "url" => "http://user:secret@proxy.example.dk:3128",
            //    "hosts" => array("wfs.example.dk", "*.example.dk"),
            //),
        ),

        // Allowed origins for CORS
        "AccessControlAllowOrigin" => [
            "*"
        ],

        // Extra hosts a sign-in may send the browser on to (redirect_uri), besides
        // this server's own host, hosts under sessionDomain and the redirect URIs
        // registered on the OAuth client. Host names only, e.g. "app.example.com".
        "redirectUriHosts" => [],

        // Login through an external OpenID provider (e.g. Keycloak). Uncomment and fill in.
        // "openIdConfig" => [
        //     "clientId" => "gc2",                      // client id registered at the provider
        //     "clientSecret" => "change-me",            // server only. When set, the provider button is shown on the sign-in page
        //     // Optional: a separate, confidential provider client for GC2's own sign-in page.
        //     // "clientSecret" is then its secret, and "clientId" can stay a public client
        //     // for logins that run in the browser. Defaults to "clientId".
        //     "brokerClientId" => "gc2-broker",
        //     "label" => "OpenID",                      // text of the sign-in button (default "OpenID")
        //     "metaDataUri" => "https://idp.example.com/realms/example/.well-known/openid-configuration",
        //     "scope" => "openid email profile",        // default
        //     "authUri" => "https://idp.example.com/realms/example/protocol/openid-connect/auth",
        //     "tokenUri" => "https://idp.example.com/realms/example/protocol/openid-connect/token",
        //     "logoutUri" => "https://idp.example.com/realms/example/protocol/openid-connect/logout",
        //     "host" => "https://gc2.example.com",
        //     "redirectUris" => ["https://gc2.example.com/auth/callback"],
        //     // Further provider clients whose tokens the token-exchange grant accepts.
        //     // Without it only "clientId" and "brokerClientId" are accepted.
        //     "trustedClientIds" => ["portal"],
        // ],

        // Meta properties
        "vidiUrl" => "http://127.0.0.1:3000",

    );
    function __construct(){
        // This is the autoload function and include path setting. No need to fiddle with this.
        spl_autoload_register(function ($className) {
            $ds = DIRECTORY_SEPARATOR;
            $dir = App::$param['path'];
            $className = strtr($className, '\\', $ds);
            $file = "{$dir}{$className}.php";
            if (is_readable($file)) {
                require_once $file;
            }
        });
        set_include_path(get_include_path() . PATH_SEPARATOR . App::$param['path'] . PATH_SEPARATOR . App::$param['path'] . "app" . PATH_SEPARATOR . App::$param['path'] . "app/libs/PEAR/");
    }
}
