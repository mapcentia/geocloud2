<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2025 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 * This class is used to store the connection parameters for the database.
 * The parameters are read from the environment variables or from the configuration file.
 *
 * On initialization, the parameters can be overridden by passing them as arguments to the constructor.
 *
 * Objects of this class are used to inject into any other class that needs to access the database.
 *
 * A Connection is immutable. One object is shared by every model of a request, and a model
 * resolves its PDO from the connection's database on each query, so changing a shared object
 * would silently repoint all of them. To address another database, schema or role, derive a
 * new object with withDatabase(), withSchema(), withUser() or withPassword().
 */

namespace app\inc;

use app\conf\App;

final readonly class Connection
{
    public ?string $host;
    public ?string $user;
    public ?string $password;
    public ?string $database;
    public ?string $port;
    public ?string $schema;
    public ?bool $pgbouncer;

    public function __construct(?string $host = null,
                                ?string $user = null,
                                ?string $password = null,
                                ?string $database = null,
                                ?string $port = null,
                                ?string $schema = null,
                                ?bool   $pgbouncer = null,
    )
    {
        \app\conf\Connection::$param['postgishost'] = \app\conf\Connection::$param['postgishost'] ?? getenv('POSTGRES_HOST');
        \app\conf\Connection::$param['postgisport'] = \app\conf\Connection::$param['postgisport'] ?? getenv('POSTGRES_PORT') ?: '5432';
        \app\conf\Connection::$param['postgisuser'] = \app\conf\Connection::$param['postgisuser'] ?? getenv('POSTGRES_USER');
        \app\conf\Connection::$param['postgisdb'] = \app\conf\Connection::$param['postgisdb'] ?? getenv('POSTGRES_DB');
        \app\conf\Connection::$param['postgispw'] = \app\conf\Connection::$param['postgispw'] ?? getenv('POSTGRES_PASSWORD');
        \app\conf\Connection::$param['pgbouncer'] = \app\conf\Connection::$param['pgbouncer'] ?? getenv('POSTGRES_PGBOUNCER') === "true";

        $this->host = $host ?? \app\conf\Connection::$param['postgishost'];
        $this->port = $port ?? \app\conf\Connection::$param['postgisport'];
        $this->user = ($user && !empty(App::$param['setUser']))  ? $user : \app\conf\Connection::$param['postgisuser'];
        $this->database = $database ?? \app\conf\Connection::$param['postgisdb'];
        $this->password = $password ?? \app\conf\Connection::$param['postgispw'];
        $this->pgbouncer = $pgbouncer ?? \app\conf\Connection::$param['pgbouncer'];
        $this->schema = $schema ?? \app\conf\Connection::$param['postgisschema'] ?? 'public';
    }

    /** A copy of this connection that addresses another database. */
    public function withDatabase(?string $database): self
    {
        return $this->with('database', $database);
    }

    /** A copy of this connection with another default schema. */
    public function withSchema(?string $schema): self
    {
        return $this->with('schema', $schema);
    }

    /** A copy of this connection for another role. Unlike the constructor it does not consult App::$param['setUser']. */
    public function withUser(?string $user): self
    {
        return $this->with('user', $user);
    }

    /** A copy of this connection with another password. */
    public function withPassword(?string $password): self
    {
        return $this->with('password', $password);
    }

    /**
     * An exact copy with one property replaced. The constructor is bypassed on purpose: it
     * resolves defaults and the setUser switch, and a copy must not re-resolve what the
     * original already settled.
     */
    private function with(string $property, mixed $value): self
    {
        $copy = new \ReflectionClass(self::class)->newInstanceWithoutConstructor();
        foreach (get_object_vars($this) as $name => $current) {
            $copy->$name = $name === $property ? $value : $current;
        }
        return $copy;
    }
}
