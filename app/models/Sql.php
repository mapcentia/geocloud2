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
use app\inc\Model;
use app\inc\TableWalkerRelation;
use DateInterval;
use DateTimeImmutable;
use Generator;
use PDO;
use PDOException;
use PDOStatement;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\Exception;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use sad_spirit\pg_wrapper\TypeConverter;
use sad_spirit\pg_wrapper\types\DateTimeRange;
use sad_spirit\pg_wrapper\types\Range;
use sad_spirit\pg_wrapper\Connection as WrapperConnection;
use ZipArchive;
use sad_spirit\pg_builder\StatementFactory;
use sad_spirit\pg_wrapper\converters\DefaultTypeConverterFactory;


/**
 * Class Sql
 * @package app\models
 */
class Sql extends Model
{
    /**
     * @var string
     */
    private string $srs;

    public Sql $model;

    private const string DEFAULT_TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.v';
    private const string DEFAULT_TIMESTAMPTZ_FORMAT = 'Y-m-d\TH:i:s.v\Z';
    private const string DEFAULT_TIME_FORMAT = 'H:i:s';
    private const string DEFAULT_TIMETZ_FORMAT = 'H:i:s P';
    private const string DEFAULT_DATE_FORMAT = 'Y-m-d';

    private const array NO_ZIP_FORMATS = ['ogr/gpx', 'ogr/parquet', 'ogr/flatgeobuf'];
    private WrapperConnection|null $wrapperConnection = null;

    private DefaultTypeConverterFactory $defaultTypeConverterFactory;
    // To hold the converters for the current connection
    private static array $converters;

    /**
     * Sql constructor.
     * @param string $srs
     * @param Connection|null $connection
     */
    function __construct(string $srs = "3857", ?Connection $connection = null)
    {
        parent::__construct(connection: $connection);

        $this->model = $this;
        $this->srs = $srs;
        $this->defaultTypeConverterFactory = new DefaultTypeConverterFactory();
        $this->defaultTypeConverterFactory->setConnection($this->getConnection());
    }

    /**
     * @param int|null $srs The spatial reference system identifier to set.
     * @return void
     */
    public function setSRS(?int $srs): void
    {
        $this->srs = $srs;;
    }

    /**
     * @param string $q
     * @param string|null $clientEncoding
     * @param string|null $format
     * @param string|null $geoformat
     * @param bool|null $csvAllToStr
     * @param string|null $aliasesFrom
     * @param string|null $nlt
     * @param string|null $nln
     * @param bool|null $convertTypes
     * @param array|null $parameters
     * @param array|null $typeHints
     * @param array|null $typeFormats
     * @return array
     * @throws Exception
     * @throws GC2Exception
     * @throws \PhpOffice\PhpSpreadsheet\Writer\Exception
     */
    public function sql(
        string  $q,
        ?string $clientEncoding = null,
        ?string $format = "geojson",
        ?string $geoformat = "wkt",
        bool    $csvAllToStr = false,
        ?string $aliasesFrom = null,
        ?string $nlt = null,
        ?string $nln = null,
        bool    $convertTypes = false,
        ?array  $parameters = null,
        ?array  $typeHints = null,
        ?array  $typeFormats = null
    ): array
    {
        // Check params
        if (is_array($parameters) && !array_is_list($parameters)) {
            $parameters = [$parameters];
        }

        if (is_array($parameters) && count($parameters) > 1) {
            throw new GC2Exception("Only one set of parameters can be use in SELECT statements.", 406);
        }

        if ($format == "excel") {
            $limit = !empty(App::$param["limits"]["sqlExcel"]) ? App::$param["limits"]["sqlExcel"] : 10000;
        } elseif (in_array($format, ['csv', 'geojson', 'json'])) {
            $limit = !empty(App::$param["limits"]["sqlJson"]) ? App::$param["limits"]["sqlJson"] : 100000;
        } else {
            $limit = 1000000000000;
        }
        $name = "_" . md5(rand(1, 999999999) . microtime());
        $view = self::toAscii($name, null, "_");
        $formatSplit = explode("/", $format);
        if (sizeof($formatSplit) == 2 && $formatSplit[0] == "ogr") {
            // GDAL takes a driver name in any case — ogr/FlatGeobuf is as valid as
            // ogr/flatgeobuf — so every decision below compares the normalised
            // format, while ogr2ogr keeps the caller's own spelling.
            $formatId = strtolower($format);
            $fileOrFolder = $nln ? $nln . $name : $view;
            $fileOrFolder .= "." . self::toAscii($formatSplit[1], null, "_");
            $vectorDir = App::$param['path'] . "app/tmp/" . $this->connection->database . "/__vectors";
            // A database that has never run a vector job has no directory here, and
            // ogr2ogr only reports that its driver "failed to create" the output.
            if (!is_dir($vectorDir) && !@mkdir($vectorDir, 0777, true) && !is_dir($vectorDir)) {
                throw new GC2Exception("Could not create the export directory", 500, null, "EXPORT_DIR");
            }
            $path = $vectorDir . "/" . $fileOrFolder;
            $cmd = "ogr2ogr " .
                "-mapFieldType Time=String,Binary=String " .
                "-f \"" . explode("/", $format)[1] . "\" " . $path . " " .
                "-t_srs \"EPSG:" . $this->srs . "\" " .
                ($nlt ? "-nlt " . $nlt . " " : "") .
                ($nln ? "-nln " . $nln . " " : "") .
                "-preserve_fid " .
                "PG:'host=" . $this->connection->host . " port=" . $this->connection->port . " user=" . $this->connection->user . " password=" . $this->connection->password . " dbname=" . $this->connection->database . "' " .
                "-sql \"" . $q . "\"";
            exec($cmd . ' 2>&1', $out);
            if ($out) {
                foreach ($out as $str) {
                    if (str_contains($str, 'ERROR')) {
                        return [
                            'success' => false,
                            "message" => $out,
                            "code" => 440,
                        ];
                    }
                }
            }
            if (in_array($formatId, self::NO_ZIP_FORMATS, true)) {
                $contentType = $formatId === "ogr/gpx" ? "application/gpx, application/octet-stream" : "application/octet-stream";
                header("Content-type: $contentType");
                header("Content-Disposition: attachment; filename=\"$fileOrFolder\"");
                readfile($path);
            } else {
                $zip = new ZipArchive();
                $zipPath = $path . ".zip";
                if (!$zip->open($zipPath, ZIPARCHIVE::CREATE)) {
                    error_log("Could not open ZIP archive");
                }
                if (is_dir($path)) {
                    $zip->addGlob($path . "/*", 0, ["remove_all_path" => true]);
                } else {
                    $zip->addFile($path, $fileOrFolder);
                }
                if ($zip->status != ZIPARCHIVE::ER_OK) {
                    error_log("Failed to write files to zip archive");
                }
                $zip->close();
                header("Content-type: application/zip, application/octet-stream");
                header("Content-Disposition: attachment; filename=\"$fileOrFolder.zip\"");
                readfile($zipPath);
            }
            return [];
        }

        $postgisVersion = $this->postgisVersion();
        $bits = explode(".", $postgisVersion["version"]);
        if ((int)$bits[0] < 3 && (int)$bits[1] === 0) {
            $ST_Force2D = "ST_Force_2D"; // In case of PostGIS 2.0.x
        } else {
            $ST_Force2D = "ST_Force2D";
        }

        // Get column types and cache them with 'meta' tag
        $cacheType = "meta";
        $cacheId = $this->postgisdb . "_types_" . $cacheType . "_" . md5($q) . md5(serialize($parameters));
        $CachedString = Cache::getItem($cacheId);
        if ($CachedString != null && $CachedString->isHit()) {
            $columnTypes = $CachedString->get()[0];
            $convertedParameters = $CachedString->get()[1];
        } else {
            $select = $this->prepare("select * from ($q) as foo LIMIT 0");
            $convertedParameters = [];
            if ($parameters) {
                foreach ($parameters[0] as $field => $value) {
                    $nativePgType = $typeHints[$field] ?? self::phpTypeToPgType(gettype($value)) ?? "json";
                    $formatT = $typeFormats[$field] ?? self::getFormat($nativePgType);
                    $convertedParameters[$field] = $this->convertToNative($nativePgType, $value, $formatT);
                }
                $this->execute($select, $convertedParameters);
            } else {
                $this->execute($select);;
            }
            foreach (range(0, $select->columnCount() - 1) as $column_index) {
                if ($column_index < 0) {
                    throw new Exception("No columns returned by query");
                }
                $meta = $select->getColumnMeta($column_index);
                $columnTypes[$meta['name']] = $meta['native_type'];
            }
            $CachedString->set([$columnTypes, $convertedParameters])->expiresAfter(Globals::$cacheTtl);
            Cache::save($CachedString);
        }

        $fieldsArr = [];
        $string = $q;
        $walker = new TableWalkerRelation();
        $factory = new StatementFactory();
        $select = $factory->createFromString($string);
        $select->dispatch($walker);
        $rel = $walker->getRelations()["all"][0] ?? null;
        foreach ($columnTypes as $key => $type) {
            if ($type == "geometry") {
                if ($format == "ndjson") {
                    // ndjson is the format a map client streams whole layers in, and
                    // coordinates are most of its bytes. ST_AsGeoJSON writes 9 decimals
                    // by default. 7 is about 1 cm in degrees: Vidi also edits the
                    // features it has streamed, and saving one back writes every
                    // vertex as it was received, so the rounding must stay below what
                    // a survey can tell apart (6 decimals, ~10 cm, does not). The
                    // other formats keep the default.
                    $fieldsArr[] = "ST_asGeoJson(ST_Transform($ST_Force2D(\"$key\"),$this->srs),7) as \"$key\"";
                } elseif (in_array($format, ["geojson", "json"]) || (($format == "csv" || $format == "excel") && $geoformat == "geojson")) {
                    $fieldsArr[] = "ST_asGeoJson(ST_Transform($ST_Force2D(\"$key\"),$this->srs)) as \"$key\"";
                } elseif ($format == "csv" || $format == "excel") {
                    $fieldsArr[] = "ST_asText(ST_Transform($ST_Force2D(\"$key\"),$this->srs)) as \"$key\"";
                }
            } elseif ($type == "bytea") {
                if (!empty(App::$param['convertDataUrlsToHttp']) && $rel) {
                    // Convert data URLs to HTTP. Read the first bytes to get the mimetype.
                    $priKeyName = $this->getPrimeryKey($rel)['attname'];
                    $rowValue = App::$param['host'] . "/api/v1/decodeimg/" . $this->postgisdb . "/" . str_replace('"', '', $rel) . "/" . $key . "/";
                    $fieldsArr[] = "'$rowValue'||$priKeyName||'?mimetype='||SPLIT_PART(SPLIT_PART(encode(substring(\"$key\" from 0 for 100),'escape'),';',1),':',2) as \"$key\"";
                } else {
                    $fieldsArr[] = "encode(\"$key\",'escape') as \"$key\"";
                }
            } elseif ($type == "_bytea") {
                if (!empty(App::$param['convertDataUrlsToHttp']) && $rel) {
                    // Convert data URLs to HTTP. Read the first bytes to get the mimetype.
                    $priKeyName = $this->getPrimeryKey($rel)['attname'];
                    $rowValue = App::$param['host'] . "/api/v1/decodeimg/" . $this->postgisdb . "/" . str_replace('"', '', $rel) . "/" . $key . "/";
                    $fieldsArr[] = "(SELECT (array_agg('$rowValue' || $priKeyName || '/' || (i - 1) ORDER BY i)) FROM generate_series(1, array_length(\"$key\", 1)) AS i) as \"$key\"";
                } else {
                    $fieldsArr[] = "\"$key\"";
                }
            } else {
                $fieldsArr[] = "\"$key\"";
            }
        }
        $fieldsStr = implode(",", $fieldsArr);
        // No LIMIT here. The row cap is enforced where the rows are read
        // (cappedRows), because a LIMIT around the caller's SELECT tells the planner
        // that only a fraction of the rows is wanted, and it then plans the caller's
        // joins for a fast first row instead of for the whole result. With a
        // set-returning function inflating the row estimate that picked a nested
        // loop without an index: 108 s against 65 ms for 16,000 rows.
        $sql = "SELECT $fieldsStr FROM ($q) AS foo";
        // Settings from App.php
        // SET LOCAL keeps the override scoped to the current transaction. A plain
        // SET would persist on the backend after COMMIT and — under PgBouncer
        // transaction pooling — leak into the next client that reuses the connection,
        // relying on server_reset_query to clean it up. This runs inside the SQL
        // API's withTransaction(), so LOCAL is both correct and pool-safe.
        if (!empty(App::$param["SqlApiSettings"]["work_mem"])) {
            $this->execQuery("SET LOCAL work_mem TO '" . App::$param["SqlApiSettings"]["work_mem"] . "'");
        }
        $this->execQuery("SET LOCAL statement_timeout = " . (App::$param["SqlApiSettings"]["statement_timeout"] ?? "60000"));
        $this->execQuery("SET LOCAL idle_in_transaction_session_timeout = 300000");
        // A cursor is planned for fetching cursor_tuple_fraction of its rows, 10% by
        // default. This API reads the whole result up to the row cap, so plan for
        // that. Needed together with dropping the LIMIT; either alone is not enough.
        $this->execQuery("SET LOCAL cursor_tuple_fraction = 1.0");
        if ($clientEncoding) {
            $this->execQuery("set client_encoding='$clientEncoding'");
        }

        // Insert cost
        if (!empty(App::$param['insertCost'])) {
            $this->insertCost($sql, $this->subUser ?? $this->postgisdb, $convertedParameters);
        }

        $this->execute($this->prepare("DECLARE curs CURSOR FOR $sql"), $convertedParameters);

        // One FETCH costs the backend 7-11 us of its own CPU before a single row is
        // considered, so pulling rows one at a time made the fetch overhead dominate:
        // on a 200k-row export of gid + ST_AsGeoJSON(the_geom) it was 87% of the
        // database's CPU for the request -- 2260 ms, against 280 ms at a batch of 100.
        //
        // 100 and not more. A batch is materialised in libpq's result buffer, which
        // sits outside PHP's memory_limit and so grows RSS instead of raising an
        // error. Rows are not small: dagi.dagi_sogn500 averages 33 kB of GeoJSON per
        // row, where a batch of 1000 measured +37 MB of process RSS against +4 MB at
        // 100 -- for no gain at all, since 2000 rows never had enough fetch overhead
        // to recover. Past 100 the CPU curve is already flat (50 ms vs 40 ms at 1000
        // on 200k cheap rows), so the extra buffer buys nothing worth having.
        //
        // Configurable so it can be tuned without a deploy; clamped because the cost
        // of a wrong value is paid in memory the process cannot report. The batching
        // itself is Model::cursorRows(), shared with the legacy WFS GetFeature.
        $fetchSize = (int)(App::$param["SqlApiSettings"]["fetchSize"] ?? 100);
        $fetchSize = max(1, min($fetchSize, 10000));
        $innerStatement = $this->prepare("FETCH $fetchSize FROM curs");

        if ($format == "json") {

            // JSON output
            // ==============

            $features = [];
            foreach ($this->cappedRows($innerStatement, (int)$limit) as $row) {
                $arr = [];
                foreach ($row as $key => $rowValue) {
                    $nativePgType = $columnTypes[$key];
                    if ($convertTypes && ($nativePgType == "geometry" || $nativePgType == "json" || $nativePgType == "jsonb") && $rowValue !== null) {
                        $rowValue = json_decode($rowValue);
                    } else {
                        if ($convertTypes) {
                            try {
                                $dateTimeFormat = $typeFormats[$key] ?? self::getFormat($nativePgType);
                                $rowValue = $this->convertFromNative($nativePgType, $rowValue, $dateTimeFormat);
                            } catch (\Exception) {
                                // Pass
                            }
                        }
                    }
                    $arr = $this->array_push_assoc($arr, $key, $rowValue);
                }
                $features[] = $arr;
            }
            $this->execQuery("CLOSE curs");
            foreach ($columnTypes as $key => $type) {
                $schema[$key] = [
                    "type" => ltrim($type, '_'),
                    "array" => str_starts_with($type, '_'),
                ];
            }
            $response['success'] = true;
            $response['schema'] = $schema;
            $response['data'] = $features;
            return $response;

        } elseif ($format == "geojson") {

            // GeoJSON output
            // ==============

            $geometries = null;
            $fieldsForStore = [];
            $columnsForGrid = [];
            $features = [];

            foreach ($this->cappedRows($innerStatement, (int)$limit) as $row) {
                $arr = array();
                foreach ($row as $key => $rowValue) {
                    $nativePgType = $columnTypes[$key];
                    if ($nativePgType == "geometry" && $rowValue !== null) {
                        $geometries[] = json_decode($rowValue);
                    } elseif (($nativePgType == "json" || $nativePgType == "jsonb") && $rowValue !== null) {
                        if ($convertTypes) {
                            $arr = $this->array_push_assoc($arr, $key, json_decode($rowValue));
                        } else {
                            $arr = $this->array_push_assoc($arr, $key, $rowValue);
                        }
                    } else {
                        if ($convertTypes) {
                            try {
                                $dateTimeFormat = $typeFormats[$key] ?? self::getFormat($nativePgType);
                                $rowValue = $this->convertFromNative($nativePgType, $rowValue, $dateTimeFormat);
                            } catch (\Exception) {
                                // Pass
                            }
                        }
                        $arr = $this->array_push_assoc($arr, $key, $rowValue);
                    }
                }
                if ($geometries == null) {
                    $features[] = array("type" => "Feature", "properties" => $arr);
                } elseif (count($geometries) == 1) {
                    $features[] = array("type" => "Feature", "geometry" => $geometries[0], "properties" => $arr);
                } else {
                    $features[] = array("type" => "Feature", "properties" => $arr, "geometry" => array("type" => "GeometryCollection", "geometries" => $geometries));
                }
                $geometries = null;
            }
            $this->execQuery("CLOSE curs");
            foreach ($columnTypes as $key => $type) {
                $fieldsForStore[] = array("name" => $key, "type" => $type);
                $columnsForGrid[] = array("header" => $key, "dataIndex" => $key, "type" => $type, "typeObj" => !empty($value['typeObj']) ? $value['typeObj'] : null);
            }
            $response['success'] = true;
            $response['forStore'] = $fieldsForStore;
            $response['forGrid'] = $columnsForGrid;
            $response['type'] = "FeatureCollection";
            $response['features'] = $features;
            return $response;

        } elseif ($format == "ndjson") {

            // NDJSON output
            // ==============
            $i = 0;
            $json = "";
            $bulkSize = 1000;
            $geometries = null;
            foreach ($this->cappedRows($innerStatement, (int)$limit) as $row) {
                $arr = [];
                foreach ($row as $key => $value) {
                    if ($columnTypes[$key] == "geometry" && $value !== null) {
                        $geometries[] = json_decode($value);
                    } elseif (($columnTypes[$key] == "json" || $columnTypes[$key] == "jsonb") && $value !== null) {
                        $arr = $this->array_push_assoc($arr, $key, json_decode($value));
                    } else {
                        $arr = $this->array_push_assoc($arr, $key, $value);
                    }
                }
                if ($geometries == null) {
                    $features = array("type" => "Feature", "properties" => $arr);
                } elseif (count($geometries) == 1) {
                    $features = array("type" => "Feature", "properties" => $arr, "geometry" => $geometries[0]);
                } else {
                    $features = array("type" => "Feature", "properties" => $arr, "geometry" => array("type" => "GeometryCollection", "geometries" => $geometries));
                }
                $geometries = null;
                $json .= json_encode($features);
                $json .= "\n";
                $i++;
                if (is_int($i / $bulkSize)) {
                    echo str_pad($json, 4096);
                    $json = "";
                }
                flush();
                ob_flush();
            }
            if ($json) {
                echo str_pad($json, 4096);
            }
            $this->execQuery("CLOSE curs");
            return [];

        } elseif ($format == "ccsv") {

            // CSV output
            // ================
            header("Content-Type: text/plain; charset=utf-8");

            $withGeom = $geoformat;
            $separator = ";";
            $first = true;
            $fieldConf = null;
            $lines = "";
            $i = 0;
            $bulkSize = 1000;

            if ($aliasesFrom) {
                $c = $this->getGeometryColumns($aliasesFrom, "fieldconf");
                if ($c) {
                    $fieldConf = json_decode($this->getGeometryColumns($aliasesFrom, "fieldconf"));
                }
            }
            foreach ($this->cappedRows($innerStatement, (int)$limit) as $row) {
                $arr = array();
                $fields = array();
                foreach ($row as $key => $value) {
                    if ($columnTypes[$key] == "geometry") {
                        if ($withGeom) {
                            $arr = $this->array_push_assoc($arr, $key, $value);
                        }
                    } else {
                        $arr = $this->array_push_assoc($arr, $key, $value);
                    }
                }
                // Create first lines with field names
                if ($first) {
                    foreach ($arr as $key => $value) {
                        $fields[] = ($fieldConf && isset($fieldConf->$key->alias) && $fieldConf->$key->alias != "") ? "\"{$fieldConf->$key->alias}\"" : $key;
                    }
                    echo implode($separator, $fields) . "\n";
                    $first = false;
                    $fields = [];
                    flush();
                    ob_flush();
                }

                foreach ($arr as $value) {
                    // Each embedded double-quote characters must be represented by a pair of double-quote characters.
                    $value = $value !== null ? str_replace('"', '""', $value) : null;
                    // Any text is quoted
                    if ($csvAllToStr) {
                        $fields[] = "\"$value\"";
                    } else {
                        $fields[] = !is_numeric($value) ? "\"$value\"" : $value;
                    }
                }
                $lines .= implode($separator, $fields);
                $lines .= "\n";
                $i++;
                if (is_int($i / $bulkSize)) {
                    echo $lines;
                    $lines = "";
                }
                flush();
                ob_flush();
            }
            if ($lines) {
                echo $lines . "\n";
            }
            $this->execQuery("CLOSE curs");
            return [];

        } elseif ($format == "excel" || $format == "csv") {

            // Excel output
            // ================

            $withGeom = $geoformat;
            $separator = ";";
            $first = true;
            $lines = [];
            $fieldConf = null;

            if ($aliasesFrom) {
                $c = $this->getGeometryColumns($aliasesFrom, "fieldconf");
                if ($c) {
                    $fieldConf = json_decode($this->getGeometryColumns($aliasesFrom, "fieldconf"));
                }
            }

            foreach ($this->cappedRows($innerStatement, (int)$limit) as $row) {
                $arr = [];
                $fields = [];
                foreach ($row as $key => $value) {
                    if ($columnTypes[$key] == "geometry") {
                        if ($withGeom) {
                            $arr = $this->array_push_assoc($arr, $key, $value);
                        }
                    } else {
                        $arr = $this->array_push_assoc($arr, $key, $value);
                    }
                }
                // Create first lines with field names
                if ($first) {
                    foreach ($arr as $key => $value) {
                        $fields[] = ($fieldConf && isset($fieldConf->$key->alias) && $fieldConf->$key->alias != "") ? "\"{$fieldConf->$key->alias}\"" : $key;
                    }
                    $lines[] = implode($separator, $fields);
                    $first = false;
                    $fields = array();
                }

                foreach ($arr as $value) {
                    // Each embedded double-quote characters must be represented by a pair of double-quote characters.
                    $value = $value !== null ? str_replace('"', '""', $value) : null;

                    // Any text is quoted
                    if ($csvAllToStr) {
                        $fields[] = "\"$value\"";

                    } else {
                        $fields[] = !is_numeric($value) ? "\"$value\"" : $value;

                    }
                }
                $lines[] = implode($separator, $fields);
            }
            $this->execQuery("CLOSE curs");
            $csv = implode("\n", $lines);

            if ($format == "csv") {
                header("Content-Type: text/csv; charset=utf-8");
                header('Content-Disposition: attachment; filename="file.csv"');
                ob_clean();
                flush();
                echo "\xEF\xBB\xBF" . $csv;
                return [];
            }

            // Convert to Excel
            // ================

            $file = tempnam(sys_get_temp_dir(), 'excel_');
            $handle = fopen($file, "w");
            fwrite($handle, $csv);
            $objReader = new Csv();
            $objReader->setDelimiter($separator);
            $objReader->setTestAutoDetect(false);
            $objPHPExcel = $objReader->load($file);
            fclose($handle);
            unlink($file);
            $objWriter = new Xlsx($objPHPExcel);
            header('Content-Disposition: attachment; filename="file.xlsx"');
            $objWriter->save('php://output');
            return [];
        }
        throw new GC2Exception("$format is not an acceptable format", 406, null, 'NOT_ACCEPTABLE');
    }

    /**
     * @param string $q
     * @param array|null $parameters
     * @param array|null $typeHints
     * @param bool $convertReturning
     * @param array|null $typeFormats
     * @return array
     * @throws GC2Exception|Exception
     */
    public function transaction(string $q, ?array $parameters = null, ?array $typeHints = null, bool $convertReturning = true, ?array $typeFormats = null): array
    {
        // Always wrapped as an array of parameters
        if ($parameters !== null && (!isset($parameters[0]) || !is_array($parameters[0]))) {
            $parameters = [$parameters];
        }

        $columnTypes = [];
        $schema = [];
        $convertedParameters = [];
        // Convert JSON to native types
        if ($parameters) {
            foreach ($parameters as $parameter) {
                $paramTmp = [];
                foreach ($parameter as $field => $value) {
                    $nativePgType = $typeHints[$field] ?? self::phpTypeToPgType(gettype($value)) ?? "json";
                    $format = $typeFormats[$field] ?? self::getFormat($nativePgType);
                    if (!self::getFormat($nativePgType) && !empty($format)) {
                        throw new GC2Exception("Format is only supported for date/time (range) type. 'type_hints' must be set if 'type_formats' are used for input values.", 400, null, 'BAD_REQUEST');
                    }
                    $paramTmp[$field] = $this->convertToNative($nativePgType, $value, $format);
                }
                $convertedParameters[] = $paramTmp;
            }
        }
        $returning = null;
        $affectedRows = 0;
        $result = $this->prepare($q);
        if (sizeof($convertedParameters) > 0) {
            foreach ($convertedParameters as $parameter) {
                $this->execute($result, $parameter);
                if (count($columnTypes) == 0) {
                    [$columnTypes, $schema] = $this->extractColumnMeta($result);
                }
                $rows = $this->fetchAll($result, 'assoc');
                $returning = $this->convertRows($rows, $columnTypes, $schema, $typeHints, $typeFormats, $returning);
                $affectedRows += $result->rowCount();
            }
        } else {
            $this->execute($result);
            [$columnTypes, $schema] = $this->extractColumnMeta($result);
            $affectedRows += $result->rowCount();
            $rows = $result->fetchAll(PDO::FETCH_NAMED);
            $returning = $this->convertRows($rows, $columnTypes, $schema, $typeHints, $typeFormats, $returning);
        }
        $response['success'] = true;
        $response['affected_rows'] = $affectedRows;
        $response['returning'] = $returning;
        return $response;
    }

    private function extractColumnMeta($result): array
    {
        $columnTypes = [];
        $schema = [];
        foreach (range(0, $result->columnCount() - 1) as $column_index) {
            if ($column_index < 0) {
                throw new Exception("No columns returned by query");
            }
            $meta = $result->getColumnMeta($column_index);
            if (!$meta) {
                break;
            }
            $columnTypes[$meta['name']] = $meta['native_type'];
            $schema[$meta['name']] = ['type' => $meta['native_type'], 'array' => str_starts_with($meta['native_type'], '_')];
        }
        return [$columnTypes, $schema];
    }

    private function convertRows(array $rows, array $columnTypes, array $schema, ?array $typeHints, ?array $typeFormats, ?array $returning): ?array
    {
        if (empty($rows) || empty($rows[0])) {
            return $returning;
        }
        foreach ($rows as $row) {
            $tmp = null;
            foreach ($row as $field => $value) {
                try {
                    $nativePgType = $typeHints[$field] ?? self::phpTypeToPgType(gettype($value)) ?? "json";
                    $dateTimeFormat = $typeFormats[$field] ?? self::getFormat($nativePgType);
                    $tmp[$field] = $this->convertFromNative($columnTypes[$field], $value, $dateTimeFormat);
                } catch (\Exception) {
                    if ($columnTypes[$field] == 'geometry') {
                        $resultGeom = $this->prepare("select ST_AsGeoJSON(:v) as json");
                        $this->execute($resultGeom, ["v" => $value]);
                        $json = $this->fetchRow($resultGeom)['json'];
                        $value = !empty($json) ? json_decode($json) : null;
                    }
                    $tmp[$field] = $value;
                }
            }
            if ($tmp && sizeof($tmp) > 0) {
                $returning['data'][] = $tmp;
            }
        }
        if ($returning) {
            $returning['schema'] = $schema;
        }
        return $returning;
    }

    /**
     * @param array $array
     * @param string $key
     * @param mixed $value
     * @return array
     */
    private function array_push_assoc(array $array, string $key, mixed $value): array
    {
        $array[$key] = $value;
        return $array;
    }

    /**
     * The rows of the open cursor, at most $limit of them.
     *
     * This is the SQL API's row cap. It stops reading instead of putting a LIMIT in
     * the statement, so the cap cannot influence the query plan.
     *
     * @return Generator<int, array<string, mixed>>
     * @throws \Throwable
     */
    private function cappedRows(PDOStatement $statement, int $limit): Generator
    {
        if ($limit < 1) {
            return;
        }
        $count = 0;
        foreach ($this->cursorRows($statement) as $row) {
            yield $row;
            if (++$count >= $limit) {
                return;
            }
        }
    }

    /**
     * @param string $q
     * @param string $username
     * @return void
     * @throws PDOException
     */
    public function insertCost(string $q, string $username, $convertedParameters): void
    {
        // Get total cost and insert in cost
        $factor = 0.001;
        $cost = 0;
        $ex = "EXPLAIN (format json) $q";
        $res = $this->prepare($ex);
        $this->execute($res, $convertedParameters);;
        $plan = $res->fetchAll();
        if (isset($plan[0]['QUERY PLAN'])) {
            $cost = (float)json_decode($plan[0]['QUERY PLAN'], true)[0]['Plan']['Total Cost'];
            $cost = $cost * $factor;
        }
        $ex = "INSERT INTO settings.cost (username, statement, cost) VALUES (:username, :statement, :cost)";
        $res = $this->prepare($ex);
        $q = str_replace("\n", " ", $q);
        $this->execute($res, ['username' => $username, 'statement' => $q, 'cost' => $cost]);
    }

    private function getConverterForTypeSpecification(string $type): ?TypeConverter
    {
        if (empty(self::$converters[$type])) {
            $this->setConverterForTypeSpecification($type);
        }
        return self::$converters[$type];
    }

    private function setConverterForTypeSpecification(string $type): void
    {
        self::$converters[$type] = $this->defaultTypeConverterFactory->getConverterForTypeSpecification($type);
    }


    /**
     * Converts a native type value into a corresponding PHP type.
     *
     * @param string $nativeType The native type specification to convert from.
     * @param string|null $value The value in the native type format.
     * @param string|null $format
     * @return mixed.
     */
    private function convertFromNative(string $nativeType, ?string $value, ?string $format): mixed
    {
        $convertor = $this->getConverterForTypeSpecification($nativeType);;
        $newValue = $convertor->input($value);
        if (is_array($newValue)) {
            $newValue = self::processArray($newValue, fn($i, $format) => $this->convertPhpTypes($i, $format), $format);
        } else {
            $newValue = $this->convertPhpTypes($newValue, $format);
        }
        return $newValue;
    }


    /**
     * Converts a given value to its native equivalent based on the specified native type.
     *
     * @param string $nativeType The native type to which the value needs to be converted.
     * @param mixed $value The value to be converted.
     * @param string|null $format
     * @return string|null The converted value in its native type.
     * @throws GC2Exception
     */
    private function convertToNative(string $nativeType, mixed $value, ?string $format): ?string
    {
        $type = gettype($value);
        $format = $format ?? self::getFormat($nativeType);

        if ($type == 'array' || $type == 'object') {
            try {
                if (in_array($nativeType, ['daterange', 'tsrange', 'tstzrange'])) {
                    $value = $this->convertDateTimeRange($value, $format);
                }
                if (in_array($nativeType, ['daterange[]', 'tsrange[]', 'tstzrange[]'])) {
                    $value = self::processArray($value, fn($i, $format) => $this->convertDateTimeRange($i, $format), $format);
                }
                if ($nativeType == 'bytea[]' || $nativeType == '_bytea') {
                    $value = self::processArray($value, fn($i) => base64_decode($i), $format);
                }
                if ($nativeType == 'interval') {
                    $value = $this->convertInterval($value);
                }
                if ($nativeType == 'interval[]') {
                    $value = self::processArray($value, fn($i) => $this->convertInterval($i), $format);
                }
                if (in_array($nativeType, ['numrange[]', 'int4range[]', 'int8range[]'])) {
                    $value = self::processArray($value, fn($i) => new Range(...$i), $format);
                }
                $convertor = $this->getConverterForTypeSpecification($nativeType);
                $nativeValue = $convertor->output($value);
            } catch (\Exception $e) {
                throw new GC2Exception($e->getMessage(), 406, null, "VALUE_PARSE_ERROR");
            }
            $paramTmp = $nativeValue;
        } elseif ($type == 'boolean') {
            $nativeValue = $this->getConverterForTypeSpecification($type)->output($value);
            $paramTmp = $nativeValue;
        } elseif ($nativeType == 'bytea') {
            $value = base64_decode($value);
            $nativeValue = $this->getConverterForTypeSpecification('bytea')->output($value);
            $paramTmp = $nativeValue;
        } // In the case of date/time. Else $format will be null
        elseif ($format) {
            $dateTime = DateTimeImmutable::createFromFormat($format, $value);
            if (!$dateTime) {
                throw new GC2Exception("Could not format date/time value '$value' with '$format'", 406, null, "VALUE_PARSE_ERROR");
            }
            $nativeValue = $this->getConverterForTypeSpecification($nativeType)->output($dateTime);
            $paramTmp = $nativeValue;
        } else {
            $paramTmp = $value;
        }
        return $paramTmp;
    }

    /**
     * Converts an associative array of time components to a DateInterval object.
     *
     * @param array $value An associative array containing keys 'y', 'm', 'd', 'h', 'i', 's', 'f' representing years, months, days, hours, minutes, seconds, and microseconds respectively.
     * @return DateInterval Returns a DateInterval object with the specified time components.
     */
    private function convertInterval(array $value): DateInterval
    {
        $tmp = new DateInterval("P0D");
        foreach (['y', 'm', 'd', 'h', 'i', 's', 'f'] as $key) {
            $tmp->$key = $value[$key] ?? 0;
        }
        return $tmp;
    }

    /**
     * @param array $value Array containing 'lower' and 'upper' keys with date and time strings
     * @return Range An instance of the Range class initialized with datetime objects
     * @throws GC2Exception
     */
    private function convertDateTimeRange(array $value, ?string $format): Range
    {
        $dateTime['lower'] = DateTimeImmutable::createFromFormat($format, $value['lower']);
        $dateTime['upper'] = DateTimeImmutable::createFromFormat($format, $value['upper']);

        if (!$dateTime['lower']) {
            throw new GC2Exception("Could not format date/time value '{$value['lower']}' with '$format'", 406, null, "VALUE_PARSE_ERROR");
        }
        if (!$dateTime['upper']) {
            throw new GC2Exception("Could not format date/time value '{$value['upper']}' with '$format'", 406, null, "VALUE_PARSE_ERROR");
        }
        return new Range(...$dateTime);
    }

    /**
     * Converts specific PHP types to a more manageable format.
     *
     * @param mixed $value The value to be converted which could be an instance of DateTimeImmutable, DateInterval, or DateTimeRange.
     * @return mixed The converted value in a standardized format.
     */
    private function convertPhpTypes(mixed $value, ?string $format): mixed
    {
        if ($value instanceof DateTimeImmutable) {
            $value = $value->format($format ?? self::DEFAULT_TIMESTAMPTZ_FORMAT);
        }
        if ($value instanceof DateInterval) {
            $tmp = array_filter((array)$value, function ($n) {
                return $n;
            });
            $value = $tmp;
        }
        if ($value instanceof DateTimeRange) {
            $tmp['lower'] = $value->lower->format($format);
            $tmp['upper'] = $value->upper->format($format);
            $tmp['lowerInclusive'] = $value->lowerInclusive;
            $tmp['upperInclusive'] = $value->upperInclusive;
            $value = $tmp;
        }
        if (is_resource($value)) {
            $value = base64_encode(stream_get_contents($value));
        }
        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            $value = base64_encode($value);
        }
        return $value;
    }

    /**
     * Processes an array recursively with a given callback function.
     *
     * @param mixed $item The value to be processed.
     * @param callable $func The callback function to apply to the array or its sub-arrays.
     * @return array The processed array.
     */
    private static function processArray(mixed $item, callable $func, ?string $format): mixed
    {
        $hasSubArray = false;
        if (is_array($item) || is_object($item)) {
            foreach ($item as $subItem) {
                if (is_array($subItem) || is_object($subItem)) {
                    $hasSubArray = true;
                    break;
                }
            }
        }
        if ($hasSubArray) {
            $result = [];
            foreach ($item as $key => $subItem) {
                $result[$key] = self::processArray($subItem, $func, $format);
            }
            return $result;
        } else {
            return $func($item, $format);
        }
    }

    /**
     * Determines the appropriate format based on the provided format string.
     *
     * @param string $format The format string to check against predefined formats.
     *
     * @return string|null Returns the corresponding format constant or null if no match is found.
     */
    private static function getFormat(string $format): ?string
    {
        return match ($format) {
            'time', 'time[]', '_time' => self::DEFAULT_TIME_FORMAT,
            'timetz', 'timetz[]', '_timetz' => self::DEFAULT_TIMETZ_FORMAT,
            'timestamp', 'tsrange', 'timestamp[]', 'tsrange[]', '_timestamp', '_tsrange' => self::DEFAULT_TIMESTAMP_FORMAT,
            'timestamptz', 'tstzrange', 'timestamptz[]', 'tstzrange[]' => self::DEFAULT_TIMESTAMPTZ_FORMAT,
            'date', 'daterange', 'date[]', 'daterange[]', '_date', '_daterange' => self::DEFAULT_DATE_FORMAT,
            default => null,
        };
    }

    public static function phpTypeToPgType(string $phpType): ?string
    {
        return match ($phpType) {
            'string' => "varchar",
            'double' => "numeric",
            'integer' => "bigint",
            default => null,
        };
    }

    /**
     * Establishes and returns a new connection to the PostgreSQL database.
     *
     * @return WrapperConnection
     */
    private function getConnection(): WrapperConnection
    {
        if (!$this->wrapperConnection) {
            $this->wrapperConnection = new WrapperConnection("host={$this->connection->host} user={$this->connection->user} dbname={$this->connection->database} password={$this->connection->password} port={$this->connection->port}");
        }
        return $this->wrapperConnection;
    }
}

