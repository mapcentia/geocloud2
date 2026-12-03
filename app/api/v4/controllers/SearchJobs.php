<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\api\v4\controllers;

use app\api\v4\AbstractApi;
use app\api\v4\AcceptableAccepts;
use app\api\v4\AcceptableContentTypes;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\AcceptedResponse;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Input;
use app\inc\Route2;
use app\models\Database;
use app\models\SearchJob;
use app\opensearch\Client;
use app\opensearch\IndexBuilder;
use OpenApi\Attributes as OA;
use Override;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Search index jobs: queued builds of a relation's search index
 * (docs/superpowers/specs/2026-12-03-search-index-jobs-design.md).
 *
 * POST queues a job and answers 202; app/scripts/search_worker.php builds the index
 * beside the live one and switches the search name over when every row is in, so
 * searches are answered by the old index until then. The synchronous build
 * (PUT /api/v4/schemas/{schema}/tables/{table}/search) stays for small relations.
 * Database owner only, as building and dropping an index are.
 */
#[OA\Schema(
    schema: 'SearchJobRequest',
    required: ['schema', 'table'],
    properties: [
        new OA\Property(property: 'schema', description: 'Schema of the relation.', type: 'string', example: 'my_schema'),
        new OA\Property(property: 'table', description: 'Table or view to build the search index of. It must have a primary key (a view: a gid column).', type: 'string', example: 'my_table'),
    ],
    type: 'object'
)]
#[OA\Schema(
    schema: 'SearchJob',
    description: 'One queued build of a search index. schema and table are the request fields; every other property is server-owned and only ever appears in a response.',
    properties: [
        new OA\Property(property: 'uuid', description: 'Server-generated.', type: 'string', readOnly: true, example: 'c4a3797e-ec6b-4dac-9474-ada9083620f3'),
        new OA\Property(property: 'schema', type: 'string', example: 'my_schema'),
        new OA\Property(property: 'table', type: 'string', example: 'my_table'),
        new OA\Property(property: 'index', description: 'The index name clients search: <database>_<schema>_<table>.', type: 'string', readOnly: true, example: 'mydb_my_schema_my_table'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'running', 'succeeded', 'failed', 'cancelled'], readOnly: true),
        new OA\Property(property: 'stale', description: 'Computed: running, but no heartbeat for 10 minutes, so the worker is gone.', type: 'boolean', readOnly: true),
        new OA\Property(property: 'indexed', description: 'Rows sent to the index so far; the total once the job has succeeded.', type: 'integer', readOnly: true, example: 1250000),
        new OA\Property(property: 'errors', description: 'True if OpenSearch rejected some documents.', type: 'boolean', readOnly: true),
        new OA\Property(property: 'errors_in', description: 'The rejected documents, at most 100.', type: 'array', items: new OA\Items(type: 'object'), readOnly: true),
        new OA\Property(property: 'error', description: 'Why the job failed.', type: 'string', nullable: true, readOnly: true),
        new OA\Property(property: 'username', type: 'string', nullable: true, readOnly: true),
        new OA\Property(property: 'host', description: 'The node that claimed the job.', type: 'string', nullable: true, readOnly: true),
        new OA\Property(property: 'created', type: 'string', format: 'date-time', readOnly: true),
        new OA\Property(property: 'started', type: 'string', format: 'date-time', nullable: true, readOnly: true),
        new OA\Property(property: 'finished', type: 'string', format: 'date-time', nullable: true, readOnly: true),
        new OA\Property(property: 'heartbeat', type: 'string', format: 'date-time', nullable: true, readOnly: true),
        new OA\Property(property: 'cancel_requested', type: 'string', format: 'date-time', nullable: true, readOnly: true),
        new OA\Property(property: '_links', type: 'object', readOnly: true, properties: [
            new OA\Property(property: 'self', type: 'string', example: '/api/v4/search/jobs/c4a3797e-ec6b-4dac-9474-ada9083620f3'),
        ]),
    ],
    type: 'object'
)]
#[AcceptableMethods(['GET', 'POST', 'DELETE', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/search/jobs/[uuid]', scope: Scope::SUPER_USER_ONLY)]
class SearchJobs extends AbstractApi
{
    private const string BASE = '/api/v4/search/jobs/';
    private const string UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
    /** A positive class: these names go into an index name and into quoted SQL identifiers. */
    private const string IDENT = '/^[\p{L}\p{N}_\-]+$/u';

    private SearchJob $jobs;

    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->jobs = new SearchJob(connection: $connection);
        $this->resource = 'search/jobs';
    }

    private function database(): string
    {
        return (string)$this->route->jwt['data']['database'];
    }

    #[OA\Post(path: '/api/v4/search/jobs', operationId: 'postSearchJob', description: "Queue a build of a relation's search index: one job (object) or several (array of objects). Asynchronous: answers 202 and a worker builds the index beside the live one, then switches over, so searches are answered by the old index until the new one is complete. Use this for large relations; PUT /api/v4/schemas/{schema}/tables/{table}/search builds inside the request. Every relation in the list is checked before any job is queued. Database owner only.", tags: ['Search'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(oneOf: [
            new OA\Schema(ref: '#/components/schemas/SearchJobRequest'),
            new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/SearchJobRequest'))])),
        responses: [
            new OA\Response(response: 202, description: 'Queued; poll _links.self. An object for a single request, an array for an array request.',
                headers: [new OA\Header(header: 'Location', description: 'The created job(s): /api/v4/search/jobs/<uuid[,uuid…]>', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(oneOf: [
                    new OA\Schema(ref: '#/components/schemas/SearchJob'),
                    new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/SearchJob'))])),
            new OA\Response(response: 400, description: 'Malformed body (INVALID_REQUEST), or the relation has no primary key (INDEX_BUILD_ERROR)'),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
            new OA\Response(response: 404, description: 'The relation does not exist (TABLE_NOT_FOUND)'),
            new OA\Response(response: 409, description: 'The relation already has a queued or running job (JOB_ACTIVE)'),
        ])]
    #[AcceptableContentTypes(['application/json'])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function post_index(): Response
    {
        $body = json_decode(Input::getBody(), true);
        $list = array_is_list($body) ? $body : [$body];

        // Check every relation before writing any job, so a bad list queues nothing.
        $db = new Database($this->connection);
        $builder = new IndexBuilder($this->connection, new Client());
        foreach ($list as $job) {
            if (!$db->doesRelationExist($job['schema'] . '.' . $job['table'])) {
                throw new GC2Exception("Table not found: {$job['schema']}.{$job['table']}", 404, null, 'TABLE_NOT_FOUND');
            }
            if ($builder->primaryKey($job['schema'], $job['table']) === null) {
                throw new GC2Exception("The relation {$job['schema']}.{$job['table']} has no primary key", 400, null, 'INDEX_BUILD_ERROR');
            }
        }
        $uuids = $this->jobs->queue(
            array_map(fn($job) => ['schema' => $job['schema'], 'table' => $job['table']], $list),
            $this->route->jwt['data']['uid'],
        );
        $presented = array_map(fn($uuid) => SearchJob::present($this->jobs->get($uuid), $this->database()), $uuids);
        return new AcceptedResponse(count($presented) === 1 ? $presented[0] : $presented,
            location: self::BASE . implode(',', $uuids));
    }

    #[OA\Get(path: '/api/v4/search/jobs/{uuid}', operationId: 'getSearchJob', description: 'One search index job (object), or several by comma separated uuids (array).', tags: ['Search'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'One uuid, or several comma separated. A single uuid answers an object, a list answers an array.', schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Ok. An object for a single uuid, an array for a comma separated list.',
                content: new OA\JsonContent(oneOf: [
                    new OA\Schema(ref: '#/components/schemas/SearchJob'),
                    new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/SearchJob'))])),
            new OA\Response(response: 400, description: 'A uuid is malformed (INVALID_REQUEST)'),
            new OA\Response(response: 404, description: 'Not found (JOB_NOT_FOUND)')])]
    #[OA\Get(path: '/api/v4/search/jobs', operationId: 'getSearchJobs', description: 'The search index jobs of the database, newest first.', tags: ['Search'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Keep only jobs in this status.', schema: new OA\Schema(type: 'string', enum: ['pending', 'running', 'succeeded', 'failed', 'cancelled'])),
            new OA\Parameter(name: 'schema', in: 'query', required: false, description: 'Keep only jobs for relations in this schema.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'table', in: 'query', required: false, description: 'Keep only jobs for relations with this name.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [new OA\Response(response: 200, description: 'Ok', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/SearchJob')))])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        $uuid = $this->route->getParam('uuid');
        if (!empty($uuid)) {
            $rows = array_map(fn($u) => $this->known($u), $this->uuids());
            $presented = array_map(fn($r) => SearchJob::present($r, $this->database()), $rows);
            return $this->getResponse($presented, single: count($presented) === 1);
        }
        $rows = $this->jobs->list(
            status: Input::get('status') ?: null,
            schema: Input::get('schema') ?: null,
            table: Input::get('table') ?: null,
        );
        return $this->getResponse(array_map(fn($r) => SearchJob::present($r, $this->database()), $rows));
    }

    #[OA\Delete(path: '/api/v4/search/jobs/{uuid}', operationId: 'deleteSearchJob', description: 'Cancel a search index job. 204 when it was still queued (cancelled outright) or already finished, 202 when it is running and the worker has to stop it. A cancelled job leaves the search index as it was. Comma separated uuids allowed; every uuid is checked before anything is written.', tags: ['Search'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 202, description: 'At least one job was running; its worker will finish the cancel.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Stopping'),
                new OA\Property(property: 'uuid', type: 'array', items: new OA\Items(type: 'string')),
                new OA\Property(property: '_links', type: 'object', properties: [
                    new OA\Property(property: 'self', type: 'string', example: '/api/v4/search/jobs/c4a3797e-ec6b-4dac-9474-ada9083620f3'),
                ]),
            ], type: 'object')),
            new OA\Response(response: 204, description: 'Cancelled or already finished'),
            new OA\Response(response: 400, description: 'A uuid is malformed (INVALID_REQUEST)'),
            new OA\Response(response: 404, description: 'Not found (JOB_NOT_FOUND)'),
        ])]
    #[Override]
    public function delete_index(): Response
    {
        $uuids = $this->uuids();
        foreach ($uuids as $u) {
            $this->known($u);   // 404 before anything is written
        }
        $running = false;
        foreach ($uuids as $u) {
            $running = $this->jobs->requestCancel($u) === 'requested' || $running;
        }
        return $running
            ? new AcceptedResponse(['success' => true, 'message' => 'Stopping', 'uuid' => $uuids,
                '_links' => ['self' => self::BASE . implode(',', $uuids)]])
            : $this->deleteResponse();
    }

    /** @return list<string> the uuids of the path, each checked for shape */
    private function uuids(): array
    {
        $uuids = array_map('trim', explode(',', (string)$this->route->getParam('uuid')));
        foreach ($uuids as $u) {
            if (!preg_match(self::UUID, $u)) {
                throw new GC2Exception('Invalid uuid', 400, null, 'INVALID_REQUEST');
            }
        }
        return $uuids;
    }

    /**
     * @return array<string, mixed>
     * @throws GC2Exception
     */
    private function known(string $uuid): array
    {
        return $this->jobs->get($uuid) ?? throw new GC2Exception('Search job not found', 404, null, 'JOB_NOT_FOUND');
    }

    #[Override]
    public function validate(): void
    {
        $method = Input::getMethod();
        if ($method === 'post') {
            if (!empty($this->route->getParam('uuid'))) {
                $this->postWithResource();
            }
            $decoded = json_decode(Input::getBody(), true);
            if (!is_array($decoded) || $decoded === []) {
                throw new GC2Exception('A JSON object or a non-empty array of objects is required', 400, null, 'INVALID_REQUEST');
            }
            $this->validateRequest(collection: self::getAssert(), data: Input::getBody(), method: $method);
        }
        if ($method === 'delete' && empty($this->route->getParam('uuid'))) {
            throw new GC2Exception('A job uuid is required', 400, null, 'INVALID_REQUEST');
        }
        if ($method === 'get') {
            foreach (['status', 'schema', 'table'] as $param) {
                $value = Input::get($param);
                if ($value !== null && !is_scalar($value)) {
                    throw new GC2Exception("The $param filter must be a single value", 400, null, 'INVALID_REQUEST');
                }
            }
        }
    }

    private static function getAssert(): Assert\Collection
    {
        $name = [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 63), new Assert\Regex(self::IDENT)];
        return new Assert\Collection(
            fields: [
                'schema' => new Assert\Required($name),
                'table' => new Assert\Required($name),
            ],
            allowExtraFields: false,
        );
    }

    #[Override]
    public function put_index(): Response
    {
        // Not supported: a queued job is replaced by cancelling it and queueing another.
    }

    #[Override]
    public function patch_index(): Response
    {
        // Not supported.
    }
}
