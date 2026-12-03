<?php

use Codeception\Util\HttpCode;

/**
 * Tests app/api/v4/controllers/SearchJobs.php and app/scripts/search_worker.php:
 * queued search index builds (docs/superpowers/specs/2026-12-03-search-index-jobs-design.md).
 *
 * A job builds beside the live index and switches the search name over when it is
 * complete, so the old index answers until then and a failed job changes nothing.
 * The test runs the worker script itself, for its own database. Needs
 * OpenSearch/Elasticsearch, as SearchV4ApiCest does.
 */
class SearchJobV4ApiCest
{
    private DateTime $date;
    private string $password = 'A1abcabcabc';
    private string $userId;
    private string $token;
    private string $subUserToken;
    private string $schemaName;

    public function __construct()
    {
        $this->date = new DateTime();
        $this->schemaName = 'search_job_test_' . $this->date->getTimestamp();
    }

    private function owner(ApiTester $I): void
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->haveHttpHeader('Content-Type', 'application/json');
    }

    private function searchUri(string $table): string
    {
        return '/api/v4/schemas/' . $this->schemaName . '/tables/' . $table . '/search';
    }

    private function createTable(ApiTester $I, string $table): void
    {
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
            'name' => $table,
            'columns' => [['name' => 'gid', 'type' => 'serial'], ['name' => 'name', 'type' => 'varchar']],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables/' . $table . '/constraints', json_encode([
            'constraint' => 'primary', 'columns' => ['gid'],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    private function insert(ApiTester $I, string $table, string $name): void
    {
        $I->sendPOST('/api/v4/sql', json_encode([
            'q' => 'INSERT INTO "' . $this->schemaName . '"."' . $table . '" (name) VALUES (\'' . $name . '\')',
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    /** Queues a job and returns its uuid. */
    private function queue(ApiTester $I, string $table): string
    {
        $I->sendPOST('/api/v4/search/jobs', json_encode(['schema' => $this->schemaName, 'table' => $table]));
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        return json_decode($I->grabResponse(), true)['uuid'];
    }

    /** One worker tick for this test's database only. */
    private function runWorker(ApiTester $I): void
    {
        exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/search_worker.php') . ' ' . escapeshellarg($this->userId) . ' 2>&1', $out, $code);
        $I->assertSame(0, $code, implode("\n", $out));
    }

    private function job(ApiTester $I, string $uuid): array
    {
        $I->sendGET('/api/v4/search/jobs/' . $uuid);
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true);
    }

    private function hits(ApiTester $I, string $table, string $name): int
    {
        $I->sendPOST($this->searchUri($table), json_encode(['query' => ['term' => ['properties.name.keyword' => $name]]]));
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true)['hits']['total']['value'];
    }

    public function shouldPrepare(ApiTester $I)
    {
        $ts = $this->date->getTimestamp();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'Search job test ' . $ts, 'email' => 'searchjob' . $ts . '@example.com', 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        $this->owner($I);
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schemaName]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        foreach (['poi', 'putbuilt', 'gone', 'second'] as $table) {
            $this->createTable($I, $table);
            $this->insert($I, $table, 'Findme');
        }
        // No primary key, and no gid column for the "a view has a gid" bet to land on
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
            'name' => 'nokey', 'columns' => [['name' => 'name', 'type' => 'varchar']],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);

        // A sub-user, to see that the resource is the owner's
        $I->sendPOST('/api/v2/session/start', json_encode([
            'user' => $this->userId, 'password' => $this->password, 'schema' => 'public',
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $I->capturePHPSESSID());
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'search job sub ' . $ts, 'email' => 'searchjobsub' . $ts . '@example.com',
            'password' => $this->password, 'subuser' => true,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $subUserId = json_decode($I->grabResponse())->data->screenname;
        $I->deleteHeader('Cookie');
        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $subUserId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->subUserToken = json_decode($I->grabResponse())->access_token;
    }

    public function shouldQueueRunAndSearch(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST('/api/v4/search/jobs', json_encode(['schema' => $this->schemaName, 'table' => 'poi']));
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $queued = json_decode($I->grabResponse(), true);
        $uuid = $queued['uuid'];
        $I->seeHttpHeader('Location', '/api/v4/search/jobs/' . $uuid);
        $I->assertSame('pending', $queued['status']);
        $I->assertSame($this->userId . '_' . $this->schemaName . '_poi', $queued['index']);
        $I->assertSame($this->schemaName, $queued['schema']);
        $I->assertSame('poi', $queued['table']);
        $I->assertSame(0, $queued['indexed']);
        $I->assertFalse($queued['stale']);
        $I->assertSame('/api/v4/search/jobs/' . $uuid, $queued['_links']['self']);

        // Nothing is searchable before the worker has run
        $I->sendPOST($this->searchUri('poi'), json_encode(['query' => ['match_all' => new stdClass()]]));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'INDEX_NOT_FOUND']);

        $this->runWorker($I);

        $job = $this->job($I, $uuid);
        $I->assertSame('succeeded', $job['status'], (string)$job['error']);
        $I->assertSame(1, $job['indexed']);
        $I->assertFalse($job['errors']);
        $I->assertSame([], $job['errors_in']);
        $I->assertNotNull($job['started']);
        $I->assertNotNull($job['finished']);
        $I->assertSame(1, $this->hits($I, 'poi', 'Findme'));
    }

    /** The point of building beside: searches are answered by the old index until the switch. */
    public function shouldKeepOldIndexSearchableUntilTheNewOneIsBuilt(ApiTester $I)
    {
        $this->owner($I);
        $this->insert($I, 'poi', 'Later');
        $uuid = $this->queue($I, 'poi');

        $I->assertSame(1, $this->hits($I, 'poi', 'Findme'), 'the old index answers while the job is pending');
        $I->assertSame(0, $this->hits($I, 'poi', 'Later'));

        $this->runWorker($I);

        $I->assertSame('succeeded', $this->job($I, $uuid)['status']);
        $I->assertSame(1, $this->hits($I, 'poi', 'Findme'));
        $I->assertSame(1, $this->hits($I, 'poi', 'Later'));
        $I->assertSame(2, $this->job($I, $uuid)['indexed']);
    }

    /** An index built with PUT carries the search name itself; a job takes it over, and PUT and DELETE work after. */
    public function shouldTakeOverAnIndexBuiltWithPut(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPUT($this->searchUri('putbuilt'));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame(1, $this->hits($I, 'putbuilt', 'Findme'));

        $this->insert($I, 'putbuilt', 'Later');
        $uuid = $this->queue($I, 'putbuilt');
        $this->runWorker($I);
        $I->assertSame('succeeded', $this->job($I, $uuid)['status']);
        $I->assertSame(1, $this->hits($I, 'putbuilt', 'Later'));

        // The search name is an alias now: the synchronous build still works on it
        $this->insert($I, 'putbuilt', 'Third');
        $I->sendPUT($this->searchUri('putbuilt'));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['message' => 'Indexed 3 documents']);
        $I->assertSame(1, $this->hits($I, 'putbuilt', 'Third'));

        // ... and so does a job after that, and dropping what a job built
        $uuid = $this->queue($I, 'putbuilt');
        $this->runWorker($I);
        $I->assertSame('succeeded', $this->job($I, $uuid)['status']);
        $I->sendDELETE($this->searchUri('putbuilt'));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendPOST($this->searchUri('putbuilt'), json_encode(['query' => ['match_all' => new stdClass()]]));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'INDEX_NOT_FOUND']);
    }

    public function shouldRejectSecondJobAndPutWhileActiveAndCancelPending(ApiTester $I)
    {
        $this->owner($I);
        $uuid = $this->queue($I, 'second');

        $I->sendPOST('/api/v4/search/jobs', json_encode(['schema' => $this->schemaName, 'table' => 'second']));
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->seeResponseContainsJson(['errorCode' => 'JOB_ACTIVE']);
        $I->sendPUT($this->searchUri('second'));
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->seeResponseContainsJson(['errorCode' => 'JOB_ACTIVE']);

        $I->sendDELETE('/api/v4/search/jobs/' . $uuid);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
        $job = $this->job($I, $uuid);
        $I->assertSame('cancelled', $job['status']);
        $I->assertNotNull($job['cancel_requested']);
        // Cancelling again is a no-op, and a cancelled job is not built
        $I->sendDELETE('/api/v4/search/jobs/' . $uuid);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
        $this->runWorker($I);
        $I->assertSame('cancelled', $this->job($I, $uuid)['status']);
        // The relation is free again
        $I->sendPUT($this->searchUri('second'));
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    public function shouldRejectBadRequests(ApiTester $I)
    {
        $this->owner($I);
        $post = fn($body) => $I->sendPOST('/api/v4/search/jobs', is_string($body) ? $body : json_encode($body));

        $post(['schema' => $this->schemaName, 'table' => 'nosuchtable']);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'TABLE_NOT_FOUND']);

        $post(['schema' => $this->schemaName, 'table' => 'nokey']);
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INDEX_BUILD_ERROR']);

        foreach ([
                     ['schema' => $this->schemaName],
                     ['schema' => $this->schemaName, 'table' => 'poi', 'extra' => 1],
                     ['schema' => $this->schemaName, 'table' => 'po"i'],
                     ['schema' => $this->schemaName, 'table' => 7],
                     [],
                     'null',
                     '"poi"',
                 ] as $bad) {
            $post($bad);
            $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        }

        // One bad entry in a list queues none of it
        $post([['schema' => $this->schemaName, 'table' => 'gone'], ['schema' => $this->schemaName, 'table' => 'nosuchtable']]);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendGET('/api/v4/search/jobs?table=gone');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame([], json_decode($I->grabResponse(), true));

        $I->sendGET('/api/v4/search/jobs/00000000-0000-0000-0000-000000000000');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'JOB_NOT_FOUND']);
        $I->sendGET('/api/v4/search/jobs/not-a-uuid');
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->sendDELETE('/api/v4/search/jobs/00000000-0000-0000-0000-000000000000');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendDELETE('/api/v4/search/jobs');
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->sendGET('/api/v4/search/jobs?status[]=pending');
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
    }

    public function shouldQueueArrayAndReadSeveral(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST('/api/v4/search/jobs', json_encode([
            ['schema' => $this->schemaName, 'table' => 'poi'],
            ['schema' => $this->schemaName, 'table' => 'gone'],
        ]));
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $queued = json_decode($I->grabResponse(), true);
        $I->assertCount(2, $queued);
        $uuids = array_column($queued, 'uuid');
        $I->seeHttpHeader('Location', '/api/v4/search/jobs/' . implode(',', $uuids));

        $I->sendGET('/api/v4/search/jobs/' . implode(',', $uuids));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame($uuids, array_column(json_decode($I->grabResponse(), true), 'uuid'));

        $I->sendGET('/api/v4/search/jobs?status=pending');
        $I->seeResponseCodeIs(HttpCode::OK);
        $pending = json_decode($I->grabResponse(), true);
        $I->assertTrue(array_is_list($pending));
        $I->assertEqualsCanonicalizing($uuids, array_column($pending, 'uuid'));

        $I->sendGET('/api/v4/search/jobs?table=gone&schema=' . $this->schemaName);
        $I->assertSame([$uuids[1]], array_column(json_decode($I->grabResponse(), true), 'uuid'));

        $I->sendGET('/api/v4/search/jobs');
        $all = json_decode($I->grabResponse(), true);
        $created = array_column($all, 'created');
        $sorted = $created;
        rsort($sorted);
        $I->assertSame($sorted, $created, 'newest first');

        // batchPerDb is 1 by default: one tick builds one job, the next tick the other
        $this->runWorker($I);
        $this->runWorker($I);
        foreach ($uuids as $uuid) {
            $I->assertSame('succeeded', $this->job($I, $uuid)['status']);
        }
    }

    /** A relation dropped after its job was queued: the job fails, and what was searchable stays so. */
    public function shouldFailWhenRelationIsGoneAndKeepOldIndex(ApiTester $I)
    {
        $this->owner($I);
        $I->assertSame(1, $this->hits($I, 'gone', 'Findme'));
        $uuid = $this->queue($I, 'gone');
        $I->sendDELETE('/api/v4/schemas/' . $this->schemaName . '/tables/gone');
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);

        $this->runWorker($I);

        $job = $this->job($I, $uuid);
        $I->assertSame('failed', $job['status']);
        $I->assertNotEmpty($job['error']);
        $I->assertNotNull($job['finished']);

        $I->sendPOST('/api/v4/search/jobs', json_encode(['schema' => $this->schemaName, 'table' => 'gone']));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);

        // The index of the first build is still what the search name points at
        $this->createTable($I, 'gone');
        $I->assertSame(1, $this->hits($I, 'gone', 'Findme'));
    }

    public function shouldForbidSubUser(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->subUserToken);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/search/jobs', json_encode(['schema' => $this->schemaName, 'table' => 'poi']));
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->sendGET('/api/v4/search/jobs');
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->sendDELETE('/api/v4/search/jobs/00000000-0000-0000-0000-000000000000');
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    public function shouldRejectRequestWithoutToken(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->sendGET('/api/v4/search/jobs');
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
    }

    public function shouldAnswerPreflight(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Access-Control-Request-Method', 'POST');
        $I->sendOPTIONS('/api/v4/search/jobs');
        $I->seeResponseCodeIsSuccessful();
        $I->sendOPTIONS('/api/v4/search/jobs/00000000-0000-0000-0000-000000000000');
        $I->seeResponseCodeIsSuccessful();
        $I->deleteHeader('Access-Control-Request-Method');
    }

    public function shouldCleanUp(ApiTester $I)
    {
        $this->owner($I);
        foreach (['poi', 'second', 'gone'] as $table) {
            $I->sendDELETE($this->searchUri($table));
            $I->seeResponseCodeIs(HttpCode::OK);
        }
    }
}
