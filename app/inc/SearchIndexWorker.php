<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\inc;

use app\models\SearchJob;
use app\opensearch\AliasSwitch;
use app\opensearch\Client;
use app\opensearch\IndexBuilder;
use app\opensearch\IndexBuildStopped;
use Throwable;

/**
 * Runs the queued search index jobs of one database
 * (docs/superpowers/specs/2026-12-03-search-index-jobs-design.md).
 *
 * A job builds into an index of its own beside the live one and, when every row is
 * in, moves the search name over to it in one atomic step. Until then searches are
 * answered by the old index, and a job that fails, is cancelled or is lost leaves
 * the search name where it was and drops what it had built.
 */
final class SearchIndexWorker
{
    private readonly IndexBuilder $builder;
    private readonly SearchJob $jobs;
    /** @var array<string, mixed>|null the job being built right now */
    private ?array $current = null;

    public function __construct(
        Connection                $connection,
        private readonly string   $database,
        private readonly Client   $client,
        ?IndexBuilder             $builder = null,
        ?SearchJob                $jobs = null,
    )
    {
        $this->builder = $builder ?? new IndexBuilder($connection, $client);
        // A session of its own: see SearchJob::__construct().
        $this->jobs = $jobs ?? new SearchJob(connection: $connection, ownSession: true);
    }

    /** Releases the worker's own database session. Call when done with the database. */
    public function close(): void
    {
        $this->jobs->close();
    }

    /**
     * Claims and runs up to $limit pending jobs, one after the other.
     *
     * @return array{processed: int, succeeded: int, failed: int, cancelled: int}
     */
    public function processPending(int $limit): array
    {
        $summary = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'cancelled' => 0];
        for ($n = 0; $n < $limit; $n++) {
            $job = $this->jobs->claimOne(SearchJob::currentHost(), function (array $row): string {
                $searchName = AliasSwitch::searchName($this->database, $row['schema_name'], $row['relation_name']);
                try {
                    return AliasSwitch::buildIndexName($searchName, time(), fn(string $name) => $this->client->indexExists($name));
                } catch (Throwable) {
                    // The search host does not answer. Claim anyway: the build then fails on
                    // the same host and the job says why, where an unclaimed job would sit
                    // pending with no reason given.
                    return AliasSwitch::buildIndexName($searchName, time(), fn() => false);
                }
            });
            if ($job === null) {
                break;
            }
            $outcome = $this->run($job);
            $summary['processed']++;
            if ($outcome !== null) {
                $summary[$outcome]++;
            }
        }
        return $summary;
    }

    /**
     * Fails running jobs whose worker has gone quiet and drops what they had built,
     * and removes old finished rows.
     */
    public function housekeeping(int $keepDays): void
    {
        foreach ($this->jobs->reapStale() as $row) {
            $this->dropUnlessLive($row);
        }
        $this->jobs->purgeFinished($keepDays);
    }

    /**
     * For the script's signal and shutdown handlers: the process is going away with a
     * job in hand. Without this the row would say 'running' until the reaper finds it.
     */
    public function abandonCurrent(string $reason): void
    {
        if ($this->current === null) {
            return;
        }
        $job = $this->current;
        $this->current = null;
        $this->dropUnlessLive($job);
        try {
            $this->jobs->finish($job['uuid'], 'failed', $reason);
        } catch (Throwable) {
            // Nothing more to do from a dying process; the reaper takes the row.
        }
    }

    /**
     * @param array<string, mixed> $job a row just claimed
     * @return 'succeeded'|'failed'|'cancelled'|null null when the job was taken from us
     */
    private function run(array $job): ?string
    {
        $this->current = $job;
        $uuid = $job['uuid'];
        $buildIndex = $job['build_index'];
        $searchName = AliasSwitch::searchName($this->database, $job['schema_name'], $job['relation_name']);
        $indexed = 0;
        $lost = false;

        $onBulk = function (int $n) use ($uuid, &$indexed, &$lost): bool {
            $indexed = $n;
            if ($this->jobs->heartbeat($uuid, $n) === 0) {
                // No longer 'running': reaped as stale. Whoever took the row owns its outcome.
                $lost = true;
                return false;
            }
            return !$this->jobs->isCancelRequested($uuid);
        };

        try {
            $result = $this->builder->build($this->database, $job['schema_name'], $job['relation_name'], $buildIndex, $onBulk);

            $targets = $this->client->aliasTargets($searchName);
            $concrete = $targets === [] && $this->client->indexExists($searchName);
            $this->client->updateAliases(AliasSwitch::actions($searchName, $buildIndex, $targets, $concrete));
            $this->client->refresh($searchName);
            $this->jobs->finish($uuid, 'succeeded', null, $result['indexed'], $result['errors'], $result['errors_in']);
            // The search name points at the new index now; the old builds are no longer reachable.
            foreach ($targets as $old) {
                $this->dropQuietly($old);
            }
            return 'succeeded';
        } catch (IndexBuildStopped) {
            $this->dropQuietly($buildIndex);
            if ($lost) {
                return null;
            }
            $this->jobs->finish($uuid, 'cancelled', null, $indexed);
            return 'cancelled';
        } catch (Throwable $e) {
            $this->dropUnlessLive($job);
            $this->jobs->finish($uuid, 'failed', $e->getMessage(), $indexed);
            return 'failed';
        } finally {
            $this->current = null;
        }
    }

    /**
     * Drops what a job built, unless the search name already points at it. That is the
     * state a worker leaves when it dies between the switch and writing 'succeeded':
     * the index is live, and dropping it would take search down for the sake of tidying.
     * When the search host cannot say, nothing is dropped.
     *
     * @param array<string, mixed> $job
     */
    private function dropUnlessLive(array $job): void
    {
        $buildIndex = $job['build_index'] ?? null;
        if (!$buildIndex) {
            return;
        }
        try {
            $searchName = AliasSwitch::searchName($this->database, $job['schema_name'], $job['relation_name']);
            if (in_array($buildIndex, $this->client->aliasTargets($searchName), true)) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        $this->dropQuietly($buildIndex);
    }

    /** Dropping what a job built is cleanup: when it fails the job's own outcome still has to be written. */
    private function dropQuietly(?string $index): void
    {
        if ($index === null || $index === '') {
            return;
        }
        try {
            $this->client->deleteIndex($index);
        } catch (Throwable) {
        }
    }
}
