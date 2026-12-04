<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\models\ViewRefreshJob;
use Codeception\Test\Unit;

/**
 * The queue of materialized view refreshes (app/models/ViewRefreshJob.php,
 * settings.view_refresh_jobs). Against mydb; every row it writes carries its own
 * schema name and is deleted afterwards.
 */
class ViewRefreshJobTest extends Unit
{
    private string $schema;
    private ViewRefreshJob $jobs;

    protected function _before(): void
    {
        $this->schema = 'vrj_test_' . uniqid();
        $this->jobs = new ViewRefreshJob(connection: new Connection(database: 'mydb'));
    }

    protected function _after(): void
    {
        $res = $this->jobs->prepare("DELETE FROM settings.view_refresh_jobs WHERE schema_name LIKE :s");
        $this->jobs->execute($res, ['s' => $this->schema . '%']);
    }

    private function item(string $view = 'v', bool $concurrently = false, ?string $schema = null): array
    {
        return ['schema' => $schema ?? $this->schema, 'view' => $view, 'concurrently' => $concurrently];
    }

    private function sql(string $sql, array $params = []): void
    {
        $res = $this->jobs->prepare($sql);
        $this->jobs->execute($res, $params);
    }

    /** Claims until the job is this test's own: other pending rows in mydb are put back. */
    private function claim(?ViewRefreshJob $jobs = null): ?array
    {
        $jobs ??= $this->jobs;
        $res = $jobs->prepare("SELECT count(*) FROM settings.view_refresh_jobs WHERE status = 'pending' AND schema_name NOT LIKE :s");
        $jobs->execute($res, ['s' => $this->schema . '%']);
        if ((int)$res->fetchColumn() > 0) {
            $this->markTestSkipped('mydb has pending refresh jobs of its own; claiming here would take them');
        }
        return $jobs->claimOne('test-host');
    }

    public function testQueueReturnsPendingRows(): void
    {
        $rows = $this->jobs->queue([$this->item('a'), $this->item('b', true)], 'tester');
        $this->assertCount(2, $rows);
        $this->assertSame('pending', $rows[0]['status']);
        $this->assertSame('a', $rows[0]['relation_name']);
        $this->assertSame('tester', $rows[0]['username']);
        $this->assertTrue(ViewRefreshJob::present($rows[1])['concurrently']);
        $this->assertSame($rows[0], $this->jobs->get($rows[0]['uuid']));
        $this->assertNull($this->jobs->get('00000000-0000-0000-0000-000000000000'));
    }

    public function testQueueRefusesASecondActiveJobForTheSameView(): void
    {
        $this->jobs->queue([$this->item('a')], null);
        try {
            $this->jobs->queue([$this->item('b'), $this->item('a')], null);
            $this->fail('expected JOB_ACTIVE');
        } catch (GC2Exception $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertSame('JOB_ACTIVE', $e->getErrorCode());
        }
        $this->assertCount(0, $this->jobs->list(schema: $this->schema, view: 'b'), 'nothing of a refused batch is queued');
    }

    public function testQueueRefusesNothingItCannotQuote(): void
    {
        $schema = $this->schema . '_Æ"x';
        $row = $this->jobs->queue([$this->item('Vi"ew', schema: $schema)], null)[0];
        $read = $this->jobs->get($row['uuid']);
        $this->assertSame($schema, $read['schema_name']);
        $this->assertSame('Vi"ew', $read['relation_name']);
    }

    public function testListFiltersAndIsNewestFirst(): void
    {
        $a = $this->jobs->queue([$this->item('a')], null)[0];
        $this->sql("UPDATE settings.view_refresh_jobs SET created = now() - interval '1 hour' WHERE uuid = :u", ['u' => $a['uuid']]);
        $b = $this->jobs->queue([$this->item('b')], null)[0];
        $this->assertSame([$b['uuid'], $a['uuid']], array_column($this->jobs->list(schema: $this->schema), 'uuid'));
        $this->assertSame([$a['uuid']], array_column($this->jobs->list(schema: $this->schema, view: 'a'), 'uuid'));
        $this->assertSame([], $this->jobs->list(status: 'running', schema: $this->schema));
    }

    public function testClaimOneTakesTheOldestPendingAndMarksItRunning(): void
    {
        $a = $this->jobs->queue([$this->item('a')], null)[0];
        $this->sql("UPDATE settings.view_refresh_jobs SET created = now() - interval '1 hour' WHERE uuid = :u", ['u' => $a['uuid']]);
        $this->jobs->queue([$this->item('b')], null);
        $claimed = $this->claim();
        $this->assertSame($a['uuid'], $claimed['uuid']);
        $this->assertSame('running', $claimed['status']);
        $this->assertSame('test-host', $claimed['host']);
        $this->assertNotNull($claimed['started']);
        $this->assertNotNull($claimed['heartbeat']);
    }

    public function testClaimOneReturnsNullWhenNothingWaits(): void
    {
        $this->assertNull($this->claim());
    }

    public function testTwoSessionsNeverClaimTheSameJob(): void
    {
        $a = $this->jobs->queue([$this->item('a')], null)[0];
        $other = new ViewRefreshJob(connection: new Connection(database: 'mydb'), ownSession: true);
        try {
            // This session holds the row, as a claim in progress does
            $this->jobs->begin();
            $this->sql("SELECT 1 FROM settings.view_refresh_jobs WHERE uuid = :u FOR UPDATE", ['u' => $a['uuid']]);
            $this->assertNull($this->claim($other), 'a row another session is claiming is skipped, not waited for');
            $this->jobs->rollback();
            $this->assertSame($a['uuid'], $this->claim($other)['uuid']);
        } finally {
            $other->close();
        }
    }

    public function testHeartbeatOnlyTouchesARunningRow(): void
    {
        $a = $this->jobs->queue([$this->item('a')], null)[0];
        $this->assertSame(0, $this->jobs->heartbeat($a['uuid']), 'pending');
        $this->claim();
        $this->assertSame(1, $this->jobs->heartbeat($a['uuid']));
        $this->jobs->finish($a['uuid'], 'succeeded', null);
        $this->assertSame(0, $this->jobs->heartbeat($a['uuid']), 'finished');
    }

    public function testRequestCancelOnPendingRunningAndFinished(): void
    {
        $a = $this->jobs->queue([$this->item('a')], null)[0];
        $this->assertFalse($this->jobs->isCancelRequested($a['uuid']));
        $this->assertSame('cancelled', $this->jobs->requestCancel($a['uuid']));
        $this->assertSame('cancelled', $this->jobs->get($a['uuid'])['status']);
        $this->assertSame('noop', $this->jobs->requestCancel($a['uuid']));

        $b = $this->jobs->queue([$this->item('b')], null)[0];
        $this->claim();
        $this->assertSame('requested', $this->jobs->requestCancel($b['uuid']));
        $this->assertSame('running', $this->jobs->get($b['uuid'])['status']);
        $this->assertTrue($this->jobs->isCancelRequested($b['uuid']));
    }

    public function testFinishOnlyFinishesARunningRow(): void
    {
        $a = $this->jobs->queue([$this->item('a')], null)[0];
        $this->jobs->finish($a['uuid'], 'failed', 'too early');
        $this->assertSame('pending', $this->jobs->get($a['uuid'])['status']);
        $this->claim();
        $this->jobs->finish($a['uuid'], 'failed', 'boom');
        $row = $this->jobs->get($a['uuid']);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('boom', $row['error']);
        $this->assertNotNull($row['finished']);
        $this->jobs->finish($a['uuid'], 'succeeded', null);
        $this->assertSame('failed', $this->jobs->get($a['uuid'])['status'], 'a finished job stays as it ended');
        $this->expectException(InvalidArgumentException::class);
        $this->jobs->finish($a['uuid'], 'done', null);
    }

    public function testCountRunningOnHostAndHasPending(): void
    {
        $before = $this->jobs->countRunningOnHost('test-host');
        $this->jobs->queue([$this->item('a')], null);
        $this->assertTrue($this->jobs->hasPending());
        $this->claim();
        $this->assertSame($before + 1, $this->jobs->countRunningOnHost('test-host'));
        $this->assertSame(0, $this->jobs->countRunningOnHost('vrj-no-such-host'));
    }

    public function testStaleRunningFindsOldAndNullHeartbeats(): void
    {
        $rows = $this->jobs->queue([$this->item('old'), $this->item('fresh'), $this->item('none')], null);
        foreach (['11 minutes', '9 minutes', null] as $i => $age) {
            $this->sql("UPDATE settings.view_refresh_jobs SET status = 'running', heartbeat = " . ($age ? "now() - interval '$age'" : "NULL") . " WHERE uuid = :u", ['u' => $rows[$i]['uuid']]);
        }
        $stale = array_filter($this->jobs->staleRunning(), fn($r) => $r['schema_name'] === $this->schema);
        $names = array_column($stale, 'relation_name');
        sort($names);
        $this->assertSame(['none', 'old'], $names);
    }

    public function testFailStaleMarksFailedWithReason(): void
    {
        $a = $this->jobs->queue([$this->item('a')], null)[0];
        $this->claim();
        $this->jobs->failStale($a['uuid']);
        $row = $this->jobs->get($a['uuid']);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('stale: no heartbeat', $row['error']);
        $this->assertNotNull($row['finished']);
    }

    public function testPresentShape(): void
    {
        $a = $this->jobs->queue([$this->item('a')], 'tester')[0];
        $this->claim();
        $p = ViewRefreshJob::present($this->jobs->get($a['uuid']));
        $this->assertSame(['uuid', 'schema', 'view', 'concurrently', 'status', 'stale', 'error', 'username', 'host',
            'created', 'started', 'finished', 'heartbeat', 'cancel_requested', '_links'], array_keys($p));
        $this->assertSame($this->schema, $p['schema']);
        $this->assertSame('a', $p['view']);
        $this->assertFalse($p['concurrently']);
        $this->assertFalse($p['stale']);
        $this->assertSame('/api/v4/views/refreshes/' . $a['uuid'], $p['_links']['self']);
        $this->assertSame("/api/v4/schemas/$this->schema/views/a", $p['_links']['view']);

        $this->sql("UPDATE settings.view_refresh_jobs SET heartbeat = now() - interval '4 minutes' WHERE uuid = :u", ['u' => $a['uuid']]);
        $this->assertFalse(ViewRefreshJob::present($this->jobs->get($a['uuid']))['stale']);
        $this->sql("UPDATE settings.view_refresh_jobs SET heartbeat = now() - interval '6 minutes' WHERE uuid = :u", ['u' => $a['uuid']]);
        $this->assertTrue(ViewRefreshJob::present($this->jobs->get($a['uuid']))['stale']);
        $this->jobs->finish($a['uuid'], 'succeeded', null);
        $this->assertFalse(ViewRefreshJob::present($this->jobs->get($a['uuid']))['stale'], 'only a running job can be stale');
    }

    public function testPurgeFinishedKeepsRecentAndActive(): void
    {
        $rows = $this->jobs->queue([$this->item('old'), $this->item('recent'), $this->item('active')], null);
        $this->sql("UPDATE settings.view_refresh_jobs SET status = 'succeeded', finished = now() - interval '40 days' WHERE uuid = :u", ['u' => $rows[0]['uuid']]);
        $this->sql("UPDATE settings.view_refresh_jobs SET status = 'failed', finished = now() - interval '2 days' WHERE uuid = :u", ['u' => $rows[1]['uuid']]);
        $this->assertGreaterThanOrEqual(1, $this->jobs->purgeFinished(30));
        $this->assertNull($this->jobs->get($rows[0]['uuid']));
        $this->assertNotNull($this->jobs->get($rows[1]['uuid']));
        $this->assertNotNull($this->jobs->get($rows[2]['uuid']));
    }
}
