<?php

namespace app\conf;


/**
 * Connection params should be set through the environment.
 * If set in this file, the environment will be ignored.
 *
 * Environment variables:
 *
 * POSTGRES_HOST=postgis
 * POSTGRES_DB=postgres
 * POSTGRES_USER=gc2
 * POSTGRES_PORT=5432
 * POSTGRES_PASSWORD=1234
 * POSTGRES_PGBOUNCER=false
 *
 * MapServer and QGIS Server can read layers through another connection than the rest of GC2:
 * a PgBouncer (MapServer connects once per layer per map request, so cheap
 * connections matter) or a read replica. Every setting is optional and falls
 * back to the one above, so with none of them MapServer uses the normal
 * connection. The database is always the request's own.
 *
 * MAPSERVER_POSTGRES_HOST=pgbouncer
 * MAPSERVER_POSTGRES_PORT=6432
 * MAPSERVER_POSTGRES_USER=
 * MAPSERVER_POSTGRES_PASSWORD=
 * MAPSERVER_POSTGRES_PGBOUNCER=true   (the target is a PgBouncer)
 * MAPSERVER_POSTGRES_PERSISTENT=       (MapServer processes keep their connection
 *                                      open; defaults to on with PGBOUNCER=true)
 *
 * With a persistent connection every MapServer process holds one connection per
 * database it draws from. Run the PgBouncer in transaction mode, where that is
 * free; behind a session-mode pooler or straight to PostgreSQL, set
 * PERSISTENT=false unless (FastCGI processes) x (databases) fits in the pool.
 *
 * Existing mapfiles and QGIS project files keep the connection they were written
 * with until they are regenerated. GC2's own connection must stay a direct one: the scheduler
 * needs real sessions and refuses to run through a pooler.
 *
 * Class Connection
 * @package app\conf
 */
class Connection
{
    /**
     * @var array<string|bool>
     */
    static $param = array(
//        "postgishost" => "POSTGISHOST_CONFIGURATION",
//        "postgisdb" => "POSTGISDB_CONFIGURATION",
//        "postgisuser" => "POSTGISUSER_CONFIGURATION",
//        "postgisport" => "POSTGISPORT_CONFIGURATION",
//        "postgispw" => "POSTGISPW_CONFIGURATION",
//        "pgbouncer" => PGBOUNCER_CONFIGURATION,
//        "mapserver" => [
//            "host" => "pgbouncer",
//            "port" => "6432",
//            "pgbouncer" => true,
//        ],
    );
}