<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Util\HttpCode;

/**
 * Tests app/api/v4/controllers/ViewRefresh.php: refresh jobs for materialized views
 * (docs/superpowers/specs/2026-12-04-views-api-design.md). A job is queued through the
 * API and run by app/scripts/view_refresh_worker.php, which the tests start for their
 * own database as cron would.
 */
class ViewRefreshV4ApiCest
{
    private const string BASE = '/api/v4/views/refreshes';

    private DateTime $date;
    private string $password = 'A1abcabcabc';
    private string $userId;
    private string $token;
    private string $subUserToken;
    private string $schemaName;
    private string $first;
    private string $second;
    private string $third;

    public function __construct()
    {
        $this->date = new DateTime();
        $this->schemaName = 'refresh_test_' . $this->date->getTimestamp();
    }

    private function owner(ApiTester $I): void
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
    }

    private function src(): string
    {
        return $this->schemaName . '.src';
    }

    private function item(string $view, array $more = []): array
    {
        return ['schema' => $this->schemaName, 'view' => $view] + $more;
    }

    private function job(ApiTester $I, string $uuid): array
    {
        $I->sendGET(self::BASE . '/' . $uuid);
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true);
    }

    /** Ticks as cron would, for this database only, until the job has ended (at most 30 s). */
    private function runUntilEnded(ApiTester $I, string $uuid): array
    {
        $tick = 'php ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/view_refresh_worker.php') . ' ' . escapeshellarg($this->userId) . ' 2>&1';
        for ($i = 0; $i < 30; $i++) {
            $out = [];
            exec($tick, $out, $code);
            $I->assertSame(0, $code, implode("\n", $out));
            for ($j = 0; $j < 5; $j++) {
                $job = $this->job($I, $uuid);
                if (!in_array($job['status'], ['pending', 'running'], true)) {
                    return $job;
                }
                usleep(200000);
            }
        }
        return $this->job($I, $uuid);
    }

    private function pending(ApiTester $I): int
    {
        $I->sendGET(self::BASE . '?schema=' . $this->schemaName . '&status=pending');
        $I->seeResponseCodeIs(HttpCode::OK);
        return count(json_decode($I->grabResponse(), true));
    }

    public function shouldPrepare(ApiTester $I)
    {
        $ts = $this->date->getTimestamp();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'Refresh test ' . $ts, 'email' => 'refreshtest' . $ts . '@example.com', 'password' => $this->password,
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
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
            'name' => 'src',
            'columns' => [['name' => 'gid', 'type' => 'int4'], ['name' => 'name', 'type' => 'text'], ['name' => 'the_geom', 'type' => 'geometry(Point,4326)']],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/v4/sql', json_encode([
            'q' => "INSERT INTO {$this->src()} (gid, name, the_geom) VALUES (1, 'a', ST_GeomFromText('POINT(1 1)', 4326)), (2, 'b', ST_GeomFromText('POINT(2 2)', 4326))",
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);

        $I->sendPOST('/api/v2/session/start', json_encode([
            'user' => $this->userId, 'password' => $this->password, 'schema' => 'public',
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $I->capturePHPSESSID());
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'refresh sub ' . $ts, 'email' => 'refreshsub' . $ts . '@example.com',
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

        $this->owner($I);
        foreach ([['v_plain', false], ['m_one', true], ['m_two', true], ['m_three', true]] as [$name, $materialized]) {
            $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/views', json_encode([
                'name' => $name, 'definition' => "SELECT gid, name FROM {$this->schemaName}.src", 'materialized' => $materialized,
            ]));
            $I->seeResponseCodeIs(HttpCode::CREATED);
        }
    }

    // /api/v4/views/(action) belongs to the View controller; "refreshes" must not land there
    public function theRouteIsNotShadowedByTheViewController(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET(self::BASE);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame([], json_decode($I->grabResponse(), true));
    }

    public function shouldQueueARefresh(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST(self::BASE, json_encode($this->item('m_one')));
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $job = json_decode($I->grabResponse(), true);
        $this->first = $job['uuid'];
        $I->assertSame(self::BASE . '/' . $this->first, $I->grabHttpHeader('Location'));
        $I->assertSame('pending', $job['status']);
        $I->assertFalse($job['concurrently']);
        $I->assertSame($this->schemaName, $job['schema']);
        $I->assertSame('m_one', $job['view']);
        $I->assertSame('/api/v4/schemas/' . $this->schemaName . '/views/m_one', $job['_links']['view']);
        $I->assertSame(self::BASE . '/' . $this->first, $job['_links']['self']);
    }

    public function aSecondJobForTheSameViewIsRefused(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST(self::BASE, json_encode($this->item('m_one')));
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->seeResponseContainsJson(['errorCode' => 'JOB_ACTIVE']);
    }

    public function shouldRunTheJobAndPopulateTheView(ApiTester $I)
    {
        $this->owner($I);
        $job = $this->runUntilEnded($I, $this->first);
        $I->assertSame('succeeded', $job['status']);
        $I->assertNotNull($job['finished']);
        $I->assertFalse($job['stale']);
        $I->assertNull($job['error']);
        $I->sendGET('/api/v4/schemas/' . $this->schemaName . '/views/m_one');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertTrue(json_decode($I->grabResponse(), true)['populated']);
        // And it can be read
        $I->sendPOST('/api/v4/sql', json_encode(['q' => "SELECT count(*) AS n FROM {$this->schemaName}.m_one"]));
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    public function shouldQueueAList(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST(self::BASE, json_encode([$this->item('m_one'), $this->item('m_two')]));
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $jobs = json_decode($I->grabResponse(), true);
        $I->assertCount(2, $jobs);
        [$this->second, $this->third] = array_column($jobs, 'uuid');
        $I->assertSame(['m_one', 'm_two'], array_column($jobs, 'view'));
        $I->assertSame(self::BASE . '/' . $this->second . ',' . $this->third, $I->grabHttpHeader('Location'));
    }

    public function aBadItemQueuesNothing(ApiTester $I)
    {
        $this->owner($I);
        $before = $this->pending($I);
        $I->sendPOST(self::BASE, json_encode([$this->item('m_three'), $this->item('v_plain')]));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'NOT_MATERIALIZED']);
        // m_two is already queued: the list is refused as a whole
        $I->sendPOST(self::BASE, json_encode([$this->item('m_three'), $this->item('m_two')]));
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->seeResponseContainsJson(['errorCode' => 'JOB_ACTIVE']);
        $I->assertSame($before, $this->pending($I));
    }

    public function aPlainViewAndATableAreNotMaterialized(ApiTester $I)
    {
        $this->owner($I);
        foreach (['v_plain', 'src'] as $name) {
            $I->sendPOST(self::BASE, json_encode($this->item($name)));
            $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
            $I->seeResponseContainsJson(['errorCode' => 'NOT_MATERIALIZED']);
        }
    }

    public function anUnknownViewIsNotFound(ApiTester $I)
    {
        $this->owner($I);
        foreach ([$this->item('nope'), ['schema' => 'no_such_schema_' . $this->date->getTimestamp(), 'view' => 'x']] as $body) {
            $I->sendPOST(self::BASE, json_encode($body));
            $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
            $I->seeResponseContainsJson(['errorCode' => 'VIEW_NOT_FOUND']);
        }
    }

    public function shouldRefuseAMalformedBody(ApiTester $I)
    {
        $this->owner($I);
        foreach ([['schema' => $this->schemaName], $this->item('m_three', ['concurrently' => 'yes']), $this->item('m_three', ['extra' => 1]), []] as $body) {
            $I->sendPOST(self::BASE, json_encode($body));
            $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        }
        // A name is looked up, bound and quoted, never built into SQL: an odd one is just not there
        $I->sendPOST(self::BASE, json_encode($this->item('a"b')));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'VIEW_NOT_FOUND']);
    }

    public function shouldCancelAPendingJob(ApiTester $I)
    {
        $this->owner($I);
        $I->sendDELETE(self::BASE . '/' . $this->third);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
        $job = $this->job($I, $this->third);
        $I->assertSame('cancelled', $job['status']);
        $I->assertNotNull($job['cancel_requested']);
    }

    public function deletingAFinishedJobIsNoError(ApiTester $I)
    {
        $this->owner($I);
        $I->sendDELETE(self::BASE . '/' . $this->first);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
        $I->assertSame('succeeded', $this->job($I, $this->first)['status']);
    }

    public function shouldGetSeveralByCommaList(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET(self::BASE . '/' . $this->first . ',' . $this->second);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame([$this->first, $this->second], array_column(json_decode($I->grabResponse(), true), 'uuid'));
    }

    public function unknownAndMalformedUuids(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET(self::BASE . '/00000000-0000-4000-8000-000000000000');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'JOB_NOT_FOUND']);
        $I->sendGET(self::BASE . '/not-a-uuid');
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INVALID_REQUEST']);
        // One unknown uuid in a list cancels none of it
        $I->sendDELETE(self::BASE . '/' . $this->second . ',00000000-0000-4000-8000-000000000000');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->assertSame('pending', $this->job($I, $this->second)['status']);
        $I->sendDELETE(self::BASE);
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
    }

    // PostgreSQL refuses to refresh concurrently a view that has never held data. The
    // job says so; nothing is checked up front that the database checks itself.
    public function concurrentlyOnAnUnpopulatedViewFailsWithTheReason(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST(self::BASE, json_encode($this->item('m_two', ['concurrently' => true])));
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $queued = json_decode($I->grabResponse(), true);
        $I->assertTrue($queued['concurrently']);
        $job = $this->runUntilEnded($I, $queued['uuid']);
        $I->assertSame('failed', $job['status']);
        $I->assertStringContainsString('CONCURRENTLY', $job['error']);
        // The older job for m_one ran in the same ticks
        $I->assertSame('succeeded', $this->runUntilEnded($I, $this->second)['status']);
    }

    public function shouldFilterTheList(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET(self::BASE . '?schema=' . $this->schemaName . '&view=m_one&status=succeeded');
        $I->seeResponseCodeIs(HttpCode::OK);
        $rows = json_decode($I->grabResponse(), true);
        $I->assertSame([$this->second, $this->first], array_column($rows, 'uuid'), 'newest first');
        $I->sendGET(self::BASE . '?view=m_two');
        $I->assertSame(['m_two', 'm_two'], array_column(json_decode($I->grabResponse(), true), 'view'));
        $I->sendGET(self::BASE . '?status[]=pending');
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
    }

    // The name rule is for views created here. One made with SQL under another name is
    // still a materialized view, and can be read and refreshed.
    public function aViewWithANameThisApiWouldNotGiveCanBeRefreshed(ApiTester $I)
    {
        $this->owner($I);
        // Straight in the database: no API creates a view under such a name
        $connection = new \app\inc\Connection(database: $this->userId);
        $model = new \app\inc\Model(connection: $connection);
        $model->execute($model->prepare("CREATE MATERIALIZED VIEW \"{$this->schemaName}\".\"m-Dash 1\" AS SELECT gid FROM {$this->src()} WITH NO DATA"));
        \app\inc\Model::disconnect($connection);
        $I->sendGET('/api/v4/schemas/' . $this->schemaName . '/views/' . rawurlencode('m-Dash 1'));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertFalse(json_decode($I->grabResponse(), true)['populated']);
        $I->sendPOST(self::BASE, json_encode($this->item('m-Dash 1')));
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $job = $this->runUntilEnded($I, json_decode($I->grabResponse(), true)['uuid']);
        $I->assertSame('succeeded', $job['status']);
    }

    public function patchAndPutAreNotAllowed(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPATCH(self::BASE . '/' . $this->first, json_encode(['concurrently' => true]));
        $I->seeResponseCodeIs(HttpCode::METHOD_NOT_ALLOWED);
        $I->sendPUT(self::BASE . '/' . $this->first, json_encode(['concurrently' => true]));
        $I->seeResponseCodeIs(HttpCode::METHOD_NOT_ALLOWED);
    }

    public function subUserIsRefused(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->subUserToken);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendGET(self::BASE);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->seeResponseContainsJson(['errorCode' => 'SUPER_USER_ONLY']);
        $I->sendPOST(self::BASE, json_encode($this->item('m_three')));
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->sendDELETE(self::BASE . '/' . $this->first);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    public function shouldAnswerPreflight(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Origin', 'https://app.example.com');
        $I->haveHttpHeader('Access-Control-Request-Method', 'POST');
        foreach ([self::BASE, self::BASE . '/' . $this->first] as $uri) {
            $I->sendOPTIONS($uri);
            $I->seeResponseCodeIsSuccessful();
        }
    }

    public function backupAndRestoreStillAnswer(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Origin', 'https://app.example.com');
        $I->haveHttpHeader('Access-Control-Request-Method', 'POST');
        $I->sendOPTIONS('/api/v4/views/backup');
        $I->seeResponseCodeIsSuccessful();
        $this->owner($I);
        $I->sendPOST('/api/v4/views/backup', json_encode(['schemas' => [$this->schemaName]]));
        $I->seeResponseCodeIsSuccessful();
    }

    public function shouldCleanUp(ApiTester $I)
    {
        $this->owner($I);
        $I->sendDELETE('/api/v4/schemas/' . $this->schemaName);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
    }
}
