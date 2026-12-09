<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\api\v4\controllers;

use app\api\v4\AbstractApi;
use app\api\v4\AcceptableAccepts;
use app\api\v4\AcceptableContentTypes;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Input;
use app\inc\Model;
use app\inc\Route2;
use app\models\Setting as SettingModel;
use Override;
use Phpfastcache\Exceptions\PhpfastcacheInvalidArgumentException;
use Psr\Cache\InvalidArgumentException;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;


#[AcceptableMethods(['GET', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/map/database/{database}/schema/{schema}', scope: Scope::PUBLIC)]
class MapPublic extends AbstractApi
{
    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->resource = 'map';
    }

    /**
     * @return Response
     * @throws InvalidArgumentException
     * @throws \Throwable
     */
    #[OA\Get(path: '/api/v4/map/database/{database}/schema/{schema}', operationId: 'getMapPublic', description: "Get the map view configuration (center, zoom, extent) for a schema without a token.", summary: "Get the map view configuration without token", tags: ['Map'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'schema', description: 'Schema name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_schema')]
    #[OA\Response(response: 200, description: 'Ok', content: new OA\JsonContent(ref: "#/components/schemas/Map"))]
    #[OA\Response(response: 403, description: 'Not authorized')]
    #[OA\Response(response: 404, description: 'Not found')]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        $db = $this->route->getParam('database');
        $this->connection = $this->connection->withDatabase($db);
        $config = Map::getConfig($this->connection, $this->route->getParam('schema'));
        return $this->getResponse([$config], single: true);
    }

    public function patch_index(): Response
    {

    }


    /**
     * @throws GC2Exception
     * @throws PhpfastcacheInvalidArgumentException
     */
    public function validate(): void
    {
        $schema = $this->route->getParam("schema");
        if (empty($schema)) {
            throw new GC2Exception("Schema is required", 400, null, "SCHEMA_REQUIRED");
        }
    }

    public function post_index(): Response
    {
    }

    public function put_index(): Response
    {
    }

    public function delete_index(): Response
    {
    }
}
