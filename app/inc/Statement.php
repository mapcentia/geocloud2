<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\inc;

use app\exceptions\GC2Exception;
use app\models\Authorization;
use app\models\Geofence;
use app\models\Rule;
use app\models\Sql;
use Exception;
use sad_spirit\pg_builder\StatementFactory;
use Throwable;

class Statement
{
    private string|null $q;
    private ?string $subUser;
    private ?array $userGroup;
    /** No credentials at all: only what is open to all may be read, and nothing written. */
    private bool $anonymous = false;
    private Sql $sql;
    private array $cacheInfo;
    private array $params;


    function __construct(private readonly Connection $connection, private readonly bool $convertReturning = true)
    {

    }

    /**
     * Executes the run method, initializing parameters and processing the input data.
     *
     * @param string $user The user identifier.
     * @param Sql $api An instance of the Sql class for database interactions.
     * @param mixed $query The input parameters, typically in JSON format.
     * @param bool $subuser Optional. Indicates whether the user is a subuser. Defaults to false.
     * @param array|null $userGroup
     * @param bool $anonymous The caller has no credentials: $user, $subuser and $userGroup are then ignored.
     * @return array|null The processed response, including additional metadata such as cache information and memory usage.
     * @throws GC2Exception
     * @throws Throwable
     */
    public function run(string $user, Sql $api, array $query, bool $subuser, ?array $userGroup, bool $anonymous = false): ?array
    {
        $this->sql = $api;
        $this->anonymous = $anonymous;
        // An anonymous caller is nobody: neither a sub-user nor, by having no sub-user, the owner
        if ($subuser && !$anonymous) {
            $this->subUser = $user;
            $this->userGroup = $userGroup;
        } else {
            $this->subUser = null;
            $this->userGroup = null;
        }
        $this->params = $query;
        if (!empty($this->params['base64'])) {
            $this->q = Util::base64urlDecode($this->params['q']);
        } else {
            $qInput = $this->params['q'];
            if (!empty($qInput)) {
                // Only urldecode if it looks URL-encoded (contains percent-escapes)
                if (preg_match('/%[0-9a-fA-F]{2}/', $qInput)) {
                    $this->q = urldecode($qInput);
                } else {
                    $this->q = $qInput;
                }
            } else {
                $this->q = null;
            }
        }
        $response = $this->process($this->params['client_encoding'] ?? null, $this->params['type_hints'] ?? null, $this->params['type_formats'] ?? null);
        if (!empty($this->cacheInfo)) {
            $response['cache'] = $this->cacheInfo;
        }
        $response['_peak_memory_usage'] = round(memory_get_peak_usage() / 1024) . " KB";
        if (isset($query['id'])) {
            if (isset($query['format']) && in_array($query['format'], ["json", "geojson"])) {
                $response['id'] = $query['id'];
            }
            return $response;
        }
        return null;
    }

    /**
     * Processes the given SQL query and executes it based on its type (SELECT, INSERT, UPDATE, DELETE).
     * Performs authorization checks, applies rules, handles caching, and executes the SQL operation
     * with the provided configurations and parameters.
     *
     * @param string|null $clientEncoding The character set for the SQL query execution.
     * @param array|null $typeHints Optional type hints for parameter bindings in the query.
     * @param array|null $typeFormats Optional type formats for parameter processing in the query.
     * @return array The processed and executed SQL result, including metadata and potential filters.
     *
     * @throws Exception If there is an error during the authorization, rule application, or query execution.
     * @throws GC2Exception If the SQL statement type is not recognized.
     * @throws Throwable
     */
    private function process(?string $clientEncoding = null, ?array $typeHints = null, ?array $typeFormats = null): array
    {
        $authResponse = [];
        $rule = new Rule(connection: $this->sql->connection);
        $walkerRelation = new TableWalkerRelation();
        $factory = new StatementFactory(PDOCompatible: true);
        $select = $factory->createFromString($this->q);
        $operation = self::getClassName(get_class($select));
        $select->dispatch($walkerRelation);
        $usedRelations = $walkerRelation->getRelations();
        $usedRelationsWithType = [];

        // Check auth on relations
        foreach (array_merge($usedRelations["insert"], $usedRelations["updateAndDelete"]) as $rel) {
            $usedRelationsWithType[$rel] = "t";
        }
        foreach ($usedRelations["all"] as $rel) {
            if (!isset($usedRelationsWithType[$rel])) {
                $usedRelationsWithType[$rel] = "s";
            }
        }
        foreach ($usedRelationsWithType as $rel => $type) {
            $authResponse = new Authorization(connection: $this->connection)->check(relName: $rel, transaction: $type == "t", isAuth: !$this->anonymous, subUser: $this->subUser, userGroup: $this->userGroup, rels: $usedRelationsWithType);
            if (!$authResponse["success"]) {
                return $authResponse;
            }
        }

        // Get rules and set them
        // Rules are matched on the user name; "*" is the anonymous caller, as in the v2 SQL API
        $walkerRule = new TableWalkerRule($this->anonymous ? '*' : ($this->subUser ?? $this->connection->database), "sql", strtolower($operation), '');
        $rules = $rule->get();
        $walkerRule->setRules($rules);
        $select->dispatch($walkerRule);

        // TODO Set this in TableWalkerRule
        if (in_array($operation, ["Update", "Insert", "Delete", "Merge"])) {
            if ($operation == "Insert") {
                $split = explode(".", $usedRelations["insert"][0]);
            } else {
                $split = explode(".", $usedRelations["updateAndDelete"][0]);
            }
            $userFilter = new UserFilter($this->anonymous ? '*' : ($this->subUser ?: $this->connection->database), "sql", strtolower($operation), "*", $split[0], $split[1]);
            $geofence = new Geofence($userFilter, $this->connection);
            $auth = $geofence->authorize($rules);
            $finaleStatement = $factory->createFromAST($select, true)->getSql();
            if (!empty($auth["access"]) && $auth["access"] == Geofence::LIMIT_ACCESS) {
                $geofence->postProcessQuery($select, $rules, $this->params['params'] ?? [], $typeHints);
            }
            $response = $this->sql->transaction($finaleStatement, $this->params['params'] ?? null, $this->params['type_hints'] ?? null, $this->convertReturning, $this->params['type_formats'] ?? null);
            $response["filters"] = $auth["filters"];
            $response["statement"] = $finaleStatement;
        } elseif ($operation == "Select" || $operation == "SetOpSelect") {
            $this->q = $factory->createFromAST($select, true)->getSql();
            $lifetime = $this->params['lifetime'] ?? 0;
            $key = md5($this->connection->database . "_" . $this->q . "_" . $lifetime);
            if ($lifetime > 0) {
                $CachedString = Cache::getItem($key);
            }
            if ($lifetime > 0 && !empty($CachedString) && $CachedString->isHit()) {
                $response = $CachedString->get();
                try {
                    $CreationDate = $CachedString->getCreationDate();
                } catch (Exception $e) {
                    $CreationDate = $e->getMessage();
                }
                $this->cacheInfo["hit"] = $CreationDate;
                $this->cacheInfo["tags"] = $CachedString->getTags();
                $this->cacheInfo["signature"] = md5(serialize($response));
            } else {
                $response = $this->sql->sql(
                    q: $this->q,
                    clientEncoding: $clientEncoding,
                    format: $this->params['format'] ?: "geojson",
                    geoformat: $this->params['geoformat'] ?? null,
                    csvAllToStr: $this->params['allstr'] ?? false,
                    aliasesFrom: $this->params['alias'] ?? null,
                    convertTypes: $this->params['convert_types'] ?? false,
                    parameters: $this->params['params'] ?? null,
                    typeHints: $typeHints,
                    typeFormats: $typeFormats
                );
                if (count($response) > 0) {
                    $response["statement"] = $this->q;
                    if ($lifetime > 0 && !empty($CachedString)) {
                        $CachedString->set($response)->expiresAfter($lifetime ?: 1);// Because 0 secs means cache will life for ever, we set cache to one sec
                        Cache::save($CachedString);
                        $this->cacheInfo["hit"] = false;
                    }
                }
            }
        } else {
            throw new GC2Exception("Check your SQL. Could not recognise it as either SELECT, INSERT, UPDATE or DELETE ($operation)", 403, null, "SQL_STATEMENT_NOT_RECOGNISED");
        }
        unset($authResponse["code"]);
        unset($authResponse["success"]);
        $response["_auth_check"] = $authResponse;
        $response["_request"] = $operation;
        return $response;
    }

    /**
     * @param string $classname
     * @return string|false
     */
    private static function getClassName(string $classname): string|false
    {
        if ($pos = strrpos($classname, '\\')) {
            return substr($classname, $pos + 1);
        }
        return false;
    }

}