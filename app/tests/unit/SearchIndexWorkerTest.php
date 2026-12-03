<?php
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\SearchIndexWorker;
use app\models\SearchJob;
use app\opensearch\Client;
use app\opensearch\IndexBuilder;
use app\opensearch\IndexBuildStopped;
use Codeception\Test\Unit;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** An IndexBuilder that does what the test tells it instead of reading a relation. */
class FakeIndexBuilder extends IndexBuilder
{
    /** @var callable(string, ?callable): array */
    public $behaviour;
    public array $builtInto = [];

    public function __construct()
    {
    }

    public function build(string $database, string $schema, string $relation, string $targetIndex, ?callable $onBulk = null): array
    {
        $this->builtInto[] = $targetIndex;
        return ($this->behaviour)($targetIndex, $onBulk);
    }
}

/**
 * The search job worker: build beside the live index, switch the alias, clean up
 * (docs/superpowers/specs/2026-12-03-search-index-jobs-design.md, sections 4 and 6).
 *
 * The queue is real (settings.search_jobs in mydb, rows of a schema name of the
 * test's own); the search host is a routed mock and the builder is a fake.
 */
class SearchIndexWorkerTest extends Unit
{
    protected UnitTester $tester;
    private string $schema;
    /** @var list<string> "METHOD /path" of every request made */
    private array $requests = [];
    /** @var array<string, mixed> request body per "METHOD /path" */
    private array $bodies = [];
    /** @var array<string, Response|\Throwable> canned answers per "METHOD /path" */
    private array $routes = [];

    protected function _before(): void
    {
        $this->schema = 'searchworkertest_' . uniqid();
        $this->requests = $this->bodies = $this->routes = [];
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

    private function jobs(): SearchJob
    {
        try {
            $m = new SearchJob(connection: new Connection(database: 'mydb'));
            $m->prepare("SELECT 1 FROM settings.search_jobs LIMIT 1")->execute();
            return $m;
        } catch (Throwable $e) {
            $this->markTestSkipped('mydb not reachable: ' . $e->getMessage());
        }
    }

    /** Unrouted requests: lookups (GET/HEAD) say 404, everything else 200. */
    private function client(): Client
    {
        $handler = function (RequestInterface $request) {
            $key = $request->getMethod() . ' ' . $request->getUri()->getPath();
            $this->requests[] = $key;
            $this->bodies[$key] = json_decode((string)$request->getBody(), true);
            $answer = $this->routes[$key]
                ?? new Response(in_array($request->getMethod(), ['GET', 'HEAD'], true) ? 404 : 200, [], '{"acknowledged":true}');
            if ($answer instanceof Throwable) {
                return Create::rejectionFor($answer);
            }
            return Create::promiseFor($answer);
        };
        return new Client('http://os:9200', new GuzzleClient(['handler' => HandlerStack::create($handler), 'http_errors' => false]));
    }

    private function queue(SearchJob $jobs, string $table = 't'): string
    {
        [$uuid] = $jobs->queue([['schema' => $this->schema, 'table' => $table]], 'tester');
        // Oldest in the queue, so the worker claims this row and not another pending one in mydb
        $res = $jobs->prepare("UPDATE settings.search_jobs SET created = '2000-01-01'::timestamptz + (random() * interval '1 hour') WHERE uuid = :u");
        $jobs->execute($res, ['u' => $uuid]);
        return $uuid;
    }

    private function worker(SearchJob $jobs, FakeIndexBuilder $builder): SearchIndexWorker
    {
        return new SearchIndexWorker(new Connection(database: 'mydb'), 'mydb', $this->client(), $builder, $jobs);
    }

    private function builder(callable $behaviour): FakeIndexBuilder
    {
        $b = new FakeIndexBuilder();
        $b->behaviour = $behaviour;
        return $b;
    }

    private function searchName(): string
    {
        return 'mydb_' . $this->schema . '_t';
    }

    public function testSuccessSwitchesAliasAndDeletesPreviousBuild(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $name = $this->searchName();
        $this->routes["GET /_alias/$name"] = new Response(200, [], json_encode([$name . '__b1' => ['aliases' => [$name => new stdClass()]]]));
        $builder = $this->builder(fn($target, $onBulk) => ['indexed' => 42, 'errors' => false, 'errors_in' => [], 'message' => null]);

        $summary = $this->worker($jobs, $builder)->processPending(1);

        $this->assertSame(['processed' => 1, 'succeeded' => 1, 'failed' => 0, 'cancelled' => 0], $summary);
        $built = $builder->builtInto[0];
        $this->assertMatchesRegularExpression('/^' . preg_quote($name, '/') . '__b\d+$/', $built);
        $this->assertSame(['actions' => [
            ['remove' => ['index' => $name . '__b1', 'alias' => $name]],
            ['add' => ['index' => $built, 'alias' => $name]],
        ]], $this->bodies['POST /_aliases']);
        $this->assertContains("DELETE /{$name}__b1", $this->requests, 'the previous build is dropped');
        $this->assertNotContains("DELETE /$built", $this->requests);
        $this->assertLessThan(array_search("DELETE /{$name}__b1", $this->requests), array_search('POST /_aliases', $this->requests),
            'the old index is dropped only after the switch');
        $row = $jobs->get($uuid);
        $this->assertSame('succeeded', $row['status']);
        $this->assertSame(42, (int)$row['indexed']);
        $this->assertSame($built, $row['build_index']);
    }

    /** An index built by PUT or v2 carries the search name itself; it goes in the same atomic step. */
    public function testSuccessTakesOverConcreteIndex(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $name = $this->searchName();
        $this->routes["HEAD /$name"] = new Response(200);
        $builder = $this->builder(fn() => ['indexed' => 1, 'errors' => false, 'errors_in' => [], 'message' => null]);

        $this->worker($jobs, $builder)->processPending(1);

        $this->assertSame(['actions' => [
            ['remove_index' => ['index' => $name]],
            ['add' => ['index' => $builder->builtInto[0], 'alias' => $name]],
        ]], $this->bodies['POST /_aliases']);
        $this->assertNotContains("DELETE /$name", $this->requests);
        $this->assertSame('succeeded', $jobs->get($uuid)['status']);
    }

    /** Covers a name OpenSearch rejects, and a search host that is down. */
    public function testBuilderExceptionEndsFailedAndDropsBuildIndex(): void
    {
        $failures = [
            new GC2Exception('Invalid index name [X], must be lowercase', 400, null, 'INDEX_BUILD_ERROR'),
            new ConnectException('Could not resolve host', new \GuzzleHttp\Psr7\Request('PUT', 'http://os:9200/x')),
        ];
        foreach ($failures as $i => $failure) {
            $this->requests = $this->bodies = [];
            $jobs = $this->jobs();
            $uuid = $this->queue($jobs, "t$i");
            $builder = $this->builder(fn() => throw $failure);

            $summary = $this->worker($jobs, $builder)->processPending(1);

            $this->assertSame(1, $summary['failed']);
            $row = $jobs->get($uuid);
            $this->assertSame('failed', $row['status']);
            $this->assertStringContainsString($failure->getMessage(), $row['error']);
            $this->assertNotNull($row['finished']);
            $this->assertContains('DELETE /' . $builder->builtInto[0], $this->requests, 'the half built index is dropped');
            $this->assertNotContains('POST /_aliases', $this->requests, 'the search name is left where it was');
        }
    }

    /** The search host is down when the half built index is to be dropped: the job still ends failed. */
    public function testFailureIsRecordedEvenWhenCleanupFails(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $builder = $this->builder(function ($target) {
            $down = new ConnectException('Connection refused', new \GuzzleHttp\Psr7\Request('GET', 'http://os:9200/x'));
            $this->routes["GET /_alias/$target"] = $down;
            $this->routes["DELETE /$target"] = $down;
            throw new GC2Exception('Bulk indexing failed: Connection refused', 400, null, 'INDEX_BUILD_ERROR');
        });

        $this->worker($jobs, $builder)->processPending(1);

        $row = $jobs->get($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('Connection refused', $row['error']);
    }

    public function testCancelDuringBuildEndsCancelled(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $kept = null;
        $builder = $this->builder(function ($target, $onBulk) use ($jobs, $uuid, &$kept) {
            $this->assertTrue($onBulk(500), 'the build goes on while nobody cancelled');
            $jobs->requestCancel($uuid);
            $kept = $onBulk(1000);
            throw new IndexBuildStopped('stopped');
        });

        $summary = $this->worker($jobs, $builder)->processPending(1);

        $this->assertFalse($kept, 'a cancel request stops the build at the next bulk');
        $this->assertSame(1, $summary['cancelled']);
        $row = $jobs->get($uuid);
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame(1000, (int)$row['indexed']);
        $this->assertContains('DELETE /' . $builder->builtInto[0], $this->requests);
        $this->assertNotContains('POST /_aliases', $this->requests);
    }

    /** Reaped as stale while it was building: someone else owns the row now. */
    public function testLostJobWritesNothing(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $kept = null;
        $builder = $this->builder(function ($target, $onBulk) use ($jobs, $uuid, &$kept) {
            $res = $jobs->prepare("UPDATE settings.search_jobs SET status = 'failed', error = 'stale: taken away' WHERE uuid = :u");
            $jobs->execute($res, ['u' => $uuid]);
            $kept = $onBulk(500);
            throw new IndexBuildStopped('stopped');
        });

        $summary = $this->worker($jobs, $builder)->processPending(1);

        $this->assertFalse($kept);
        $this->assertSame(['processed' => 1, 'succeeded' => 0, 'failed' => 0, 'cancelled' => 0], $summary);
        $row = $jobs->get($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('stale: taken away', $row['error']);
        $this->assertContains('DELETE /' . $builder->builtInto[0], $this->requests);
        $this->assertNotContains('POST /_aliases', $this->requests);
    }

    public function testProcessPendingRespectsLimit(): void
    {
        $jobs = $this->jobs();
        $a = $this->queue($jobs, 'a');
        $b = $this->queue($jobs, 'b');
        $builder = $this->builder(fn() => ['indexed' => 0, 'errors' => false, 'errors_in' => [], 'message' => null]);

        $summary = $this->worker($jobs, $builder)->processPending(1);

        $this->assertSame(1, $summary['processed']);
        $statuses = [$jobs->get($a)['status'], $jobs->get($b)['status']];
        sort($statuses);
        $this->assertSame(['pending', 'succeeded'], $statuses);
    }

    public function testBuildIndexNameSkipsALeftoverIndex(): void
    {
        $jobs = $this->jobs();
        $this->queue($jobs);
        $name = $this->searchName();
        $now = time();
        foreach ([$now - 1, $now, $now + 1] as $t) {
            $this->routes["HEAD /{$name}__b$t"] = new Response(200);
        }
        $builder = $this->builder(fn() => ['indexed' => 0, 'errors' => false, 'errors_in' => [], 'message' => null]);

        $this->worker($jobs, $builder)->processPending(1);

        $this->assertNotContains($builder->builtInto[0], ["{$name}__b" . ($now - 1), "{$name}__b$now", "{$name}__b" . ($now + 1)]);
    }

    public function testHousekeepingDeletesBuildIndexOfReapedJob(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $res = $jobs->prepare("UPDATE settings.search_jobs SET status = 'running', host = 'node7', build_index = 'gone__b9',
                               heartbeat = now() - interval '11 minutes' WHERE uuid = :u");
        $jobs->execute($res, ['u' => $uuid]);

        $this->worker($jobs, $this->builder(fn() => []))->housekeeping(30);

        $this->assertSame('failed', $jobs->get($uuid)['status']);
        $this->assertContains('DELETE /gone__b9', $this->requests);
    }

    /**
     * A worker that died after the switch but before it wrote 'succeeded' leaves a row whose
     * build index is the live one. Reaping the row must not take search down with it.
     */
    public function testHousekeepingKeepsABuildIndexTheSearchNameAlreadyPointsAt(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $name = $this->searchName();
        $res = $jobs->prepare("UPDATE settings.search_jobs SET status = 'running', host = 'node7', build_index = :b,
                               heartbeat = now() - interval '11 minutes' WHERE uuid = :u");
        $jobs->execute($res, ['u' => $uuid, 'b' => $name . '__b9']);
        $this->routes["GET /_alias/$name"] = new Response(200, [], json_encode([$name . '__b9' => ['aliases' => [$name => new stdClass()]]]));

        $this->worker($jobs, $this->builder(fn() => []))->housekeeping(30);

        $this->assertSame('failed', $jobs->get($uuid)['status']);
        $this->assertNotContains("DELETE /{$name}__b9", $this->requests);
    }

    /** A session of the test's own, to see what other sessions (the API) see. */
    private function otherSession(): PDO
    {
        $c = new Connection(database: 'mydb');
        return new PDO("pgsql:dbname=$c->database;host=$c->host;port=$c->port", $c->user, $c->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * The real builder reads the relation through a cursor, inside a transaction on the
     * database's shared session, for as long as the build runs. The job's own bookkeeping
     * must not ride on that transaction: progress has to be visible to the API while the
     * build runs, and a cancel request must not wait for the build to end.
     */
    public function testProgressAndCancelWorkWhileTheBuilderHoldsATransaction(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $other = $this->otherSession();
        $seen = null;
        $cancelStopsBuild = null;
        $reader = new \app\inc\Model(connection: new Connection(database: 'mydb'));
        $builder = $this->builder(function ($target, $onBulk) use ($uuid, $other, $reader, &$seen, &$cancelStopsBuild) {
            $reader->begin();   // as Sql_to_es::runSql() does for its cursor
            try {
                $onBulk(500);
                $seen = $other->query("SELECT indexed, status FROM settings.search_jobs WHERE uuid = '$uuid'")->fetch(PDO::FETCH_ASSOC);
                // The API's cancel, from its own session. With the row locked by the build's
                // transaction this would wait for the build; give up quickly instead of hanging.
                $other->exec("SET lock_timeout = '2s'");
                $other->exec("UPDATE settings.search_jobs SET cancel_requested = now() WHERE uuid = '$uuid'");
                $cancelStopsBuild = $onBulk(1000) === false;
            } finally {
                $reader->rollback();
            }
            throw new IndexBuildStopped('stopped');
        });

        new SearchIndexWorker(new Connection(database: 'mydb'), 'mydb', $this->client(), $builder)->processPending(1);

        $this->assertSame(500, (int)$seen['indexed'], 'progress is visible to other sessions during the build');
        $this->assertTrue($cancelStopsBuild, 'a cancel from another session stops the build at the next bulk');
        $this->assertSame('cancelled', $jobs->get($uuid)['status']);
    }

    /** A bulk request that fails leaves the build's transaction open; the failure must be recorded all the same. */
    public function testFailureIsRecordedWhenTheBuilderLeavesItsTransactionOpen(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $reader = new \app\inc\Model(connection: new Connection(database: 'mydb'));
        $builder = $this->builder(function () use ($reader) {
            $reader->begin();
            throw new GC2Exception('Bulk indexing failed: Connection refused', 400, null, 'INDEX_BUILD_ERROR');
        });

        new SearchIndexWorker(new Connection(database: 'mydb'), 'mydb', $this->client(), $builder)->processPending(1);

        $row = $this->otherSession()->query("SELECT status, error FROM settings.search_jobs WHERE uuid = '$uuid'")->fetch(PDO::FETCH_ASSOC);
        $reader->rollback();
        $this->assertSame('failed', $row['status'], 'the outcome is committed, not left in the build\'s open transaction');
        $this->assertStringContainsString('Connection refused', $row['error']);
    }

    /** The search host is down when the worker claims: the job must not sit pending for ever with no reason given. */
    public function testSearchHostDownAtClaimEndsFailedWithTheReason(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $down = new ConnectException('Could not resolve host: os', new \GuzzleHttp\Psr7\Request('HEAD', 'http://os:9200/x'));
        $builder = $this->builder(fn() => throw new GC2Exception('Bulk indexing failed: Could not resolve host: os', 400, null, 'INDEX_BUILD_ERROR'));
        $client = new Client('http://os:9200', new GuzzleClient([
            'handler' => HandlerStack::create(fn() => Create::rejectionFor($down)), 'http_errors' => false,
        ]));

        new SearchIndexWorker(new Connection(database: 'mydb'), 'mydb', $client, $builder, $jobs)->processPending(1);

        $row = $jobs->get($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('Could not resolve host', $row['error']);
    }

    /** When the search host cannot say what the name points at, nothing is switched and nothing live is dropped. */
    public function testAliasLookupErrorFailsTheJobWithoutSwitching(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $name = $this->searchName();
        $this->routes["GET /_alias/$name"] = new Response(503, [], '{"error":{"reason":"cluster unavailable"}}');
        $builder = $this->builder(fn() => ['indexed' => 1, 'errors' => false, 'errors_in' => [], 'message' => null]);

        $this->worker($jobs, $builder)->processPending(1);

        $this->assertSame('failed', $jobs->get($uuid)['status']);
        $this->assertNotContains('POST /_aliases', $this->requests, 'no switch on a guess');
    }

    /** The script's signal handler: a job in hand when the worker is told to stop ends failed. */
    public function testAbandonCurrentFailsTheJobInHand(): void
    {
        $jobs = $this->jobs();
        $uuid = $this->queue($jobs);
        $worker = null;
        $builder = $this->builder(function () use (&$worker) {
            $worker->abandonCurrent('worker stopped');
            throw new RuntimeException('process is going down');
        });
        $worker = $this->worker($jobs, $builder);

        $worker->processPending(1);

        $row = $jobs->get($uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('worker stopped', $row['error']);
        $this->assertContains('DELETE /' . $builder->builtInto[0], $this->requests);
    }
}
