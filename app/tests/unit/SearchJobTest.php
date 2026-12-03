<?php
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\models\SearchJob;
use Codeception\Test\Unit;

/**
 * The search index job queue in settings.search_jobs
 * (docs/superpowers/specs/2026-12-03-search-index-jobs-design.md).
 *
 * Runs against mydb like SeedJobTest, in a schema name of its own, and removes the
 * rows it made.
 */
class SearchJobTest extends Unit
{
    protected UnitTester $tester;
    private string $schema;

    protected function _before(): void
    {
        $this->schema = 'searchjobtest_' . uniqid();
    }

    private function model(): SearchJob
    {
        try {
            $m = new SearchJob(connection: new Connection(database: 'mydb'));
            $m->prepare("SELECT 1 FROM settings.search_jobs LIMIT 1")->execute();
            return $m;
        } catch (Throwable $e) {
            $this->markTestSkipped('mydb not reachable: ' . $e->getMessage());
        }
    }

    protected function _after(): void
    {
        try {
            $m = new SearchJob(connection: new Connection(database: 'mydb'));
            $res = $m->prepare("DELETE FROM settings.search_jobs WHERE schema_name = :s");
            $m->execute($res, ['s' => $this->schema]);
        } catch (Throwable) {
        }
    }

    private function rel(string $table = 't'): array
    {
        return ['schema' => $this->schema, 'table' => $table];
    }

    private function countRows(SearchJob $m, string $table = 't'): int
    {
        $res = $m->prepare("SELECT count(*) AS n FROM settings.search_jobs WHERE schema_name = :s AND relation_name = :t");
        $m->execute($res, ['s' => $this->schema, 't' => $table]);
        return (int)$m->fetchRow($res)['n'];
    }

    public function testQueueThenGetIsPending(): void
    {
        $m = $this->model();
        [$uuid] = $m->queue([$this->rel()], 'tester');
        $row = $m->get($uuid);
        $this->assertSame('pending', $row['status']);
        $this->assertSame(0, (int)$row['indexed']);
        $this->assertSame('tester', $row['username']);
        $this->assertNull($m->get('00000000-0000-0000-0000-000000000000'));
    }

    public function testSecondQueueForSameRelationIs409(): void
    {
        $m = $this->model();
        $m->queue([$this->rel()], 'tester');
        try {
            $m->queue([$this->rel()], 'tester');
            $this->fail('a second active job was queued');
        } catch (GC2Exception $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertSame('JOB_ACTIVE', $e->getErrorCode());
        }
        $this->assertSame(1, $this->countRows($m));
        $this->assertTrue($m->hasActive($this->schema, 't'));
        $this->assertFalse($m->hasActive($this->schema, 'other'));
    }

    public function testQueueArrayIsAllOrNothing(): void
    {
        $m = $this->model();
        try {
            $m->queue([$this->rel('a'), $this->rel('b'), $this->rel('a')], 'tester');
            $this->fail('the same relation twice in one call was queued');
        } catch (GC2Exception $e) {
            $this->assertSame(409, $e->getCode());
        }
        $this->assertSame(0, $this->countRows($m, 'a'));
        $this->assertSame(0, $this->countRows($m, 'b'));
    }

    public function testClaimOneMarksRunningAndNamesBuildIndex(): void
    {
        $m = $this->model();
        [$uuid] = $m->queue([$this->rel()], 'tester');
        $res = $m->prepare("UPDATE settings.search_jobs SET created = '2000-01-01' WHERE uuid = :u");
        $m->execute($res, ['u' => $uuid]);

        $seen = null;
        $row = $m->claimOne('testhost', function (array $r) use (&$seen) {
            $seen = $r;
            return 'x__b1';
        });
        $this->assertSame($uuid, $row['uuid'], 'the oldest pending row is claimed');
        $this->assertSame($this->schema, $seen['schema_name'], 'the namer sees the row it names');
        $this->assertSame('running', $row['status']);
        $this->assertSame('x__b1', $row['build_index']);
        $this->assertSame('testhost', $row['host']);
        $this->assertNotNull($row['started']);
        $this->assertNotNull($row['heartbeat']);
        $this->assertSame('running', $m->get($uuid)['status']);
    }

    public function testHeartbeatReturnsZeroWhenNotRunning(): void
    {
        $m = $this->model();
        [$uuid] = $m->queue([$this->rel()], 'tester');
        $this->assertSame(0, $m->heartbeat($uuid, 5), 'a pending row is not ours to heartbeat');
        $this->setStatus($m, $uuid, 'running');
        $this->assertSame(1, $m->heartbeat($uuid, 7));
        $this->assertSame(7, (int)$m->get($uuid)['indexed']);
    }

    public function testRequestCancelOnPendingRunningFinished(): void
    {
        $m = $this->model();
        [$a] = $m->queue([$this->rel('a')], 'tester');
        $this->assertSame('cancelled', $m->requestCancel($a));
        $this->assertSame('cancelled', $m->get($a)['status']);
        $this->assertNotNull($m->get($a)['finished']);
        $this->assertSame('noop', $m->requestCancel($a));

        [$b] = $m->queue([$this->rel('b')], 'tester');
        $this->setStatus($m, $b, 'running');
        $this->assertFalse($m->isCancelRequested($b));
        $this->assertSame('requested', $m->requestCancel($b));
        $this->assertSame('running', $m->get($b)['status']);
        $this->assertTrue($m->isCancelRequested($b));
    }

    public function testFinishOnlyTouchesRunningRow(): void
    {
        $m = $this->model();
        [$uuid] = $m->queue([$this->rel()], 'tester');
        $m->finish($uuid, 'succeeded', null, 3);
        $this->assertSame('pending', $m->get($uuid)['status']);

        $this->setStatus($m, $uuid, 'running');
        $errorsIn = array_map(fn($i) => ['id' => (string)$i, 'error' => 'x'], range(1, 150));
        $m->finish($uuid, 'succeeded', null, 3, true, $errorsIn);
        $row = $m->get($uuid);
        $this->assertSame('succeeded', $row['status']);
        $this->assertSame(3, (int)$row['indexed']);
        $this->assertNotNull($row['finished']);
        $this->assertCount(100, SearchJob::present($row, 'mydb')['errors_in'], 'errors_in is capped at 100');
    }

    public function testQueueAgainAfterFinishIsAllowed(): void
    {
        $m = $this->model();
        [$uuid] = $m->queue([$this->rel()], 'tester');
        $this->setStatus($m, $uuid, 'running');
        $m->finish($uuid, 'failed', 'boom');
        [$second] = $m->queue([$this->rel()], 'tester');
        $this->assertNotSame($uuid, $second);
    }

    public function testReapStaleFailsOldHeartbeat(): void
    {
        $m = $this->model();
        [$fresh] = $m->queue([$this->rel('fresh')], 'tester');
        [$old] = $m->queue([$this->rel('old')], 'tester');
        $res = $m->prepare("UPDATE settings.search_jobs SET status = 'running', host = 'node7', build_index = 'x__b9',
                            heartbeat = CASE WHEN uuid = :old THEN now() - interval '11 minutes' ELSE now() END
                            WHERE uuid IN (:old, :fresh)");
        $m->execute($res, ['old' => $old, 'fresh' => $fresh]);

        $reaped = array_values(array_filter($m->reapStale(), fn($r) => $r['schema_name'] === $this->schema));
        $this->assertCount(1, $reaped);
        $this->assertSame('x__b9', $reaped[0]['build_index']);
        $row = $m->get($old);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('stale: no heartbeat from node7', $row['error']);
        $this->assertSame('running', $m->get($fresh)['status']);
    }

    public function testListFiltersAndOrder(): void
    {
        $m = $this->model();
        [$a, $b] = $m->queue([$this->rel('a'), $this->rel('b')], 'tester');
        $res = $m->prepare("UPDATE settings.search_jobs SET created = now() - interval '1 hour' WHERE uuid = :u");
        $m->execute($res, ['u' => $a]);
        $this->assertSame([$b, $a], array_column($m->list(null, $this->schema, null), 'uuid'), 'newest first');
        $this->assertSame([$a], array_column($m->list('pending', $this->schema, 'a'), 'uuid'));
        $this->assertSame([], $m->list('failed', $this->schema, null));
    }

    public function testPurgeFinishedRemovesOldFinishedRowsOnly(): void
    {
        $m = $this->model();
        [$oldDone, $newDone, $pending] = $m->queue([$this->rel('a'), $this->rel('b'), $this->rel('c')], 'tester');
        $res = $m->prepare("UPDATE settings.search_jobs SET status = 'succeeded',
                            finished = CASE WHEN uuid = :o THEN now() - interval '31 days' ELSE now() END WHERE uuid IN (:o, :n)");
        $m->execute($res, ['o' => $oldDone, 'n' => $newDone]);
        $res = $m->prepare("UPDATE settings.search_jobs SET created = now() - interval '60 days' WHERE uuid = :p");
        $m->execute($res, ['p' => $pending]);
        $m->purgeFinished(30);
        $this->assertNull($m->get($oldDone));
        $this->assertNotNull($m->get($newDone));
        $this->assertNotNull($m->get($pending), 'an old pending job is not finished');
    }

    public function testPresentShape(): void
    {
        $m = $this->model();
        [$uuid] = $m->queue([$this->rel()], 'tester');
        $p = SearchJob::present($m->get($uuid), 'mydb');
        $this->assertSame([
            'uuid', 'schema', 'table', 'index', 'status', 'stale', 'indexed', 'errors', 'errors_in', 'error',
            'username', 'host', 'created', 'started', 'finished', 'heartbeat', 'cancel_requested', '_links',
        ], array_keys($p));
        $this->assertSame('mydb_' . $this->schema . '_t', $p['index']);
        $this->assertSame($this->schema, $p['schema']);
        $this->assertSame('t', $p['table']);
        $this->assertFalse($p['stale']);
        $this->assertSame(0, $p['indexed']);
        $this->assertFalse($p['errors']);
        $this->assertSame([], $p['errors_in']);
        $this->assertSame(['self' => '/api/v4/search/jobs/' . $uuid], $p['_links']);
    }

    private function setStatus(SearchJob $m, string $uuid, string $status): void
    {
        $res = $m->prepare("UPDATE settings.search_jobs SET status = :s, heartbeat = now() WHERE uuid = :u");
        $m->execute($res, ['s' => $status, 'u' => $uuid]);
    }
}
