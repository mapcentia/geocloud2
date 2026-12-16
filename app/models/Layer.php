<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\models;

use app\conf\App;
use app\exceptions\GC2Exception;
use app\inc\Cache;
use app\inc\Connection;
use app\inc\Globals;
use app\inc\Session;
use PDO;
use PDOStatement;
use PDOException;
use Phpfastcache\Exceptions\PhpfastcacheInvalidArgumentException;
use Phpfastcache\Exceptions\PhpfastcacheLogicException;
use Psr\Cache\InvalidArgumentException;
use Throwable;


/**
 * Class Layer
 * @package app\models
 */
class Layer extends Table
{
    /** Column settings in fieldconf that are on/off. "querable" is handled on its own (exposed as queryable). */
    public const array FIELD_FLAGS = ['mouseover', 'searchable', 'filter', 'not_exportable', 'autocomplete', 'conflict', 'link', 'ignore', 'image'];

    /** Column settings in fieldconf that are text. */
    public const array FIELD_TEXTS = ['content', 'linkprefix', 'linksuffix', 'template'];

    /**
     * getAll() fetches the catalog facts of the schemas it lists in one go when it lists at
     * least this many relations. Below it, the per-relation lookups are cheaper than reading
     * whole schemas.
     */
    private const int PRELOAD_MIN_RELATIONS = 10;

    function __construct(public ?Connection $connection = null)
    {
        parent::__construct(table: "settings.geometry_columns_view", connection: $this->connection);
    }

    /**
     *
     * @throws InvalidArgumentException
     */
    private function clearCacheOnSchemaChanges(): void
    {
        $patterns = [
            $this->postgisdb . '*_meta_*',
            $this->postgisdb . '*_geometryColumns',
            // Mapcache::schemaLayers() caches which layers a schema has, and that
            // list decides what a merged per-schema tileset is authorized against.
            // Leaving it stale means a layer just added to the schema is drawn into
            // that tileset for up to the cache's lifetime without its privileges
            // being checked.
            $this->postgisdb . '_mapcacheSchemaLayers_*',
            // Legends (v1 and v4) are cached per layer. A layer update can change what a
            // legend shows: classes, title, or the switch to a QGIS/external WMS source.
            $this->postgisdb . '*_legend_*',
        ];
        Cache::deleteByPatterns($patterns);
    }

    /**
     *
     * @throws InvalidArgumentException
     */
    private function clearCacheOfColumns($relName): void
    {
        $patterns = [
            $this->postgisdb . '_' . md5($relName) . '_columns',
        ];
        Cache::deleteByPatterns($patterns);
    }

    /**
     * @param string $schema The schema in which the table resides.
     * @param string $table The name of the table to retrieve geometry columns from.
     * @return array The list of geometry columns from the specified table.
     * @throws PDOException
     */
    public function getGeometryColumnsFromTable(string $schema, string $table): array
    {
        return $this->selectColumnsOfRelation($schema, $table, 'f_geometry_column')->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * The layer rows of one relation, through settings.getColumns(): it applies the
     * condition inside each half of settings.geometry_columns_view, where a filter on the
     * view itself has it built for the whole database first.
     *
     * @param string $select the select list, a trusted constant
     */
    private function selectColumnsOfRelation(string $schema, string $table, string $select): PDOStatement
    {
        $s = self::sqlLiteral($schema);
        $t = self::sqlLiteral($table);
        return $this->selectColumnsWhere("f_table_schema = $s AND f_table_name = $t", "r_table_schema = $s AND r_table_name = $t", select: $select);
    }

    /**
     * @param string $schema
     * @param string $table
     * @return array
     * @throws PDOException
     */
    public function getPrivilegesAsArray(string $schema, string $table): array
    {
        $privileges = $this->selectColumnsOfRelation($schema, $table, 'distinct privileges')->fetchAll(PDO::FETCH_COLUMN);
        $response = [];
        $p = [];
        foreach ($privileges as $privilege) {
            $p = json_decode($privilege, true);
        }
        foreach ($p as $k => $v) {
            $response[] = ['subuser' => $k, 'privilege' => $v];
        }
        return $response;
    }

    /**
     * @param string $_key_
     * @param string $column
     * @return string|null
     * @throws PDOException
     * @throws Throwable
     */
    public function getValueFromKey(string $_key_, string $column): ?string
    {
        $split = explode(".", $_key_);
        $schema = $split[0];
        $table = $split[1];
        $geom = $split[2];

        // Case 1: We are looking for the columns represented in the _key_ itself
        // The geometry column is the last part of the _key_, return the split value
        if ($column === 'f_geometry_column') {
            return $geom;
        }
        // The table name is the second part of the _key_, return the split value
        if ($column === 'f_table_name') {
            return $table;
        }
        // The table schema is the first part of the _key_, return the split value
        if ($column === 'f_table_schema') {
            return $schema;
        }

        // Case 2: We are looking for a column that only exists in the view
        $viewColumns = ["coord_dimension", "srid", "type", "_key_"]; // _key_ is added to the list in order to check for relevancy.
        $columnEsc = str_replace('"', '""', $column);

        if (in_array($column, $viewColumns)) {
            // Escape values by doubling single quotes (PostgreSQL string escape)
            $schemaEsc = str_replace("'", "''", $schema);
            $tableEsc = str_replace("'", "''", $table);
            $geomEsc = str_replace("'", "''", $geom);
            // Escape column identifier by doubling double quotes
            $sql = "SELECT \"$columnEsc\" FROM settings.getColumns('f_table_schema = ''$schemaEsc'' AND f_table_name = ''$tableEsc'' AND f_geometry_column = ''$geomEsc''', 'r_table_schema = ''$schemaEsc'' AND r_table_name = ''$tableEsc'' AND r_raster_column = ''$geomEsc''')";
            $res = $this->prepare($sql);
            $this->execute($res);

        } else {
            // Case 3: We are looking for columns that exist in the table, lets look in that instead. Only get the specific column requested.
            $sql = "SELECT \"$columnEsc\" FROM settings.geometry_columns_join where _key_ = :key";
            $res = $this->prepare($sql);
            $this->execute($res, [
                ':key' => $_key_,
            ]);
        }
        $row = $this->fetchRow($res);
        return $row[$column] ?? null;
    }

    /**
     * Retrieves all available metadata and configuration for the specified database,
     * applying filters and restrictions based on the parameters provided.
     *
     * @param string $db The name of the database to retrieve metadata from.
     * @param bool|null $auth Indicates whether authentication restrictions should be applied.
     * @param string|null $query An optional query string to filter results (e.g., schemata, layers, or tags).
     * @param bool|null $includeExtent Whether to include the spatial extent of layers in the response.
     * @param bool|null $parse Determines if the results should be parsed before returning.
     * @param bool|null $es Indicates if connection to ElasticSearch should be checked.
     * @param bool|null $lookupForeignTables Whether foreign table lookups should be performed.
     * @param array|null $jwt Optional JWT for user-specific access restrictions.
     * @param bool $restriction If true, applies additional access restrictions.
     * @return array                            The metadata and configurations for the database, including cache, schema, layers, and other relevant information.
     * @throws GC2Exception                     Thrown if authentication or authorization fails.
     * @throws PDOException                     If an error occurs during database interaction.
     * @throws PhpfastcacheLogicException       If an issue arises when handling cached responses.
     */
    public function getAll(string $db, ?bool $auth, ?string $query = null, ?bool $includeExtent = false, ?bool $parse = false, ?bool $es = false, ?bool $lookupForeignTables = true, ?array $jwt = null, bool $restriction = true, bool $includeIgnored = false): array
    {
        // If user is signed in with another user than the requested,
        // when consider the user as not signed in.
        if ($auth && (Session::isAuth() && $db != Session::getDatabase())) {
            throw new GC2Exception("User is not authorized to access this database", 401, null, "USER_NOT_AUTHORIZED");
        }

        $cacheType = "meta";
        $cacheId = $this->postgisdb . "_" . Session::getUser() . "_" . $cacheType . "_" . md5($query . "_" . "(int)$auth" . "_" . (int)$includeExtent . "_" . (int)$parse . "_" . (int)$es) . "_" . ($restriction ? 'restriction' : 'notRestriction') . ($includeIgnored ? '_withIgnored' : '');

        $CachedString = Cache::getItem($cacheId);

        if ($CachedString != null && $CachedString->isHit()) {
            $data = $CachedString->get();
            $response = $data;
            try {
                $response["cache"]["hit"] = $CachedString->getCreationDate();
                $response["cache"]["tags"] = $CachedString->getTags();
            } catch (PhpfastcacheLogicException $exception) {
                $response["cache"] = $exception->getMessage();
            }
            $response["cache"]["signature"] = md5(serialize($data));
            return $response;
        } else {
            $response = [];
            $schemata = [];
            $layers = [];
            $tags = [];
            $sqls = [];

            if ($query) {
                foreach (explode(",", $query) as $part) {
                    // Check for schema qualified rels
                    if (sizeof(explode(".", $part)) > 1) {
                        $layers[] = $part;

                    } // Check for tags
                    elseif (sizeof(explode(":", $part)) > 1 && explode(":", $part)[0] == "tag") {
                        $tags[] = explode(":", $part)[1];
                    } else {
                        $schemata[] = $part;

                    }
                }
            }

            // settings.getColumns() runs its two arguments as SQL conditions. They are passed as
            // bound parameters, and every name from the query goes in as a quoted literal.
            $where = $auth ?
                "(authentication<>'foo' OR authentication is NULL)" :
                "(authentication='Write' OR authentication='None')";
            $case = "CASE WHEN ((layergroup = '' OR layergroup IS NULL) AND baselayer != true) THEN 9999999 else sort_id END";
            $params = [];
            $call = function (string $g, string $r) use (&$params, $case): string {
                $n = count($params) / 2;
                $params["g$n"] = $g;
                $params["r$n"] = $r;
                return "(SELECT *, ($case) as sort FROM settings.getColumns(:g$n, :r$n))";
            };

            if (sizeof($schemata) > 0) {
                $schemaStr = implode(",", array_map([self::class, 'sqlLiteral'], $schemata));
                $sqls[] = $call("f_table_schema in ($schemaStr) AND $where", "raster_columns.r_table_schema in ($schemaStr) AND $where");
            }

            if (sizeof($layers) > 0) {
                foreach ($layers as $layer) {
                    $split = explode(".", $layer);
                    $s0 = self::sqlLiteral($split[0]);
                    $s1 = self::sqlLiteral($split[1]);
                    $sqls[] = $call("f_table_schema = $s0 AND f_table_name = $s1 AND $where", "raster_columns.r_table_schema = $s0 AND raster_columns.r_table_name = $s1 AND $where");
                }
            }

            if (sizeof($tags) > 0) {
                foreach ($tags as $tag) {
                    $tagLit = self::sqlLiteral(urldecode($tag));
                    $sqls[] = $call("tags ? $tagLit AND $where", "tags ? $tagLit AND $where");
                }
            }

            if (sizeof($schemata) == 0 && sizeof($layers) == 0 && sizeof($tags) == 0) {
                $sqls[] = $call($where, $where);
            }

            $sql = implode(" UNION ALL ", $sqls);

            $res = $this->prepare($sql);
            $this->execute($res, $params);

            // The lookups below are per relation. For more than a handful of relations they
            // are fetched once per schema instead.
            $rows = $this->fetchAll($res, 'assoc');
            $relations = [];
            foreach ($rows as $row) {
                $relations[$row['f_table_schema']][$row['f_table_name']] = true;
            }
            if (array_sum(array_map('count', $relations)) >= self::PRELOAD_MIN_RELATIONS) {
                $this->preloadSchemas(array_keys($relations));
            }
            try {

                // Check if Es is online. Only asked when the caller wants to know what is indexed:
                // an unreachable host costs the whole timeout.
                // =====================
                $esOnline = false;
                if ($es) {
                    $split = explode(":", App::$param['esHost'] ?? '' ?: "http://127.0.0.1");
                    if (!empty($split[2])) {
                        $port = $split[2];
                    } else {
                        $port = "9200";
                    }
                    $esUrl = $split[0] . ":" . $split[1] . ":" . $port;
                    $ch = curl_init($esUrl);
                    curl_setopt($ch, CURLOPT_HEADER, true);    // we want headers
                    curl_setopt($ch, CURLOPT_NOBODY, true);    // we don't need body
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
                    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 500);
                    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 500);
                    curl_exec($ch);
                    $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if ($httpcode == "200") {
                        $esOnline = true;
                    }
                }

                foreach ($rows as $row) {
                    // TODO Here check privileges and continue loop if user doesn't has access
                    //if (isset($_SESSION) && $_SESSION["subuser"]) {
                    //    $privileges = (array)json_decode($row["privileges"]);
                    //}

                    $arr = array();
                    $schema = $row['f_table_schema'];
                    $rel = $row['f_table_schema'] . "." . $row['f_table_name'];
                    $primeryKey = $this->getPrimeryKey($rel); // Is cached
                    $resVersioning = $this->doesColumnExist($rel, "gc2_version_gid");
                    $relType = $this->isTableOrView($rel)['data'];
                    $versioning = $resVersioning["exists"];
                    $extent = null;
                    if ($row['type'] != "RASTER" && $includeExtent) {
                        $srsTmp = "3857";
                        $sqls = "SELECT ST_Xmin(ST_Extent(public.ST_Transform(\"" . $row['f_geometry_column'] . "\",$srsTmp))) AS xmin,ST_Xmax(ST_Extent(public.ST_Transform(\"" . $row['f_geometry_column'] . "\",$srsTmp))) AS xmax, ST_Ymin(ST_Extent(public.ST_Transform(\"" . $row['f_geometry_column'] . "\",$srsTmp))) AS ymin,ST_Ymax(ST_Extent(public.ST_Transform(\"" . $row['f_geometry_column'] . "\",$srsTmp))) AS ymax  FROM {$row['f_table_schema']}.{$row['f_table_name']}";
                        $resExtent = $this->prepare($sqls);
                        $this->execute($resExtent);
                        $extent = $this->fetchRow($resExtent);
                    }
                    $restrictions = [];
                    foreach ($row as $key => $value) {
                        // Set empty strings to NULL
                        $value = $value == "" ? null : $value;
                        if ($key == "type" && $value == "GEOMETRY") {
                            $def = isset($row['def']) ? json_decode($row['def'], true) : [];
                            if (isset($def['geotype']) && $def['geotype'] != "Default") {
                                $value = "MULTI" . $def['geotype'];
                            }
                        }
                        if ($key == "fieldconf" && ($value)) {
                            $obj = json_decode($value, true);
                            if (is_array($obj)) {
                                foreach ($obj as $k => $val) {
                                    $props = null;
                                    if (!empty($val["properties"])) {
                                        $props = json_decode($val["properties"]);
                                    }
                                    // We check if JSON is written with single quotes
                                    if ($props == null && !empty($val["properties"])) {
                                        $props = json_decode(str_replace("'", "\"", $val["properties"]));
                                    }
                                    // An entry need not carry "properties" at all.
                                    if (($val["properties"] ?? null) == "*") {
                                        $restrictions[$k] = "*";
                                    } elseif (is_object($props) || is_array($props)) {
                                        $restrictions[$k] = $props;
                                    }

                                }
                                $value = json_encode($obj);
                            } else {
                                $value = null;
                            }
                        }
                        if ($parse) {
                            if (
                                ($key == "elasticsearch" ||
                                    $key == "fieldconf" ||
                                    $key == "def" ||
                                    $key == "class" ||
                                    $key == "classwizard" ||
                                    $key == "meta" ||
                                    $key == "tags" ||
                                    $key == "privileges"
                                ) && ($value)
                            ) {
                                $value = json_decode($value);
                            }
                        }
                        if ($key == "f_table_abstract") {
                            $value = $this->getTableComment($row['f_table_schema'], $row['f_table_name']) ?? $row['f_table_abstract'];
                        }
                        $arr = $this->array_push_assoc($arr, $key, $value);

                    }
                    $arr = $this->array_push_assoc($arr, "pkey", $primeryKey['attname']);

                    $arr = $this->array_push_assoc($arr, "versioning", $versioning);

                    $arr = $this->array_push_assoc($arr, "rel_type", $relType);

                    if ($includeExtent) {
                        $arr = $this->array_push_assoc($arr, "extent", $extent);
                    }
                    // Is indexed?
                    if ($es && $esOnline) {
                        $type = $row['f_table_name'];
                        if (mb_substr($type, 0, 1, 'utf-8') == "_") {
                            $type = "a" . $type;
                        }
                        $url = $esUrl . "/{$this->postgisdb}_{$row['f_table_schema']}_$type/_mapping/";
                        $ch = curl_init($url);
                        curl_setopt($ch, CURLOPT_HEADER, true);    // we want headers
                        curl_setopt($ch, CURLOPT_NOBODY, true);    // we don't need body
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
                        curl_setopt($ch, CURLOPT_TIMEOUT_MS, 500);
                        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 500);
                        curl_exec($ch);
                        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        curl_close($ch);
                        if ($httpcode == "200") {
                            $arr = $this->array_push_assoc($arr, "indexed_in_es", true);
                            // Get mapping
                            $url = "$esUrl/{$this->postgisdb}_{$row['f_table_schema']}_$type/_mapping/$type/";
                            $ch = curl_init($url);
                            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
                            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "GET");
                            curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
                            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 0.1);
                            curl_setopt($ch, CURLOPT_TIMEOUT, 0.1);
                            curl_setopt($ch, CURLOPT_HTTPHEADER, array(
                                'Authorization: Basic ZWxhc3RpYzpjaGFuZ2VtZQ==',
                            ));
                            $output = curl_exec($ch);
                            curl_close($ch);
                            if ($parse) {
                                $output = json_decode($output, true);
                            }
                            $arr = $this->array_push_assoc($arr, "es_mapping", $output);

                            // Set type name
                            if (mb_substr($type, 0, 1, 'utf-8') == "_") {
                                $typeName = "a" . $type;
                            } else {
                                $typeName = $type;
                            }
                            $arr = $this->array_push_assoc($arr, "es_type_name", $typeName);


                        } else {
                            $arr = $this->array_push_assoc($arr, "indexed_in_es", false);
                        }
                    } else {
                        $arr = $this->array_push_assoc($arr, "indexed_in_es", null);
                    }

                    // Restrictions
                    // Cached
                    if (is_object($arr["fieldconf"])) {
                        $fieldConf = json_decode(json_encode($arr["fieldconf"]), true);
                    } elseif (!empty($arr["fieldconf"])) {
                        $fieldConf = json_decode($arr["fieldconf"], true);
                    } else {
                        $fieldConf = [];
                    }
                    $fields = $this->getMetaData($rel, false, $restriction, $restrictions, null, true, $lookupForeignTables);

                    foreach ($fields as $key => $field) {
                        $conf = $fieldConf[$key] ?? [];
                        // If column comment is empty, we output from field conf
                        if (empty($field['comment'])) {
                            $fields[$key]['comment'] = $conf['desc'] ?? null;
                        }
                        $fields[$key]['alias'] = $conf['alias'] ?? null;
                        $fields[$key]['queryable'] = (bool)($conf['querable'] ?? false);
                        $fields[$key]['sort_id'] = $conf['sort_id'] ?? null;
                        $fields[$key]['desc'] = $conf['desc'] ?? null;
                        $fields[$key]['properties'] = self::decodeFieldProperties($conf['properties'] ?? null);
                        // The rest of the column settings (the old GUI's structure editor)
                        foreach (self::FIELD_FLAGS as $flag) {
                            $fields[$key][$flag] = !empty($conf[$flag]);
                        }
                        foreach (self::FIELD_TEXTS as $text) {
                            $fields[$key][$text] = isset($conf[$text]) && $conf[$text] !== '' ? (string)$conf[$text] : null;
                        }
                        // restriction ??
                    }

                    // Sort fields
                    uksort($fields, function ($a, $b) use ($fieldConf) {
                        if (isset($fieldConf[$a]) && isset($fieldConf[$b])) {
                            // An entry can exist without sort_id; (int)null is 0 either way.
                            $sortIdA = (int)($fieldConf[$a]['sort_id'] ?? 0);
                            $sortIdB = (int)($fieldConf[$b]['sort_id'] ?? 0);
                            return $sortIdA - $sortIdB;
                        }
                        return 0;
                    });
                    // Filter out ignored fields. A caller that manages the settings asks to keep them:
                    // a column that is left out here could never have its "ignore" switched off again.
                    if (!$includeIgnored) {
                        $fields = array_filter($fields, function ($item, $key) use (&$fieldConf) {
                            if (empty($fieldConf[$key]['ignore'])) {
                                return true;
                            }
                            return false;
                        }, ARRAY_FILTER_USE_BOTH);
                    }
                    $arr = $this->array_push_assoc($arr, "fields", $fields);

                    // References
                    if (!empty($row["meta"]) &&
                        json_decode($row["meta"]) &&
                        isset(json_decode($row["meta"], true)["referenced_by"]) &&
                        json_decode($row["meta"], true)["referenced_by"]
                    ) {
                        $refBy = json_decode(json_decode($row["meta"], true)["referenced_by"], true);
                        $arr = $this->array_push_assoc($arr, "children", $refBy);
                    } else {
                        // Cached
                        $children = $this->getChildTables($row["f_table_schema"], $row["f_table_name"])["data"] ?? null;
                        $arr = $this->array_push_assoc($arr, "children", !empty($children) ? $children : null);
                    }

                    // If session is sub-user, we always check privileges
                    $subUser = $_SESSION["subuser"] ?? !($jwt['superUser'] ?? true);
                    $userName = $_SESSION["screen_name"] ?? $jwt['uid'] ?? null;
                    $userGroup = $_SESSION["usergroup"] ?? $jwt['userGroup'] ?? null;

                    if ($subUser) {
                        $privileges = (array)json_decode($row["privileges"]);
                        $authorization = new Authorization(connection: $this->connection);
                        $privilege = $authorization->extractHighestPrivilege($privileges, $userName, $userGroup);
                        $isOwner = $authorization->isOwner($userName, $userGroup, $schema ?? $this->postgisschema);
                        $hasNone = $privilege === "none";
                        if (!$hasNone || $isOwner) {
                            $response['data'][] = $arr;
                            // Always add layers with Write and None.
                        } elseif ($row["authentication"] == "None" || $row["authentication"] == "Write") {
                            $response['data'][] = $arr;
                        }
                    } else {
                        $response['data'][] = $arr;
                    }
                }
            } finally {
                $this->clearPreloaded();
            }
            $response['data'] = $response['data'] ?? array();

            // Remove dups
            $response['data'] = array_unique($response['data'], SORT_REGULAR);

            // Reindex array
            $response['data'] = array_values($response['data']);

            // Resort data, because a mix of schema and tags search will not be sorted right
            usort($response['data'], function ($a, $b) {
                if ($a['sort_id'] === $b['sort_id']) {
                    $a['f_table_name'] = strtolower($a['f_table_title'] ?? $a['f_table_name']);
                    $b['f_table_name'] = strtolower($b['f_table_title'] ?? $b['f_table_name']);
                    if (App::$param["reverseLayerOrder"]) {
                        return $a['f_table_name'] <=> $b['f_table_name'];
                    } else {
                        return $b['f_table_name'] <=> $a['f_table_name'];
                    }
                }
                return $a['sort_id'] <=> $b['sort_id'];
            });

            if (App::$param["reverseLayerOrder"]) {
                $response['data'] = array_reverse($response['data']);
            }
            $response['auth'] = $auth ?: false;
            $response['success'] = true;
            $response['message'] = "geometry_columns_view fetched";
            $CachedString->set($response)->expiresAfter(Globals::$cacheTtl);//in seconds, also accepts Datetime
            Cache::save($CachedString);
            $response["cache"]["hit"] = false;
        }
        return $response;
    }

    /**
     * A column's stored "properties" as a value: "*" (all distinct values) as it is, else the
     * decoded JSON list or object. The old GUI stores what was typed, so JSON written with
     * single quotes is read too. Anything else is null.
     */
    public static function decodeFieldProperties(mixed $stored): string|array|null
    {
        if (is_array($stored)) {
            return $stored;
        }
        if (!is_string($stored) || trim($stored) === '') {
            return null;
        }
        if (trim($stored) === '*') {
            return '*';
        }
        $value = json_decode($stored, true) ?? json_decode(str_replace("'", '"', $stored), true);
        return is_array($value) ? $value : null;
    }

    /**
     * @param string $_key_
     * @return array
     * @throws PhpfastcacheInvalidArgumentException
     * @throws GC2Exception
     */
    public function getElasticsearchMapping(string $_key_, bool $modern = false): array
    {
        $elasticsearch = new Elasticsearch();
        $response['success'] = true;
        $response['message'] = "Map loaded";

        $arr = [];
        $keySplit = explode(".", $_key_);
        $table = new Table($keySplit[0] . "." . $keySplit[1], false);
        $elasticsearchArr = (array)json_decode($this->getGeometryColumns($keySplit[0] . "." . $keySplit[1], "elasticsearch"));
        foreach ($table->metaData as $key => $value) {
            $esType = $elasticsearch->mapPg2EsType($value['type'], !empty($value['geom_type']) && $value['geom_type'] == "POINT", $modern, $value['full_type'] ?? null);
            $arr = $this->array_push_assoc($arr, "id", $key);
            $arr = $this->array_push_assoc($arr, "column", $key);
            $arr = $this->array_push_assoc($arr, "elasticsearchtype", $elasticsearchArr[$key]->elasticsearchtype ?? $esType["type"]);
            $arr = $this->array_push_assoc($arr, "format", $elasticsearchArr[$key]->format ?? $esType["format"] ?? "");
            $arr = $this->array_push_assoc($arr, "index", $elasticsearchArr[$key]->index);
            $arr = $this->array_push_assoc($arr, "analyzer", $elasticsearchArr[$key]->analyzer ?? null);
            $arr = $this->array_push_assoc($arr, "index_analyzer", $elasticsearchArr[$key]->index_analyzer ?? null);
            $arr = $this->array_push_assoc($arr, "search_analyzer", $elasticsearchArr[$key]->search_analyzer ?? null);
            $arr = $this->array_push_assoc($arr, "boost", $elasticsearchArr[$key]->boost ?? null);
            $arr = $this->array_push_assoc($arr, "null_value", $elasticsearchArr[$key]->null_value ?? null);
            $arr = $this->array_push_assoc($arr, "fielddata", $elasticsearchArr[$key]->fielddata ?? null);
            if ($value['typeObj']['type'] == "decimal") {
                $arr = $this->array_push_assoc($arr, "type", "{$value['typeObj']['type']} ({$value['typeObj']['precision']} {$value['typeObj']['scale']})");
            } else {
                $arr = $this->array_push_assoc($arr, "type", "{$value['typeObj']['type']}");
            }
            // Preserve additional per-column config keys (modern mapping params such
            // as fields/normalizer/doc_values) so they survive to createMapFromTable.
            // Additive: legacy configs have none of these, so their rows are unchanged.
            foreach ((array)($elasticsearchArr[$key] ?? []) as $extraKey => $extraVal) {
                if (!array_key_exists($extraKey, $arr)) {
                    $arr = $this->array_push_assoc($arr, $extraKey, $extraVal);
                }
            }
            $response['data'][] = $arr;
        }
        return $response;
    }

    /**
     * @param $data
     * @param $_key_
     * @return array
     * @throws PhpfastcacheInvalidArgumentException|InvalidArgumentException|GC2Exception
     */
    public function updateElasticsearchMapping($data, $_key_): array
    {
        $this->clearCacheOnSchemaChanges();
        $table = new Table("settings.geometry_columns_join");
        $data = $table->makeArray($data);
        $elasticsearchArr = (array)json_decode($this->getValueFromKey($_key_, "elasticsearch"));
        foreach ($data as $value) {
            //$safeColumn = self::toAscii($value->column, array(), "_");
            $safeColumn = $value->column;
            if ($value->id != $value->column && ($value->column) && ($value->id)) {
                unset($elasticsearchArr[$value->id]);
            }
            $elasticsearchArr[$safeColumn] = $value;
        }
        $conf['elasticsearch'] = json_encode($elasticsearchArr);
        $conf['_key_'] = $_key_;
        $table->updateRecord($conf, "_key_");
        $response['success'] = true;
        $response['message'] = "Map updated";
        return $response;
    }

    /**
     * Helper method
     * @param $array array
     * @param $key string
     * @param $value mixed
     * @return array
     */
    private function array_push_assoc(array $array, string $key, mixed $value): array
    {
        $array[$key] = $value;
        return $array;
    }

    /**
     * Renames a database table to a new specified name.
     *
     * @param string $tableName The current name of the table, including the schema (e.g., "schema.table").
     * @param string $newTableName The desired new name of the table.
     * @return array<string, mixed> Returns an array containing the success status, a message, and the new table name.
     * @throws GC2Exception|InvalidArgumentException If the rename operation or any related query execution fails due to a database error.
     */
    public function rename(string $tableName, string $newTableName): array
    {
        $this->clearCacheOnSchemaChanges();
        $split = explode(".", $tableName);
        $newName = self::toAscii($newTableName, [], "_");
        if (is_numeric(mb_substr($newName, 0, 1, 'utf-8'))) {
            $newName = "_" . $newName;
        }
        $s0 = self::sqlLiteral($split[0]);
        $s1 = self::sqlLiteral($split[1]);
        $res = $this->prepare("SELECT * FROM settings.getColumns(:g, :r) ORDER BY sort_id");
        try {
            $this->execute($res, ['g' => "f_table_schema=$s0 AND f_table_name=$s1", 'r' => "r_table_schema=$s0 AND r_table_name=$s1"]);
            while ($row = $this->fetchRow($res)) {
                $query = "UPDATE settings.geometry_columns_join SET _key_ = '{$row['f_table_schema']}.$newName.{$row['f_geometry_column']}' WHERE _key_ ='{$row['f_table_schema']}.{$row['f_table_name']}.{$row['f_geometry_column']}'";
                $resUpdate = $this->prepare($query);
                try {
                    $this->execute($resUpdate);
                } catch (PDOException $e) {
                    throw new GC2Exception($e->getMessage(), 400, null);
                }
            }
            $sql = "ALTER TABLE " . $this->doubleQuoteQualifiedName($tableName) . " RENAME TO $newName";
            $res = $this->prepare($sql);
            try {
                $this->execute($res);
            } catch (PDOException $e) {
                throw new GC2Exception($e->getMessage(), 400, null);
            }
        } catch (PDOException $e) {
            throw new GC2Exception($e->getMessage(), 400, null);
        }
        $response['success'] = true;
        $response['message'] = "Layer renamed";
        $response['name'] = $newName;
        return $response;
    }

    /**
     * Updates the schema of the specified tables and performs necessary data migrations.
     *
     * @param array<string> $tables List of fully qualified table names to move, in the format "schema.table".
     * @param string $schema The target schema to which the tables should be moved.
     * @return array<string, mixed> An array containing the success status and a message.
     * @throws PhpfastcacheInvalidArgumentException|InvalidArgumentException
     */
    public function setSchema(array $tables, string $schema): array
    {
        $this->clearCacheOnSchemaChanges();
        foreach ($tables as $table) {
            $bits = explode(".", $table);
            $s0 = self::sqlLiteral($bits[0]);
            $s1 = self::sqlLiteral($bits[1]);
            $res = $this->selectColumnsWhere("f_table_schema=$s0 AND f_table_name=$s1", "r_table_schema=$s0 AND r_table_name=$s1", "ORDER BY sort_id");
            while ($row = $this->fetchRow($res)) {
                // First, delete keys from destination schema if they exist
                $query = "DELETE FROM settings.geometry_columns_join WHERE _key_ = '$schema.$bits[1].{$row['f_geometry_column']}'";
                $resDelete = $this->prepare($query);
                $this->execute($resDelete);
                $query = "UPDATE settings.geometry_columns_join SET _key_ = '$schema.$bits[1].{$row['f_geometry_column']}' WHERE _key_ ='$bits[0].$bits[1].{$row['f_geometry_column']}'";
                $resUpdate = $this->prepare($query);
                $this->execute($resUpdate);
            }
            $query = "ALTER TABLE " . $this->doubleQuoteQualifiedName($table) . " SET SCHEMA $schema";
            $res = $this->prepare($query);
            $this->execute($res);
        }
        $response['success'] = true;
        $response['message'] = sizeof($tables) . " tables moved to $schema";
        return $response;
    }

    /**
     * Deletes the specified tables or views from the schema.
     *
     * @param array<string> $tables An array of table or view names to be deleted.
     * @return array<string, mixed> An associative array containing the success status and a message.
     * @throws GC2Exception|InvalidArgumentException
     */
    public function delete(array $tables): array
    {
        $this->clearCacheOnSchemaChanges();
        $response = [];
        $this->begin();
        foreach ($tables as $table) {
            $check = $this->isTableOrView($table);
            $type = $check["data"];
            $query = "DROP $type " . $this->doubleQuoteQualifiedName($table) . " CASCADE";
            $res = $this->prepare($query);
            $this->execute($res);
        }
        $this->commit();
        $response['success'] = true;
        $response['message'] = sizeof($tables) . " tables deleted";
        return $response;
    }

    /**
     * @param string $_key_ The key used to fetch privileges, potentially modified based on configuration settings.
     * @return array<string, mixed> An associative array containing success flag, privileges data, and optional message.
     */
    public function getPrivileges(string $_key_): array
    {
        $privileges = json_decode($this->getValueFromKey($_key_, "privileges") ?: "{}");
        if (!empty(Session::get())) {
            $arr = Session::getByKey('subusers');
        } else {
            $arr = [];
            foreach ((array)$privileges as $key => $value) {
                $arr[] = $key;
            }
        }
        foreach ($arr as $subuser) {
            $privileges->$subuser = $privileges->$subuser ?? "none";
            if ($subuser != $this->schema) {
                $response['data'][] = array("subuser" => $subuser, "privileges" => $privileges->$subuser, "group" => Session::getByKey("usergroups")[$subuser]);
            }
        }
        if (!isset($response['data'])) {
            $response['data'] = [];
        }
        $response['success'] = true;
        $response['message'] = "Privileges fetched";
        return $response;
    }

    /**
     * @param object $data
     * @param Table|null $table
     * @return array
     * @throws GC2Exception
     * @throws InvalidArgumentException
     */
    public function updatePrivileges(object $data, ?Table $table = null): array
    {
        new User($data->subuser)->doesUserExist();
        $this->clearCacheOnSchemaChanges();
        $LayerKeys = explode(',', $data->_key_);
        foreach ($LayerKeys as $layerKey) {
            $this->clearCacheOfColumns(explode(".", $layerKey)[0] . "." . explode(".", $layerKey)[1]);
            $table = $table ?? new Table("settings.geometry_columns_join");
            $split = explode(".", $layerKey);
            $geomCols = $this->getGeometryColumnsFromTable($split[0], $split[1]);
            if (sizeof($geomCols) == 0) {
                throw new GC2Exception('columns not found');
            }
            foreach ($geomCols as $geomCol) {
                $key = $split[0] . '.' . $split[1] . '.' . $geomCol;
                $jsonStr = $this->getValueFromKey($key, "privileges");
                $privilege = !empty($jsonStr) ? json_decode($jsonStr, true) : [];
                $privilege[$data->subuser] = $data->privileges;
                $privileges['privileges'] = json_encode($privilege);
                $privileges['_key_'] = $key;
                $table->updateRecord($privileges, "_key_");
            }
        }
        $response['success'] = true;
        $response['message'] = "Privileges updates";
        return $response;
    }

    /**
     * @throws PDOException|InvalidArgumentException|GC2Exception
     * @throws Throwable
     */
    public function setPrivilegesOnAll(string $subuser, string $privilege): void
    {
        // Using jsonb_build_object and COALESCE to efficiently update privileges
        new User($subuser)->doesUserExist();
        // Start by clearing the cache on schema changes
        $this->clearCacheOnSchemaChanges();
        // Execute the SQL to update privileges for the specified subuser, but skip writing to the layers that doesnt have to be modified
        $sql = "
            UPDATE settings.geometry_columns_join 
            SET privileges = COALESCE(privileges, '{}'::jsonb) || jsonb_build_object(:subuser, :privilege) 
            WHERE privileges->>:subuser IS DISTINCT FROM :privilege;
        ";
        $res = $this->prepare($sql);
        $this->execute($res, ["subuser" => $subuser, "privilege" => $privilege]);
    }

    /**
     * Updates the last modified timestamp for geometry columns in a specific schema and table.
     *
     * @param string $schema The name of the schema containing the table.
     * @param string $table The name of the table whose geometry columns need to be updated.
     * @return void
     * @throws GC2Exception If no geometry columns are found in the specified table.
     */
    public function updateLastmodified(string $schema, string $table): void
    {
        $date = date('Y-m-d H:i:s');
        $geomCols = $this->getGeometryColumnsFromTable($schema, $table);
        if (sizeof($geomCols) == 0) {
            throw new GC2Exception('columns not found');
        }
        foreach ($geomCols as $geomCol) {
            $k = $schema . '.' . $table . '.' . $geomCol;
            $sql = "UPDATE settings.geometry_columns_join set lastmodified=:date WHERE _key_=:key";
            $res = $this->prepare($sql);
            $this->execute($res, ["date" => $date, "key" => $k]);
        }
    }

    /**
     * @param string $_key_ The key used to retrieve roles from the storage.
     * @return array<string, mixed> An array containing the success status, message, and a list of subuser roles.
     */
    public function getRoles(string $_key_): array
    {
        $roles = json_decode($this->getValueFromKey($_key_, "roles") ?: "{}");
        foreach ($_SESSION['subusers'] as $subuser) {
            $roles->$subuser = $roles->$subuser ?? "none";
            if ($subuser != $this->schema) {
                $response['data'][] = array("subuser" => $subuser, "roles" => $roles->$subuser);
            }
        }
        if (!isset($response['data'])) {
            $response['data'] = array();
        }
        $response['success'] = true;
        $response['message'] = "Roles fetched";
        return $response;
    }

    /**
     * Updates roles for a given key and subuser.
     *
     * @param object $data Data object containing the key, subuser, and roles to update.
     * @return array<string, mixed> Response array with success status and message.
     * @throws InvalidArgumentException
     * @throws GC2Exception
     */
    public function updateRoles(object $data): array
    {
        $this->clearCacheOnSchemaChanges();
        $table = new Table("settings.geometry_columns_join");
        $role = json_decode($this->getValueFromKey($data->_key_, "roles") ?: "{}");
        $role->{$data->subuser} = $data->roles;
        $roles['roles'] = json_encode($role);
        $roles['_key_'] = $data->_key_;
        $table->updateRecord(json_decode(json_encode($roles), true), "_key_");
        $response['success'] = true;
        $response['message'] = "Roles updates";
        return $response;
    }

    /**
     * @throws PDOException
     */
    public function getEstExtent($_key_, $srs = "4326"): array
    {
        $split = explode(".", $_key_);
        $nativeSrs = $this->getGeometryColumns($split[0] . "." . $split[1], "srid");
        $sql = "WITH bb AS (SELECT ST_astext(ST_Transform(ST_setsrid(ST_EstimatedExtent('" . $split[0] . "', '" . $split[1] . "', '" . $split[2] . "')," . $nativeSrs . ")," . $srs . ")) as geom) ";
        $sql .= "SELECT ST_Xmin(ST_Extent(geom)) AS TXMin,ST_Xmax(ST_Extent(geom)) AS TXMax, ST_Ymin(ST_Extent(geom)) AS TYMin,ST_Ymax(ST_Extent(geom)) AS TYMax  FROM bb";
        $res = $this->prepare($sql);
        $this->execute($res);
        $row = $this->fetchRow($res);
        $extent = array("xmin" => $row['txmin'], "ymin" => $row['tymin'], "xmax" => $row['txmax'], "ymax" => $row['tymax']);
        $response['success'] = true;
        $response['extent'] = $extent;
        return $response;
    }

    /**
     * @param string $_key_ The key used to determine the table and schema in the format "schema.table".
     * @return array<string, mixed> An associative array containing a success flag and the count of records from the specified table.
     */
    public function getCount(string $_key_): array
    {
        $split = explode(".", $_key_);
        $sql = "SELECT count(*) AS count FROM " . $split[0] . "." . $split[1];
        $res = $this->prepare($sql);
        $this->execute($res);
        $row = $this->fetchRow($res);
        $count = $row['count'];
        $response['success'] = true;
        $response['count'] = $count;
        return $response;
    }

    /**
     * Copies metadata from a specified source key to multiple target keys in the database.
     *
     * @param string $from The source key from which metadata will be copied.
     * @param object $data An object containing metadata fields and target keys.
     *                     The `fields` property is an array specifying which fields to copy,
     *                     and the `keys` property is an array of target keys.
     * @return array<bool|string> Returns an array indicating success with a boolean value.
     *                            If the operation fails, it includes an error message and a status code.
     * @throws InvalidArgumentException|GC2Exception
     */
    public function copyMeta(string $from, object $data): array
    {
        $this->clearCacheOnSchemaChanges();
        $query = "SELECT * FROM settings.geometry_columns_join WHERE _key_ =:from";
        $res = $this->prepare($query);
        $this->execute($res, array("from" => $from));
        $row = $this->fetchRow($res);
        foreach ($data->keys as $to) {
            $booleanFields = array("editable", "baselayer", "tilecache", "not_querable", "single_tile", "enablesqlfilter", "skipconflict", "enableows");
            foreach ($row as $k => $v) {
                if (in_array($k, $data->fields)) {
                    if (in_array($k, $booleanFields)) {
                        $conf[$k] = $v ?: "0";
                    } else {
                        $conf[$k] = $v;
                    }
                }
            }
            $conf['_key_'] = $to;
            $geometryColumnsObj = new table("settings.geometry_columns_join");
            $res = $geometryColumnsObj->updateRecord($conf, "_key_", true);
            if (!$res["success"]) {
                $response['success'] = false;
                $response['message'] = $res["message"];
                $response['code'] = "406";
                return $response;
            }
        }
        return [
            'success' => true,
        ];
    }

    /**
     * @param string $schema
     * @param string $table
     * @return array<bool|array<string>>
     * @throws PDOException
     */
    public function getRole(string $schema, string $table): array
    {
        $row = $this->getColumns($schema, $table);
        $response['success'] = true;
        $response['data'] = isset($row[0]['roles']) ? json_decode($row[0]['roles'], true) : null;
        return $response;
    }

    /**
     * The tags in use on the relations of the database, each once.
     *
     * A stored value that is not a JSON list is passed over, and so is an entry that is
     * not a string or is blank. The lists are merged as they are, so a tag may hold a comma.
     *
     * @return array<string, mixed> success and data, a list of ["tag" => string]
     */
    public function getTags(): array
    {
        $sql = "SELECT tags FROM settings.geometry_columns_join WHERE tags NOTNULL AND tags <> 'null' AND tags <> '\"null\"'";
        $res = $this->prepare($sql);
        $this->execute($res);
        $tags = [];
        while ($row = $this->fetchRow($res)) {
            $list = json_decode($row["tags"] ?? 'null', true);
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $tag) {
                if (is_string($tag) && trim($tag) !== '') {
                    $tags[$tag] = true;
                }
            }
        }
        $response["data"] = array_map(fn($tag) => ["tag" => (string)$tag], array_keys($tags));
        $response["success"] = true;
        return $response;
    }

    /**
     * @param string $field The database field used for grouping the results.
     * @return array<bool|array<array<string, mixed>>> An array containing the success status and the grouped data retrieved from the database.
     * @throws PDOException
     */
    public function getGroups(string $field): array
    {
        $arr = [];
        $sql = "SELECT $field AS $field FROM settings.geometry_columns_join WHERE $field IS NOT NULL GROUP BY $field";
        $res = $this->prepare($sql);
        $this->execute($res);
        while ($row = $this->fetchRow($res)) {
            $arr[] = array("group" => $row[$field]);
        }
        $response['success'] = true;
        $response['data'] = $arr;
        return $response;
    }

    /**
     * Gives every relation that has no row in settings.geometry_columns_join one, so it is
     * a layer with default metadata. Relations in a schema whose name begins with an
     * underscore are left out.
     *
     * With a schema only that schema is looked at, through settings.getColumns(), which is
     * several times cheaper than the whole view on a database with many relations. Pass
     * it whenever the caller knows which schema it just changed or is about to read.
     *
     * @return array<string, mixed> success and the number of rows inserted
     */
    public function insertDefaultMeta(?string $schema = null): array
    {
        $key = "f_table_schema || '.' || f_table_name || '.' || f_geometry_column";
        $insert = "insert into settings.geometry_columns_join(_key_) select key from t where left(key, 1) != '_'";
        if ($schema === null) {
            $res = $this->prepare("with t as (select $key as key from settings.geometry_columns_view where _key_ isnull) $insert");
            $this->execute($res);
        } else {
            $literal = self::sqlLiteral($schema);
            $missing = "geometry_columns_join._key_ IS NULL";
            $res = $this->prepare("with t as (select $key as key from settings.getColumns(:g, :r)) $insert");
            $this->execute($res, ['g' => "$missing AND f_table_schema = $literal", 'r' => "$missing AND r_table_schema = $literal"]);
        }
        $response['success'] = true;
        $response['count'] = $res->rowCount();
        return $response;
    }

    /**
     * The geometry type of every layer in a schema, by layer key.
     *
     * @return array<string, string>
     */
    public function getGeometryTypes(string $schema): array
    {
        // settings.getColumns() applies the schema condition inside the view's two halves;
        // a filter on the view itself would have it built for the whole database first.
        $literal = self::sqlLiteral($schema);
        $res = $this->selectColumnsWhere("f_table_schema = $literal", "r_table_schema = $literal",
            select: "f_table_schema || '.' || f_table_name || '.' || f_geometry_column AS key, type");
        return array_column($this->fetchAll($res, "assoc"), 'type', 'key');
    }

    /**
     * Checks whether a layer row exists in settings.geometry_columns_join.
     */
    public function doesLayerExist(string $key): bool
    {
        $sql = "SELECT 1 FROM settings.geometry_columns_join WHERE _key_=:key";
        $res = $this->prepare($sql);
        $this->execute($res, ['key' => $key]);
        return (bool)$this->fetchRow($res);
    }

    /**
     * Returns the _key_ of every layer, optionally restricted to a list of schemas.
     */
    public function getLayerKeys(?array $schemas = null): array
    {
        if ($schemas === null) {
            $sql = "SELECT _key_ FROM settings.geometry_columns_join ORDER BY _key_";
            $res = $this->prepare($sql);
            $this->execute($res);
        } else {
            $sql = "SELECT _key_ FROM settings.geometry_columns_join WHERE split_part(_key_, '.', 1) = ANY(:schemas) ORDER BY _key_";
            $res = $this->prepare($sql);
            $this->execute($res, ['schemas' => '{' . implode(',', $schemas) . '}']);
        }
        return array_column($this->fetchAll($res, "assoc"), '_key_');
    }
}
