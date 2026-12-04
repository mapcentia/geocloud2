<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\inc;

use app\exceptions\GC2Exception;
use PgSql\Connection as PgConnection;

/**
 * Creates and replaces views from a SELECT written by the caller, and reads views from
 * the catalog (docs/superpowers/specs/2026-12-04-views-api-design.md).
 *
 * A view definition cannot be a bound parameter, so it is concatenated into the CREATE
 * statement. What keeps it from ending that statement and starting another is how the
 * statement is sent: with pg_send_query_params(), the extended query protocol, where
 * PostgreSQL refuses more than one command. PDO is not used for it. Model runs PDO with
 * emulated prepares, where a stacked statement would run, and with emulation off PDO
 * rewrites "?", which breaks the jsonb operators ?, ?| and ?& in a definition.
 *
 * Every create and replace runs inside BEGIN ... COMMIT on a connection of its own, so
 * the statement stays on one backend behind a transaction-pooling PgBouncer.
 */
final class ViewDdl
{
    private const string DUPLICATE_TABLE = '42P07';

    private Model $model;

    public function __construct(private readonly Connection $connection)
    {
        $this->model = new Model(connection: $connection);
    }

    /**
     * A view name this API creates: letters, digits and underscore, at most 63
     * characters (PostgreSQL's identifier length), not starting with a digit.
     *
     * @throws GC2Exception 400 INVALID_NAME
     */
    public static function assertName(string $name): void
    {
        if (!preg_match('/^[\p{L}_][\p{L}\p{N}_]*$/u', $name) || mb_strlen($name) > 63) {
            throw new GC2Exception("Invalid name '$name': use letters, digits and underscore, at most 63 characters, not starting with a digit", 400, null, 'INVALID_NAME');
        }
    }

    public static function createSql(string $schema, string $name, string $definition, bool $materialized): string
    {
        $sql = "CREATE " . ($materialized ? "MATERIALIZED " : "") . "VIEW " . self::quote($schema, $name) . " AS " . self::trim($definition);
        // On a line of its own: a definition ending in a line comment must not swallow it
        return $materialized ? $sql . "\nWITH NO DATA" : $sql;
    }

    public static function replaceSql(string $schema, string $name, string $definition): string
    {
        return "CREATE OR REPLACE VIEW " . self::quote($schema, $name) . " AS " . self::trim($definition);
    }

    /**
     * Creates the views in the order given, in one transaction: one failure creates none.
     * A materialized view is created without data.
     *
     * @param list<array{name: string, definition: string, materialized: bool}> $views
     * @throws GC2Exception 409 RELATION_EXISTS, 400 INVALID_DEFINITION, 400 INVALID_NAME
     */
    public function create(string $schema, array $views): void
    {
        $statements = [];
        foreach ($views as $view) {
            self::assertName($view['name']);
            $statements[] = self::createSql($schema, $view['name'], $view['definition'], !empty($view['materialized']));
        }
        $this->runInTransaction($statements);
    }

    /**
     * Replaces the definition of a plain view. PostgreSQL only allows a replacement
     * that keeps the existing columns; anything else is its error, passed on.
     *
     * @throws GC2Exception 400 INVALID_DEFINITION
     */
    public function replace(string $schema, string $name, string $definition): void
    {
        $this->runInTransaction([self::replaceSql($schema, $name, $definition)]);
    }

    /**
     * What the name is in the schema: 'v' view, 'm' materialized view, another relkind
     * letter for any other relation, null when there is none. Read from the catalog,
     * not from Model::isTableOrView(), whose cache can outlive a drop and create.
     */
    public function kind(string $schema, string $name): ?string
    {
        $res = $this->model->prepare("SELECT c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                                      WHERE n.nspname = :schema AND c.relname = :name");
        $this->model->execute($res, ['schema' => $schema, 'name' => $name]);
        $kind = $res->fetchColumn();
        return $kind === false ? null : (string)$kind;
    }

    /**
     * The views and materialized views of a schema, by name. With $names only those.
     *
     * @param list<string>|null $names
     * @return list<array{name: string, definition: string, materialized: bool, populated: ?bool}>
     */
    public function list(string $schema, ?array $names = null): array
    {
        $sql = "SELECT c.relname AS name, pg_get_viewdef(c.oid, true) AS definition, c.relkind = 'm' AS materialized,
                       CASE WHEN c.relkind = 'm' THEN c.relispopulated END AS populated
                FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = :schema AND c.relkind IN ('v', 'm')";
        $params = ['schema' => $schema];
        if ($names !== null) {
            $sql .= " AND c.relname = ANY(:names)";
            $params['names'] = '{' . implode(',', array_map(fn(string $n) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $n) . '"', $names)) . '}';
        }
        $res = $this->model->prepare($sql . " ORDER BY c.relname");
        $this->model->execute($res, $params);
        return array_map(fn(array $row) => [
            'name' => $row['name'],
            'definition' => $row['definition'],
            'materialized' => (bool)$row['materialized'],
            'populated' => $row['populated'] === null ? null : (bool)$row['populated'],
        ], $this->model->fetchAll($res, 'assoc'));
    }

    private static function quote(string $schema, string $name): string
    {
        return '"' . str_replace('"', '""', $schema) . '"."' . str_replace('"', '""', $name) . '"';
    }

    /**
     * The definition without surrounding whitespace and without one trailing semicolon.
     *
     * @throws GC2Exception 400 INVALID_DEFINITION
     */
    private static function trim(string $definition): string
    {
        // libpq ends a statement at a NUL byte: whatever is appended after the definition
        // (WITH NO DATA) would be cut off without an error.
        if (str_contains($definition, "\0")) {
            throw new GC2Exception('The definition contains a NUL byte', 400, null, 'INVALID_DEFINITION');
        }
        $definition = trim($definition);
        return str_ends_with($definition, ';') ? rtrim(substr($definition, 0, -1)) : $definition;
    }

    /**
     * @param list<string> $statements
     * @throws GC2Exception
     */
    private function runInTransaction(array $statements): void
    {
        $pg = @pg_connect(Model::connectStringFor($this->connection), PGSQL_CONNECT_FORCE_NEW);
        if ($pg === false) {
            throw new GC2Exception("Could not connect to the database", 500, null, 'DATABASE_ERROR');
        }
        try {
            $this->send($pg, 'BEGIN');
            foreach ($statements as $sql) {
                try {
                    $this->send($pg, $sql);
                } catch (GC2Exception $e) {
                    @pg_query($pg, 'ROLLBACK');
                    throw $e;
                }
            }
            $this->send($pg, 'COMMIT');
        } finally {
            pg_close($pg);
        }
    }

    /**
     * Sends one statement with the extended query protocol and reads its outcome.
     *
     * @throws GC2Exception
     */
    private function send(PgConnection $pg, string $sql): void
    {
        if (!@pg_send_query_params($pg, $sql, [])) {
            throw new GC2Exception(pg_last_error($pg) ?: "Could not send the statement", 400, null, 'INVALID_DEFINITION');
        }
        $error = null;
        while (($result = pg_get_result($pg)) !== false) {
            $state = pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
            if ($error === null && !empty($state)) {
                $error = [$state, (string)pg_result_error_field($result, PGSQL_DIAG_MESSAGE_PRIMARY)];
            }
        }
        if ($error !== null) {
            [$state, $message] = $error;
            if ($state === self::DUPLICATE_TABLE) {
                throw new GC2Exception($message, 409, null, 'RELATION_EXISTS');
            }
            throw new GC2Exception($message, 400, null, 'INVALID_DEFINITION');
        }
    }
}
