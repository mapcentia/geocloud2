<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\api\v4\controllers;

use app\api\v4\AcceptableContentTypes;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\exceptions\GC2Exception;
use app\inc\DatabaseNotFound;
use app\inc\snapshot\SnapshotAuthorizer;
use app\models\Authorization;
use OpenApi\Attributes as OA;
use Override;
use PDOException;

/**
 * Search without a token: the same search as the Search controller, for a caller with no
 * identity. The database is in the path, as there is no token to take it from.
 *
 * A relation can be searched when anyone may read it: authentication `Write` or `None`.
 * `Read/write` needs credentials, and a relation that is not a registered layer has no
 * level and is not there for this caller. The index holds every row and cannot apply a
 * row filter, so a geofence deny or limit rule for everyone (`*`) refuses the search, as
 * on the token route. A token sent here is not looked at.
 *
 * Search only: building and dropping an index stay with the database owner.
 *
 * @package app\api\v4
 */
#[AcceptableMethods(['GET', 'POST', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/search/database/{database}/schemas/{schema}/tables/{table}', scope: Scope::PUBLIC)]
class SearchPublic extends Search
{
    private const string PATH = '/api/v4/search/database/{database}/schemas/{schema}/tables/{table}';
    private const string DENIED = 'The relation needs credentials to be read (AUTHENTICATION_REQUIRED), or a geofence deny/limit rule for everyone applies (GEOFENCE_RULES_APPLY)';
    private const string MISSING = 'The relation or database does not exist, or no search index has been built for the relation (INDEX_NOT_FOUND)';

    #[OA\Get(path: self::PATH, operationId: 'searchPublic', description: "Search the relation's OpenSearch index without a token. The query string is passed to OpenSearch _search (URI search) unaltered; a JSON body, if sent, takes precedence. The relation must be readable by anyone (authentication `Write` or `None`).", summary: 'Search without a token', tags: ['Search'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'schema', description: 'Schema name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_schema')]
    #[OA\Parameter(name: 'table', description: 'Table or view name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_table')]
    #[OA\Parameter(name: 'q', description: "Lucene query string. Attribute fields are addressed as 'properties.<column>'.", in: 'query', required: false, schema: new OA\Schema(type: 'string'), example: 'properties.name:Findme')]
    #[OA\Parameter(name: 'size', description: 'Max number of hits to return.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 10), example: 20)]
    #[OA\Parameter(name: 'from', description: 'Offset of the first hit (paging).', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 0), example: 0)]
    #[OA\Parameter(name: 'sort', description: "Comma-separated '<field>:<asc|desc>' pairs.", in: 'query', required: false, schema: new OA\Schema(type: 'string'), example: 'properties.name.keyword:asc')]
    #[OA\Parameter(name: '_source', description: 'Comma-separated list of _source fields to return, or false to omit _source.', in: 'query', required: false, schema: new OA\Schema(type: 'string'), example: 'properties.name')]
    #[OA\Response(response: 200, description: 'OpenSearch response', content: new OA\JsonContent(ref: "#/components/schemas/SearchResult"))]
    #[OA\Response(response: 400, description: 'Invalid query (SEARCH_ERROR)')]
    #[OA\Response(response: 403, description: self::DENIED)]
    #[OA\Response(response: 404, description: self::MISSING)]
    #[Override]
    public function get_index(): Response
    {
        return parent::get_index();
    }

    #[OA\Post(path: self::PATH, operationId: 'searchPostPublic', description: "Search the relation's OpenSearch index with a query DSL body, without a token. The body is passed to OpenSearch _search unaltered. The relation must be readable by anyone (authentication `Write` or `None`).", summary: 'Search with a query body without a token', tags: ['Search'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'schema', description: 'Schema name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_schema')]
    #[OA\Parameter(name: 'table', description: 'Table or view name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_table')]
    #[OA\RequestBody(description: 'OpenSearch query DSL.', required: true, content: new OA\JsonContent(ref: "#/components/schemas/SearchQuery"))]
    #[AcceptableContentTypes(['application/json'])]
    #[OA\Response(response: 200, description: 'OpenSearch response', content: new OA\JsonContent(ref: "#/components/schemas/SearchResult"))]
    #[OA\Response(response: 400, description: 'Invalid query (SEARCH_ERROR)')]
    #[OA\Response(response: 403, description: self::DENIED)]
    #[OA\Response(response: 404, description: self::MISSING)]
    #[Override]
    public function post_index(): Response
    {
        return parent::post_index();
    }

    #[Override]
    public function put_index(): Response
    {
        throw new GC2Exception("Method not allowed", 405, null, "METHOD_NOT_ALLOWED");
    }

    #[Override]
    public function delete_index(): Response
    {
        throw new GC2Exception("Method not allowed", 405, null, "METHOD_NOT_ALLOWED");
    }

    #[Override]
    protected function database(): string
    {
        return (string)$this->route->getParam('database');
    }

    /**
     * No token, so no schema check on an identity: the relation's own level decides.
     */
    #[Override]
    public function validate(): void
    {
        $this->initParams();
        $this->connection = $this->connection->withDatabase($this->database());
    }

    /**
     * @throws GC2Exception 404 TABLE_NOT_FOUND, 403 AUTHENTICATION_REQUIRED or 403 GEOFENCE_RULES_APPLY
     */
    #[Override]
    protected function assertCanSearch(): void
    {
        $name = "$this->schemaName.$this->tableName";
        try {
            $auth = new Authorization($this->connection)->getGeometryColumns($name, 'authentication');
            if (empty($auth)) {
                throw new GC2Exception("Table not found", 404, null, "TABLE_NOT_FOUND");
            }
            if ($auth !== 'None' && $auth !== 'Write') {
                throw new GC2Exception("Credentials are needed to search this relation", 403, null, "AUTHENTICATION_REQUIRED");
            }
            if (new SnapshotAuthorizer($this->connection)->isGeofenced('*', null, $this->schemaName, $this->tableName)) {
                throw new GC2Exception("Geofence rules apply to $name; the search index is not available without a token", 403, null, "GEOFENCE_RULES_APPLY");
            }
        } catch (PDOException $e) {
            // The database comes from the URL: an unknown one is a missing resource (404)
            throw DatabaseNotFound::translate($e, $this->database());
        }
    }
}
