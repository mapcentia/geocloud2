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
use app\inc\Route2;
use app\inc\ViewDdl;
use app\models\Layer;
use app\models\Table as TableModel;
use OpenApi\Attributes as OA;
use Override;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Views and materialized views of a schema
 * (docs/superpowers/specs/2026-12-04-views-api-design.md).
 *
 * POST creates one from a SELECT; PATCH replaces the definition of a plain view. A
 * materialized view is always created without data and holds nothing until a refresh
 * job has run (/api/v4/views/refreshes). Its definition cannot be replaced: PostgreSQL
 * has no CREATE OR REPLACE for it, so the caller drops it and creates it again.
 *
 * Dropping, renaming, comments, columns and privileges stay with the Table API
 * (/api/v4/schemas/{schema}/tables/{table}), which handles views as relations.
 *
 * @package app\api\v4
 */
#[OA\Schema(
    schema: 'SchemaView',
    description: 'A view or a materialized view.',
    required: ['name', 'definition'],
    properties: [
        new OA\Property(property: 'name', description: 'View name, without schema. Letters, digits and underscore, at most 63 characters, not starting with a digit.', type: 'string', example: 'my_view'),
        new OA\Property(property: 'definition', description: 'The SELECT the view is made of. On read: as PostgreSQL stores it.', type: 'string', example: 'SELECT gid, name FROM my_schema.my_table'),
        new OA\Property(property: 'materialized', description: 'Whether it is a materialized view. Set on create only; a materialized view is created without data.', type: 'boolean', default: false, example: false),
        new OA\Property(property: 'populated', description: 'For a materialized view: whether it holds data. False until its first refresh has run. Null for a plain view.', type: 'boolean', nullable: true, readOnly: true),
        new OA\Property(property: '_links', type: 'object', readOnly: true, properties: [
            new OA\Property(property: 'self', type: 'string', example: '/api/v4/schemas/my_schema/views/my_view'),
            new OA\Property(property: 'table', description: 'The same relation in the Table API: columns, rename, drop.', type: 'string', example: '/api/v4/schemas/my_schema/tables/my_view'),
        ]),
    ],
    type: 'object'
)]
#[OA\Schema(
    schema: 'SchemaViewDefinition',
    description: 'A new definition for a plain view.',
    required: ['definition'],
    properties: [
        new OA\Property(property: 'definition', description: 'The new SELECT. It must keep the existing columns (same names, types and order); new columns go at the end.', type: 'string', example: 'SELECT gid, name, 1 AS extra FROM my_schema.my_table'),
    ],
    type: 'object'
)]
// DELETE and PUT are listed so that they reach this class and are answered 405 with a
// reason, where an unlisted method is a bare 406.
#[AcceptableMethods(['GET', 'POST', 'PATCH', 'DELETE', 'PUT', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/schemas/{schema}/views/[view]', scope: Scope::SUPER_USER_ONLY)]
class SchemaView extends AbstractApi
{
    private ViewDdl $ddl;

    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->ddl = new ViewDdl($connection);
        $this->resource = 'views';
    }

    private function schemaName(): string
    {
        return (string)$this->route->getParam('schema');
    }

    private function base(): string
    {
        return '/api/v4/schemas/' . $this->schemaName() . '/views/';
    }

    /**
     * Shapes a catalog row for output.
     *
     * @param array{name: string, definition: string, materialized: bool, populated: ?bool} $row
     * @return array<string, mixed>
     */
    public static function present(array $row, string $schema): array
    {
        return [
            'name' => $row['name'],
            'definition' => $row['definition'],
            'materialized' => $row['materialized'],
            'populated' => $row['populated'],
            '_links' => [
                'self' => "/api/v4/schemas/$schema/views/{$row['name']}",
                'table' => "/api/v4/schemas/$schema/tables/{$row['name']}",
            ],
        ];
    }

    #[OA\Get(path: '/api/v4/schemas/{schema}/views/{view}', operationId: 'getView', description: 'A view or materialized view of the schema (object), several by comma separated names (array), or all of them when no name is given (array, by name).', tags: ['View'],
        parameters: [
            new OA\Parameter(name: 'schema', in: 'path', required: true, description: 'Schema name', schema: new OA\Schema(type: 'string'), example: 'my_schema'),
            new OA\Parameter(name: 'view', in: 'path', required: false, description: 'One view name, or several comma separated. A single name answers an object, a list an array.', schema: new OA\Schema(type: 'string'), example: 'my_view'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Ok. An object for a single name, an array otherwise.', content: new OA\JsonContent(oneOf: [
                new OA\Schema(ref: '#/components/schemas/SchemaView'),
                new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/SchemaView'))])),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
            new OA\Response(response: 404, description: 'The schema does not exist, or a name is not a view or materialized view in it (VIEW_NOT_FOUND)'),
        ])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        $schema = $this->schemaName();
        $names = $this->names();
        $rows = $this->ddl->list($schema, $names);
        if ($names !== null) {
            $missing = array_diff($names, array_column($rows, 'name'));
            if ($missing) {
                throw new GC2Exception("View not found: $schema." . reset($missing), 404, null, 'VIEW_NOT_FOUND');
            }
        }
        $presented = array_map(fn(array $row) => self::present($row, $schema), $rows);
        return $this->getResponse($presented, single: $names !== null && count($presented) === 1);
    }

    #[OA\Post(path: '/api/v4/schemas/{schema}/views', operationId: 'postView', description: 'Create a view or a materialized view from a SELECT: one (object) or several (array of objects). Several are created in the order given and in one transaction, so a later one may select from an earlier one and one failure creates none. A materialized view is created without data: it cannot be read until a refresh job (POST /api/v4/views/refreshes) has run.', tags: ['View'],
        parameters: [new OA\Parameter(name: 'schema', in: 'path', required: true, description: 'Schema name', schema: new OA\Schema(type: 'string'), example: 'my_schema')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(oneOf: [
            new OA\Schema(ref: '#/components/schemas/SchemaView'),
            new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/SchemaView'))])),
        responses: [
            new OA\Response(response: 201, description: 'Created', headers: [new OA\Header(header: 'Location', description: 'The created view(s): /api/v4/schemas/{schema}/views/<name[,name…]>', schema: new OA\Schema(type: 'string'))]),
            new OA\Response(response: 400, description: 'Malformed body (INPUT_VALIDATION_ERROR), a name that is not an identifier (INVALID_NAME), or PostgreSQL rejected the definition (INVALID_DEFINITION, with its message)'),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
            new OA\Response(response: 404, description: 'The schema does not exist'),
            new OA\Response(response: 409, description: 'A relation of that name exists in the schema (RELATION_EXISTS)'),
        ])]
    #[AcceptableContentTypes(['application/json'])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function post_index(): Response
    {
        $schema = $this->schemaName();
        $body = json_decode(Input::getBody(), true);
        $views = array_map(fn(array $view) => [
            'name' => $view['name'],
            'definition' => $view['definition'],
            'materialized' => !empty($view['materialized']),
        ], array_is_list($body) ? $body : [$body]);

        // Every name is checked before anything is created
        foreach ($views as $view) {
            ViewDdl::assertName($view['name']);
        }
        foreach ($views as $view) {
            if ($this->ddl->kind($schema, $view['name']) !== null) {
                throw new GC2Exception("A relation named $schema.{$view['name']} already exists", 409, null, 'RELATION_EXISTS');
            }
        }
        $this->ddl->create($schema, $views);

        // As table creation does: the new relations are layers straight away. A name that
        // was looked up before it existed may be cached as missing.
        foreach ($views as $view) {
            $this->clearCache("$schema.{$view['name']}");
        }
        new Layer(connection: $this->connection)->insertDefaultMeta($schema);
        return $this->postResponse($this->base(), array_column($views, 'name'));
    }

    #[OA\Patch(path: '/api/v4/schemas/{schema}/views/{view}', operationId: 'patchView', description: 'Replace the definition of a plain view (CREATE OR REPLACE VIEW). PostgreSQL only allows a replacement that keeps the existing columns. The definition of a materialized view cannot be replaced: drop it through the Table API and create it again. Rename, comments and privileges are changed through the Table API.', tags: ['View'],
        parameters: [
            new OA\Parameter(name: 'schema', in: 'path', required: true, description: 'Schema name', schema: new OA\Schema(type: 'string'), example: 'my_schema'),
            new OA\Parameter(name: 'view', in: 'path', required: true, description: 'View name', schema: new OA\Schema(type: 'string'), example: 'my_view'),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SchemaViewDefinition')),
        responses: [
            new OA\Response(response: 303, description: 'Replaced', headers: [new OA\Header(header: 'Location', schema: new OA\Schema(type: 'string'))]),
            new OA\Response(response: 400, description: 'Malformed body (INPUT_VALIDATION_ERROR), or PostgreSQL rejected the definition (INVALID_DEFINITION, with its message)'),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
            new OA\Response(response: 404, description: 'Not a view in the schema (VIEW_NOT_FOUND)'),
            new OA\Response(response: 409, description: 'A materialized view (MATERIALIZED_VIEW_NOT_REPLACEABLE)'),
        ])]
    #[AcceptableContentTypes(['application/json'])]
    #[Override]
    public function patch_index(): Response
    {
        $schema = $this->schemaName();
        $name = $this->names()[0];
        $kind = $this->ddl->kind($schema, $name);
        if ($kind === 'm') {
            throw new GC2Exception("The definition of a materialized view cannot be replaced. Drop it (DELETE /api/v4/schemas/$schema/tables/$name) and create it again.", 409, null, 'MATERIALIZED_VIEW_NOT_REPLACEABLE');
        }
        if ($kind !== 'v') {
            throw new GC2Exception("View not found: $schema.$name", 404, null, 'VIEW_NOT_FOUND');
        }
        $this->ddl->replace($schema, $name, json_decode(Input::getBody(), true)['definition']);
        // Columns may have been added
        $this->clearCache("$schema.$name");
        return $this->patchResponse($this->base(), [$name]);
    }

    private function clearCache(string $relation): void
    {
        new TableModel(table: null, connection: $this->connection)->clearRelationCache($relation);
    }

    /**
     * The view names of the path, or null when there are none.
     *
     * @return list<string>|null
     * @throws GC2Exception
     */
    private function names(): ?array
    {
        $view = (string)$this->route->getParam('view');
        if ($view === '') {
            return null;
        }
        // Not held to the name rule of create: the names are looked up with bound values,
        // and a view made with SQL under another kind of name is still a view.
        return array_values(array_filter(array_map('trim', explode(',', $view)), fn($name) => $name !== ''));
    }

    #[Override]
    public function validate(): void
    {
        $method = Input::getMethod();
        $hasName = !empty($this->route->getParam('view'));
        if ($method === 'post') {
            if ($hasName) {
                $this->postWithResource();
            }
            $decoded = json_decode(Input::getBody(), true);
            if (!is_array($decoded) || $decoded === []) {
                throw new GC2Exception('A JSON object or a non-empty array of objects is required', 400, null, 'INPUT_VALIDATION_ERROR');
            }
        }
        if ($method === 'patch') {
            $names = $this->names();
            if ($names === null || count($names) !== 1) {
                throw new GC2Exception('PATCH takes exactly one view', 400, null, 'INVALID_REQUEST');
            }
        }
        if (in_array($method, ['post', 'patch'], true)) {
            $this->validateRequest(collection: self::getAssert($method), data: Input::getBody(), method: $method);
        }
        // The schema must exist; the owner check is the route's scope
        $this->initiate(schema: $this->schemaName());
    }

    private static function getAssert(string $method): Assert\Collection
    {
        $definition = new Assert\Required([new Assert\Type('string'), new Assert\NotBlank()]);
        if ($method === 'patch') {
            return new Assert\Collection(fields: ['definition' => $definition], allowExtraFields: false);
        }
        return new Assert\Collection(
            fields: [
                'name' => new Assert\Required([new Assert\Type('string'), new Assert\NotBlank()]),
                'definition' => $definition,
                'materialized' => new Assert\Optional(new Assert\Type('boolean')),
            ],
            allowExtraFields: false,
        );
    }

    #[Override]
    public function put_index(): Response
    {
        throw new GC2Exception('A view is not replaced with PUT. Use PATCH with a new definition.', 405, null, 'METHOD_NOT_ALLOWED');
    }

    #[Override]
    public function delete_index(): Response
    {
        throw new GC2Exception('A view is dropped through the Table API: DELETE /api/v4/schemas/' . $this->schemaName() . '/tables/<view>', 405, null, 'METHOD_NOT_ALLOWED');
    }
}
