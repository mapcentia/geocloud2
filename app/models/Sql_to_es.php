<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2018 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\models;

use app\conf\App;
use app\inc\Model;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use PDOException;
use Phpfastcache\Exceptions\PhpfastcacheInvalidArgumentException;

/**
 * Class Sql_to_es
 * @package app\models
 */
class Sql_to_es extends Model
{
    /**
     * @var string
     */
    private $srs;

    /** Rejected documents kept for the caller; a relation where every row is rejected must not fill memory. */
    private const int MAX_ERRORS_IN = 1000;

    /**
     * Sql_to_es constructor.
     * @param string $srs
     */
    function __construct($srs = "3857")
    {
        parent::__construct();
        $this->srs = $srs;
    }

    /**
     * @param array $obj
     * @return array
     */
    private function checkForErrors(array $obj)
    {
        $res = array();
        foreach ($obj["items"] as $item) {
            if (isset($item["index"])) {
                $key = "index";
            } else {
                $key = "create"; // If no key is given Elasticsearch will use this key
            }
            if ($item[$key]["status"] != "201") {
                $res[] = array(
                    "id" => $item[$key]["_id"],
                    "error" => isset($item[$key]["error"]) ? $item[$key]["error"] : null,
                );
            }
        }
        return $res;
    }

    /**
     * @param $q
     * @param $schema
     * @param $rel
     * @param $priKey
     * @param $db
     * @param string|null $index index to write to, when it is not `<db>_<schema>_<rel>`
     *        (a search job builds beside the live index)
     * @param callable(int): bool|null $onBulk called after every bulk request with the
     *        number of rows sent so far; returning false stops the run
     * @return array
     * @throws PhpfastcacheInvalidArgumentException|GuzzleException
     */
    public function runSql($q, $schema, $rel, $priKey, $db, ?string $index = null, ?callable $onBulk = null)
    {
        $response = [];
        $i = 0;

        $esUrl = App::$param['esHost'] ?: "http://127.0.0.1";
        $split = explode(":", $esUrl);
        if (!empty($split[2])) {
            $port = $split[2];
        } else {
            $port = "9200";
        }
        $esUrl = $split[0] . ":" . $split[1] . ":" . $port . "/_bulk";

        $client = new Client([
            'headers' => [
                'Content-Type' => 'application/json'
            ]
        ]);

        $bulKCount = 0;
        $bulkSize = 500;
        $geometries = [];
        $features = [];
        $json = "";
        // We create a unique index name
        $errors = false;
        $errors_in = [];
        $index = $index ?? $db . "_" . $schema . "_" . $rel;
        $name = "_" . rand(1, 999999999) . microtime();
        $view = self::toAscii($name, null, "_");
        $sqlView = "CREATE TEMPORARY VIEW {$view} as {$q}";
        $res = $this->prepare($sqlView);

        try {
            $res->execute();
        } catch (PDOException $e) {
            $this->rollback();
            $response['success'] = false;
            $response['message'] = $e->getMessage();
            $response['code'] = 400;
            return $response;
        }

        $arrayWithFields = $this->getMetaData($view, true, false, null, null, false, false); // Temp VIEW
        $postgisVersion = $this->postgisVersion();
        $bits = explode(".", $postgisVersion["version"]);
        if ((int)$bits[0] < 3 && (int)$bits[1] === 0) {
            $ST_Force2D = "ST_Force_2D";  // In case of PostGIS 2.0.x
        } else {
            $ST_Force2D = "ST_Force2D";
        }
        $fieldsArr = [];
        foreach ($arrayWithFields as $key => $arr) {
            if ($arr['type'] == "geometry") {
                $fieldsArr[] = "ST_asGeoJson(ST_Transform({$ST_Force2D}(\"" . $key . "\")," . $this->srs . ")) as \"" . $key . "\"";
            } else {
                $fieldsArr[] = "\"{$key}\"";
            }
        }
        $sql = implode(",", $fieldsArr);

        $sql = "SELECT {$sql} FROM {$view}";

        $this->begin();

        try {

            $this->prepare("DECLARE curs CURSOR FOR {$sql}")->execute();

            // Rows per round trip. A FETCH costs the database 7-11 us of CPU on its
            // own, and this loop walks a whole relation, so one row per round trip
            // made fetch overhead the bulk of the indexing run's database time.
            // Shares the SQL API's setting rather than adding a third knob: the rows
            // are the same shape (GeoJSON geometry out of a view) read through the
            // same model-level cursor.
            $fetchSize = (int)(App::$param["SqlApiSettings"]["fetchSize"] ?? 100);
            $fetchSize = max(1, min($fetchSize, 10000));
            $innerStatement = $this->prepare("FETCH $fetchSize FROM curs");

        } catch (PDOException $e) {
            $response['success'] = false;
            $response['message'] = $e->getMessage();
            $response['code'] = 400;
            return $response;
        }

        try {

            // Model::cursorRows() drains each batch before re-executing the FETCH;
            // reading one row per execute() would keep only the first of every batch.
            foreach ($this->cursorRows($innerStatement) as $row) {
                $arr = [];
                $geometries = [];
                foreach ($row as $key => $value) {
                    if ($arrayWithFields[$key]['type'] == "geometry") {
                        if (!empty($value)) {
                            $geometries[] = json_decode($value);
                        }
                    } elseif (!empty($value) & ($arrayWithFields[$key]['type'] == "json" || $arrayWithFields[$key]['type'] == "jsonb")) {
                        $arr = $this->array_push_assoc($arr, $key, json_decode($value));
                    } else {
                        $arr = $this->array_push_assoc($arr, $key, $value);
                    }
                }
                if (sizeof($geometries) > 1) {
                    $features = array("geometry" => array("type" => "GeometryCollection", "geometries" => $geometries), "type" => "Feature", "properties" => $arr);
                }
                if (sizeof($geometries) == 1) {
                    $features = array("geometry" => $geometries[0], "type" => "Feature", "properties" => $arr);
                }
                if (sizeof($geometries) == 0) {
                    $features = array("type" => "Feature", "properties" => $arr);
                }

                unset($geometries);

                $json .= json_encode(array("index" => array("_index" => $index, "_id" => $arr[$priKey])));
                $json .= "\n";
                $json .= json_encode($features);
                $json .= "\n";
                if (is_int($i / $bulkSize)) {
                    $esResponse = $client->post($esUrl, ['body' => $json]);
                    $obj = json_decode($esResponse->getBody(), true);

                    if (isset($obj["errors"]) && $obj["errors"] == true) {
                        $errors = true;
                        $errors_in = array_slice(array_merge($errors_in, $this->checkForErrors($obj)), 0, self::MAX_ERRORS_IN);
                    }
                    $json = "";
                    $bulKCount++;
                    if ($onBulk !== null && $onBulk($i + 1) === false) {
                        $this->rollback();
                        return ['success' => false, 'message' => 'Stopped', 'code' => 499, 'stopped' => true];
                    }
                }

                $i++;
            }

            // Index the last bulk
            // (an empty relation, or one that ended on a bulk boundary, has nothing left to send)
            if ($json) {
                $esResponse = $client->post($esUrl, ['body' => $json]);
                $obj = json_decode($esResponse->getBody(), true);
                if (isset($obj["errors"]) && $obj["errors"] == true) {
                    $errors = true;
                    $errors_in = array_slice(array_merge($errors_in, $this->checkForErrors($obj)), 0, self::MAX_ERRORS_IN);
                }
            }

            $this->execQuery("CLOSE curs");
            $this->commit();
            if ($onBulk !== null && $onBulk($i) === false) {
                return ['success' => false, 'message' => 'Stopped', 'code' => 499, 'stopped' => true];
            }

        } catch (Exception $e) {
            // Close the cursor's transaction: left open it would hold on to everything a
            // later statement on this session does.
            $this->rollback();
            $response['success'] = false;
            $response['message'] = $e->getMessage();
            $response['code'] = 410;
            return $response;
        }


        if ($errors) {
            // The session log is a convenience of the GUI. It must not decide whether a
            // finished build counts as done (it throws on an entry without "caused_by",
            // and there is no session at all in a CLI worker).
            try {
                \app\inc\Session::createLogEs($errors_in);
            } catch (\Throwable) {
            }
        }

        $response['success'] = true;
        $response['errors'] = $errors;
        $response['errors_in'] = $errors_in;
        $response['num_of_bulks'] = $bulKCount;
        $response['message'] = "Indexed {$i} documents";
        $response['indexed'] = $i;

        return $response;
    }

    /**
     * @param array $array
     * @param string $key
     * @param mixed $value
     * @return mixed
     */
    private function array_push_assoc($array, $key, $value)
    {
        $array[$key] = $value;
        return $array;
    }

}
