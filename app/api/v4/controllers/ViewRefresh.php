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
use app\api\v4\Responses\AcceptedResponse;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Input;
use app\inc\Route2;
use app\inc\ViewDdl;
use app\models\ViewRefreshJob;
use OpenApi\Attributes as OA;
use Override;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Refresh jobs for materialized views
 * (docs/superpowers/specs/2026-12-04-views-api-design.md).
 *
 * A refresh can take hours, so POST only queues it. app/scripts/view_refresh_worker.php
 * (cron) picks the job up and runs it; GET shows how it is going and DELETE cancels it.
 * A materialized view created through /api/v4/schemas/{schema}/views holds no data
 * until its first refresh has succeeded.
 *
 * The route lies under /api/v4/views, beside the View controller's
 * /api/v4/views/(action). See the note in View.php.
 *
 * @package app\api\v4
 */
#[OA\Schema(
    schema: 'ViewRefresh',
    description: 'A refresh job for a materialized view.',
    properties: [
        new OA\Property(property: 'uuid', description: 'Id of the job.', type: 'string', format: 'uuid'),
        new OA\Property(property: 'schema', description: 'Schema of the materialized view.', type: 'string', example: 'my_schema'),
        new OA\Property(property: 'view', description: 'Name of the materialized view, without schema.', type: 'string', example: 'my_materialized_view'),
        new OA\Property(property: 'concurrently', description: 'Whether the view is refreshed concurrently (readers are not blocked).', type: 'boolean'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'running', 'succeeded', 'failed', 'cancelled']),
        new OA\Property(property: 'stale', description: 'A running job that has not been heard from for five minutes. It is failed after ten.', type: 'boolean'),
        new OA\Property(property: 'error', description: 'Why a failed job failed: the message from PostgreSQL, "worker stopped", or "stale: no heartbeat from <host>".', type: 'string', nullable: true),
        new OA\Property(property: 'username', description: 'Who queued the job.', type: 'string', nullable: true),
        new OA\Property(property: 'host', description: 'The node that runs or ran the job.', type: 'string', nullable: true),
        new OA\Property(property: 'created', type: 'string', format: 'date-time'),
        new OA\Property(property: 'started', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'finished', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'heartbeat', description: 'When the run was last heard from.', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'cancel_requested', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: '_links', type: 'object', properties: [
            new OA\Property(property: 'self', type: 'string', example: '/api/v4/views/refreshes/0b8a3f0e-5a0c-4d5e-9d0b-2f1f6f0a7c11'),
            new OA\Property(property: 'view', type: 'string', example: '/api/v4/schemas/my_schema/views/my_materialized_view'),
        ]),
    ],
    type: 'object'
)]
#[OA\Schema(
    schema: 'ViewRefreshRequest',
    description: 'The materialized view to refresh.',
    required: ['schema', 'view'],
    properties: [
        new OA\Property(property: 'schema', type: 'string', example: 'my_schema'),
        new OA\Property(property: 'view', description: 'Name of the materialized view, without schema.', type: 'string', example: 'my_materialized_view'),
        new OA\Property(property: 'concurrently', description: 'Refresh without blocking readers (REFRESH MATERIALIZED VIEW CONCURRENTLY). PostgreSQL requires a unique index on the view and that it already holds data, so the first refresh cannot be concurrent; a job that asks for it fails with the reason.', type: 'boolean', default: false),
    ],
    type: 'object'
)]
// PATCH and PUT are listed so that they reach this class and are answered 405, where an
// unlisted method is a bare 406.
#[AcceptableMethods(['GET', 'POST', 'DELETE', 'PATCH', 'PUT', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/views/refreshes/[uuid]', scope: Scope::SUPER_USER_ONLY)]
class ViewRefresh extends AbstractApi
{
    private const string BASE = '/api/v4/views/refreshes/';
    private const string UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
    private const array STATUSES = ['pending', 'running', 'succeeded', 'failed', 'cancelled'];

    private ViewRefreshJob $jobs;

    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->jobs = new ViewRefreshJob(connection: $connection);
        $this->resource = 'views/refreshes';
    }

    #[OA\Post(path: '/api/v4/views/refreshes', operationId: 'postViewRefresh', description: 'Queue a refresh of a materialized view: one (object) or several (array of objects). The refresh runs in the background; follow it with GET on the Location. One refresh per view can be queued or running at a time. A list is queued as a whole or not at all.', tags: ['View'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(oneOf: [
            new OA\Schema(ref: '#/components/schemas/ViewRefreshRequest'),
            new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/ViewRefreshRequest'))])),
        responses: [
            new OA\Response(response: 202, description: 'Queued. An object for one job, an array for several.',
                headers: [new OA\Header(header: 'Location', description: 'The queued job(s): /api/v4/views/refreshes/<uuid[,uuid…]>', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(oneOf: [
                    new OA\Schema(ref: '#/components/schemas/ViewRefresh'),
                    new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/ViewRefresh'))])),
            new OA\Response(response: 400, description: 'Malformed body (INPUT_VALIDATION_ERROR, INVALID_REQUEST), or the relation is not a materialized view (NOT_MATERIALIZED)'),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
            new OA\Response(response: 404, description: 'No such relation (VIEW_NOT_FOUND)'),
            new OA\Response(response: 409, description: 'The view already has a queued or running refresh (JOB_ACTIVE)'),
        ])]
    #[AcceptableContentTypes(['application/json'])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function post_index(): Response
    {
        $body = json_decode(Input::getBody(), true);
        $list = array_is_list($body) ? $body : [$body];

        // Every item is checked before any is queued. Names are looked up with bound
        // values and quoted by the run, so a view made with SQL under a name this API
        // would not give can be refreshed too.
        $ddl = new ViewDdl($this->connection);
        foreach ($list as $item) {
            $kind = $ddl->kind($item['schema'], $item['view']);
            if ($kind === null) {
                throw new GC2Exception("View not found: {$item['schema']}.{$item['view']}", 404, null, 'VIEW_NOT_FOUND');
            }
            if ($kind !== 'm') {
                throw new GC2Exception("{$item['schema']}.{$item['view']} is not a materialized view. Only a materialized view is refreshed.", 400, null, 'NOT_MATERIALIZED');
            }
        }
        $rows = $this->jobs->queue(
            array_map(fn($item) => ['schema' => $item['schema'], 'view' => $item['view'], 'concurrently' => !empty($item['concurrently'])], $list),
            $this->route->jwt['data']['uid'],
        );
        $presented = array_map(ViewRefreshJob::present(...), $rows);
        return new AcceptedResponse(count($presented) === 1 ? $presented[0] : $presented,
            location: self::BASE . implode(',', array_column($rows, 'uuid')));
    }

    #[OA\Get(path: '/api/v4/views/refreshes/{uuid}', operationId: 'getViewRefresh', description: 'A refresh job (object), or several by comma separated uuids (array).', tags: ['View'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'One uuid, or several comma separated. A single uuid answers an object, a list answers an array.', schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Ok', content: new OA\JsonContent(oneOf: [
                new OA\Schema(ref: '#/components/schemas/ViewRefresh'),
                new OA\Schema(type: 'array', items: new OA\Items(ref: '#/components/schemas/ViewRefresh'))])),
            new OA\Response(response: 400, description: 'Not a uuid (INVALID_REQUEST)'),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
            new OA\Response(response: 404, description: 'No such job (JOB_NOT_FOUND)'),
        ])]
    #[OA\Get(path: '/api/v4/views/refreshes', operationId: 'getViewRefreshes', description: 'Refresh jobs of the database, newest first. Finished jobs are kept for 30 days by default.', tags: ['View'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['pending', 'running', 'succeeded', 'failed', 'cancelled'])),
            new OA\Parameter(name: 'schema', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'view', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Ok', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/ViewRefresh'))),
            new OA\Response(response: 400, description: 'A filter that is not a single value, or an unknown status (INVALID_REQUEST)'),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
        ])]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        if (!empty($this->route->getParam('uuid'))) {
            $presented = array_map(fn($u) => ViewRefreshJob::present($this->known($u)), $this->uuids());
            return $this->getResponse($presented, single: count($presented) === 1);
        }
        $rows = $this->jobs->list(
            status: Input::get('status') ?: null,
            schema: Input::get('schema') ?: null,
            view: Input::get('view') ?: null,
        );
        return $this->getResponse(array_map(ViewRefreshJob::present(...), $rows));
    }

    #[OA\Delete(path: '/api/v4/views/refreshes/{uuid}', operationId: 'deleteViewRefresh', description: 'Cancel a refresh job, or several by comma separated uuids. A pending job is cancelled at once. A running refresh is stopped by its run within seconds, and the view keeps the data it had. A finished job is left as it is. The job row is kept.', tags: ['View'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'One uuid, or several comma separated.', schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 202, description: 'A running refresh is being stopped; GET the job to see it end as cancelled'),
            new OA\Response(response: 204, description: 'Cancelled, or already finished'),
            new OA\Response(response: 400, description: 'Not a uuid, or none given (INVALID_REQUEST)'),
            new OA\Response(response: 403, description: 'Caller is not the database owner (SUPER_USER_ONLY)'),
            new OA\Response(response: 404, description: 'No such job (JOB_NOT_FOUND); nothing is cancelled'),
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
        return $this->jobs->get($uuid) ?? throw new GC2Exception('Refresh job not found', 404, null, 'JOB_NOT_FOUND');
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
            foreach (['status', 'schema', 'view'] as $param) {
                $value = Input::get($param);
                if ($value !== null && !is_scalar($value)) {
                    throw new GC2Exception("The $param filter must be a single value", 400, null, 'INVALID_REQUEST');
                }
            }
            $status = Input::get('status');
            if ($status && !in_array($status, self::STATUSES, true)) {
                throw new GC2Exception('Unknown status. One of: ' . implode(', ', self::STATUSES), 400, null, 'INVALID_REQUEST');
            }
        }
    }

    private static function getAssert(): Assert\Collection
    {
        $name = [new Assert\NotBlank(), new Assert\Type('string')];
        return new Assert\Collection(
            fields: [
                'schema' => new Assert\Required($name),
                'view' => new Assert\Required($name),
                'concurrently' => new Assert\Optional(new Assert\Type('boolean')),
            ],
            allowExtraFields: false,
        );
    }

    #[Override]
    public function put_index(): Response
    {
        throw new GC2Exception('A refresh job is not changed. Cancel it (DELETE) and queue another.', 405, null, 'METHOD_NOT_ALLOWED');
    }

    #[Override]
    public function patch_index(): Response
    {
        throw new GC2Exception('A refresh job is not changed. Cancel it (DELETE) and queue another.', 405, null, 'METHOD_NOT_ALLOWED');
    }
}
