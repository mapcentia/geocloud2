<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\api\v4\controllers;

use app\api\v4\AcceptableAccepts;
use app\api\v4\AcceptableContentTypes;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\DatabaseNotFound;
use app\inc\Util;
use app\wfs\Context;
use OpenApi\Attributes as OA;
use Override;
use PDOException;

/**
 * Features without a token: the same resource as the Feature controller, for a caller
 * with no identity. The database is in the path, as there is no token to take it from.
 *
 * What the caller may do follows the layer's authentication level, as for anonymous
 * WFS-T: "None" reads and writes, "Write" reads only, "Read/write" nothing. A token or
 * Basic credentials sent here are not looked at; a caller that has a token uses the
 * token route.
 *
 * The caller is nobody in particular: not the owner (so a layer with a workflow, which
 * needs a role, cannot be written), and "*" to the geofence rules. Features it writes
 * to a versioned layer are stamped with the database name, as anonymous WFS-T does.
 *
 * @package app\api\v4
 */
#[AcceptableMethods(['GET', 'POST', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/features/database/{database}/schemas/{schema}/tables/{table}/[feature]', scope: Scope::PUBLIC)]
class FeaturePublic extends Feature
{
    private const string PATH = '/api/v4/features/database/{database}/schemas/{schema}/tables/{table}';
    private const string DENIED = 'The layer needs credentials for this (AUTHENTICATION_REQUIRED): reading a layer with authentication `Read/write`, or writing a layer with `Write` or `Read/write`.';

    #[OA\Get(path: self::PATH . '/{feature}', operationId: 'getFeaturePublic', description: "Get one or more features as GeoJSON by primary key, without a token. The layer must be readable by anyone (authentication `Write` or `None`). Geofence rules for everyone (`*`) and versioning filters apply.", summary: 'Get features without a token', tags: ['Feature'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'schema', description: 'Schema name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_schema')]
    #[OA\Parameter(name: 'table', description: 'Table name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_table')]
    #[OA\Parameter(name: 'feature', description: 'Primary key value, or a comma-separated list of values (e.g. 1,2,3)', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: '1,2')]
    #[OA\Parameter(name: 'srs', description: 'Output EPSG code (SRID) of the GeoJSON geometry. Defaults to 4326.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 4326), example: 25832)]
    #[OA\Response(response: 200, description: 'A GeoJSON Feature for a single match, or a FeatureCollection for several')]
    #[OA\Response(response: 403, description: self::DENIED)]
    #[OA\Response(response: 404, description: 'No features found, or the table or database does not exist')]
    #[AcceptableAccepts(['application/json', 'application/geo+json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        return $this->known(fn() => parent::get_index());
    }

    #[OA\Post(path: self::PATH, operationId: 'postFeaturePublic', description: "Insert features from a GeoJSON Feature or FeatureCollection without a token. The layer must be writable by anyone (authentication `None`).", summary: 'Insert features without a token', tags: ['Feature'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'schema', description: 'Schema name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_schema')]
    #[OA\Parameter(name: 'table', description: 'Table name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_table')]
    #[OA\Parameter(name: 'srs', description: 'EPSG code (SRID) of the incoming GeoJSON geometry. Defaults to 4326.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 4326), example: 25832)]
    #[OA\RequestBody(description: 'GeoJSON Feature or FeatureCollection.', required: true, content: new OA\JsonContent(ref: "#/components/schemas/Feature"))]
    #[OA\Response(response: 201, description: 'Created. Location header points at the new feature(s) on this route.')]
    #[OA\Response(response: 400, description: 'Bad request')]
    #[OA\Response(response: 403, description: self::DENIED . ' Or the layer is not editable (LAYER_NOT_EDITABLE).')]
    #[AcceptableContentTypes(['application/json', 'application/geo+json'])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function post_index(): Response
    {
        return $this->known(fn() => parent::post_index());
    }

    #[OA\Patch(path: self::PATH . '/{feature}', operationId: 'patchFeaturePublic', description: "Update features from a GeoJSON Feature or FeatureCollection without a token. Each feature must carry its primary-key value in properties, unless a single key is in the path. The layer must be writable by anyone (authentication `None`).", summary: 'Update features without a token', tags: ['Feature'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'schema', description: 'Schema name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_schema')]
    #[OA\Parameter(name: 'table', description: 'Table name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_table')]
    #[OA\Parameter(name: 'feature', description: 'Primary key value. Optional — when omitted, each feature must carry its key in properties.', in: 'path', required: false, schema: new OA\Schema(type: 'string'), example: '1')]
    #[OA\Parameter(name: 'srs', description: 'EPSG code (SRID) of the incoming GeoJSON geometry. Defaults to 4326.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 4326), example: 25832)]
    #[OA\RequestBody(description: 'GeoJSON Feature or FeatureCollection.', required: true, content: new OA\JsonContent(ref: "#/components/schemas/Feature"))]
    #[OA\Response(response: 303, description: 'Updated. Location header points at the feature(s) on this route.')]
    #[OA\Response(response: 400, description: 'Bad request')]
    #[OA\Response(response: 403, description: self::DENIED . ' Or the layer is not editable (LAYER_NOT_EDITABLE).')]
    #[OA\Response(response: 404, description: 'Feature not found')]
    #[AcceptableContentTypes(['application/json', 'application/geo+json'])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function patch_index(): Response
    {
        return $this->known(fn() => parent::patch_index());
    }

    #[OA\Delete(path: self::PATH . '/{feature}', operationId: 'deleteFeaturePublic', description: "Delete one or more features by primary key without a token. Pass a single key or a comma-separated list (e.g. 1,2,3). The layer must be writable by anyone (authentication `None`).", summary: 'Delete features without a token', tags: ['Feature'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'schema', description: 'Schema name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_schema')]
    #[OA\Parameter(name: 'table', description: 'Table name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_table')]
    #[OA\Parameter(name: 'feature', description: 'Primary key value, or a comma-separated list of values (e.g. 1,2,3)', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: '1,2')]
    #[OA\Response(response: 204, description: 'Deleted')]
    #[OA\Response(response: 403, description: self::DENIED . ' Or the layer is not editable (LAYER_NOT_EDITABLE).')]
    #[OA\Response(response: 404, description: 'No features found')]
    #[Override]
    public function delete_index(): Response
    {
        return $this->known(fn() => parent::delete_index());
    }

    private function database(): string
    {
        return (string)$this->route->getParam('database');
    }

    #[Override]
    protected function baseUri(): string
    {
        return "/api/v4/features/database/{$this->database()}/schemas/$this->featureSchema/tables/$this->featureTable/";
    }

    /**
     * The context of a caller without identity. The connection user is the database name
     * (there is no other), but parentUser is false: the caller is not the owner. tokenAuth
     * tells the WFS engine that access was decided here, so it does not ask for HTTP Basic.
     */
    #[Override]
    protected function buildContext(): Context
    {
        $database = $this->database();
        return new Context(
            connection: new Connection(user: $database, database: $database, schema: $this->featureSchema),
            database: $database,
            schema: $this->featureSchema,
            user: $database,
            userGroup: null,
            parentUser: false,
            trusted: false,
            host: Util::host(),
            thePath: Util::thePath(),
            startTime: microtime(true),
            srs: $this->srs,
            tokenAuth: true,
            geofenceUser: '*',
        );
    }

    /**
     * Access by the layer's authentication level alone. A relation that is not a registered
     * layer has no level and is not there for this caller.
     *
     * @throws GC2Exception
     */
    #[Override]
    protected function authorizeLayer(Context $ctx, bool $transaction): void
    {
        $auth = $ctx->model()->getGeometryColumns("$this->featureSchema.$this->featureTable", 'authentication');
        if (empty($auth)) {
            throw new GC2Exception("Table not found", 404, null, "TABLE_NOT_FOUND");
        }
        if ($auth === 'None' || (!$transaction && $auth === 'Write')) {
            return;
        }
        throw new GC2Exception("Credentials are needed to " . ($transaction ? "write" : "read") . " this layer", 403, null, "AUTHENTICATION_REQUIRED");
    }

    /**
     * The database comes from the URL: an unknown one is a missing resource (404).
     *
     * @param callable(): Response $action
     */
    private function known(callable $action): Response
    {
        try {
            return $action();
        } catch (PDOException $e) {
            throw DatabaseNotFound::translate($e, $this->database());
        }
    }
}
