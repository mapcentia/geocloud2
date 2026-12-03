<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\opensearch;

use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\models\Database;
use app\models\Elasticsearch;
use app\models\Setting;
use app\models\Sql_to_es;
use app\models\Table;
use Throwable;

/** A build that its caller stopped through the per-bulk callback. Not an error. */
final class IndexBuildStopped extends \RuntimeException
{
}

/**
 * Builds the search index of one relation into a named index: settings from the
 * database's analysis block, a mapping derived from the columns with the per-column
 * overrides of the relation's `elasticsearch` metadata, then every row in bulk.
 *
 * Used by the synchronous build (PUT .../search), which builds into the search name
 * itself, and by the search job worker, which builds beside it. The builder never
 * deletes an existing index; what to do with what is there is the caller's decision.
 */
class IndexBuilder
{
    public function __construct(private readonly Connection $connection, private readonly Client $client)
    {
    }

    /**
     * The column whose value becomes the document id, or null when the relation has none.
     *
     * Model::getPrimeryKey() answers "gid" for anything without a primary key, on the bet
     * that a view has such a column. The bet is checked here: without the column every
     * document would get an id OpenSearch makes up, and a rebuild or an update of a row
     * could then never replace the document it belongs to.
     */
    public function primaryKey(string $schema, string $relation): ?string
    {
        $fullTable = "$schema.$relation";
        $table = new Table(table: $fullTable, lookupForeignTables: false, connection: $this->connection);
        $key = $table->getPrimeryKey($fullTable)['attname'] ?? null;
        if ($key === null) {
            return null;
        }
        $res = $table->prepare("SELECT 1 FROM pg_attribute WHERE attrelid = (:rel)::REGCLASS AND attname = :col AND attnum > 0 AND NOT attisdropped");
        $table->execute($res, ['rel' => $table->doubleQuoteQualifiedName($fullTable), 'col' => $key]);
        return $table->fetchRow($res) ? $key : null;
    }

    /**
     * @param callable(int): bool|null $onBulk called after every bulk request with the
     *        number of rows sent so far; returning false stops the build
     * @return array{indexed: int, errors: bool, errors_in: array, message: ?string}
     * @throws GC2Exception 400 INDEX_BUILD_ERROR
     * @throws IndexBuildStopped when $onBulk returned false
     */
    public function build(string $database, string $schema, string $relation, string $targetIndex, ?callable $onBulk = null): array
    {
        $fullTable = "$schema.$relation";

        // Elasticsearch::createMapFromTable() and Sql_to_es both fall back to the process-global
        // DB context (app\conf\Connection::$param['postgisdb']) instead of a threaded Connection,
        // because neither takes one. Point that global at the database before using them. Under
        // php-fpm and in the CLI worker a process handles one database at a time, so this does
        // not leak across requests.
        Database::setDb($database);

        $priKey = $this->primaryKey($schema, $relation);
        if (!$priKey) {
            throw new GC2Exception("The relation has no primary key", 400, null, "INDEX_BUILD_ERROR");
        }

        $body = SettingsComposer::compose(new Setting($this->connection)->getSearchAnalysis());
        $body['mappings'] = new Elasticsearch()->createMapFromTable($fullTable, modern: true);
        try {
            $this->client->createIndex($targetIndex, $body);
        } catch (OpenSearchException $e) {
            $reason = $e->getBody()['error']['reason'] ?? $e->getMessage();
            throw new GC2Exception($reason, $e->getStatus() ?: 400, $e, "INDEX_BUILD_ERROR");
        }

        try {
            $api = new Sql_to_es("4326");
            $api->execQuery("set client_encoding='UTF8'", "PDO");
            $res = $api->runSql("SELECT * FROM \"$schema\".\"$relation\"", $schema, $relation, $priKey, $database, $targetIndex, $onBulk);
        } catch (Throwable $e) {
            throw new GC2Exception("Bulk indexing failed: " . $e->getMessage(), 400, $e, "INDEX_BUILD_ERROR");
        }
        if (!empty($res['stopped'])) {
            throw new IndexBuildStopped("The build of $targetIndex was stopped");
        }
        if (empty($res['success'])) {
            throw new GC2Exception($res['message'] ?? "Bulk indexing failed", 400, null, "INDEX_BUILD_ERROR");
        }

        // Make freshly indexed documents immediately searchable for callers that build then search.
        $this->client->refresh($targetIndex);

        return [
            'indexed' => (int)($res['indexed'] ?? 0),
            'errors' => (bool)($res['errors'] ?? false),
            'errors_in' => $res['errors_in'] ?? [],
            'message' => $res['message'] ?? null,
        ];
    }
}
