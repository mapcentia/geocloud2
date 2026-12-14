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
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\inc\Connection;
use app\inc\Route2;
use app\models\Layer;
use OpenApi\Attributes as OA;
use Override;

/**
 * The groups and tags in use on the relations of the database, across every schema.
 * A client offers them as suggestions when a group or tags are set on a relation, so
 * the same group is not spelled two ways.
 *
 * The names come from every schema, also those the caller has no privileges in: they
 * are labels, not data, and a sub-user who sets a group needs to see the ones in use.
 *
 * Its own route rather than /api/v4/meta/values, because the {query} segment of the
 * Meta controller takes a relation or schema name and a schema may be called "values".
 *
 * @package app\api\v4
 */
#[OA\Schema(
    schema: "MetaValues",
    description: "The groups and tags in use on the relations of the database, across every schema. Each list holds a value once, is sorted, and has no empty values.",
    required: ["groups", "tags"],
    properties: [
        new OA\Property(property: "groups", description: "The groups in use, as they are stored: `Roads` and `roads` are two groups.", type: "array", items: new OA\Items(type: "string"), example: ["Nature", "Roads"]),
        new OA\Property(property: "tags", description: "The tags in use. A tag may contain a comma.", type: "array", items: new OA\Items(type: "string"), example: ["plan", "water, sewage"]),
    ],
    type: "object"
)]
#[AcceptableMethods(['GET', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/meta-values', scope: Scope::SUB_USER_ALLOWED)]
class MetaValues extends AbstractApi
{
    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->resource = 'meta-values';
    }

    #[OA\Get(path: '/api/v4/meta-values', operationId: 'getMetaValues', description: "Get the groups and tags in use on the relations of the database, across every schema. Use them as suggestions when setting `group` or `tags` with the Metadata API. Names from schemas the caller has no privileges in are included.", summary: 'Get the groups and tags in use', security: [['bearerAuth' => []]], tags: ['Metadata'],
        responses: [
            new OA\Response(response: 200, description: 'Ok', content: new OA\JsonContent(ref: "#/components/schemas/MetaValues")),
            new OA\Response(response: 401, description: 'Missing or invalid token'),
        ],
    )]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        $layer = new Layer(connection: $this->connection);
        return $this->getResponse([
            'groups' => self::distinct(array_column($layer->getGroups('layergroup')['data'], 'group')),
            'tags' => self::distinct(array_column($layer->getTags()['data'], 'tag')),
        ]);
    }

    /**
     * @param array<mixed> $values
     * @return list<string> the non-blank values, each once, sorted
     */
    private static function distinct(array $values): array
    {
        $values = array_filter(array_map('strval', $values), fn(string $v) => trim($v) !== '');
        $values = array_values(array_unique($values));
        sort($values, SORT_STRING);
        return $values;
    }

    #[Override]
    public function post_index(): Response
    {
        // Read only
    }

    #[Override]
    public function put_index(): Response
    {
        // Read only
    }

    #[Override]
    public function patch_index(): Response
    {
        // Read only
    }

    #[Override]
    public function delete_index(): Response
    {
        // Read only
    }

    #[Override]
    public function validate(): void
    {
    }
}
