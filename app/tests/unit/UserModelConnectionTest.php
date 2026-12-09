<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\Connection;
use app\inc\Globals;
use app\inc\UserFilter;
use app\models\Geofence;
use app\models\User;
use Codeception\Test\Unit;

/**
 * The User model always reads the central users database, but the Connection it is handed
 * belongs to the caller (the request connection). It must work on a copy: retargeting the
 * caller's object sends every later query of the request to the users database.
 */
class UserModelConnectionTest extends Unit
{
    public function testConstructorDoesNotRetargetTheCallersConnection(): void
    {
        $connection = new Connection(database: 'tenant_db', schema: 'register');

        $user = new User(userId: 'silke', parentDb: 'tenant_db', connection: $connection);

        $this->assertSame('tenant_db', $connection->database, 'caller connection must keep its database');
        $this->assertNotSame($connection, $user->connection);
        $this->assertSame(Globals::$userDatabase, $user->connection->database);
        $this->assertSame($connection->host, $user->connection->host);
        $this->assertSame($connection->user, $user->connection->user);
        $this->assertSame('register', $user->connection->schema);
    }

    public function testWithoutConnectionTargetsTheUsersDatabase(): void
    {
        $this->assertSame(Globals::$userDatabase, new User()->connection->database);
    }

    /**
     * The path that broke OWS: a "limit" rule for a named user fills placeholders through
     * the User model. Authorizing a second layer must still see the tenant database.
     */
    public function testGeofenceLimitRuleLeavesTheRequestConnectionAlone(): void
    {
        $connection = new Connection(database: 'tenant_db');
        $rules = [[
            'username' => 'silke', 'layer' => '*', 'service' => '*', 'iprange' => '*',
            'request' => '*', 'schema' => '*', 'access' => 'limit', 'filter' => 'userid=1',
        ]];

        foreach (['first', 'second'] as $layer) {
            $userFilter = new UserFilter('silke', 'ows', 'select', '*', 'register', $layer);
            $geofence = new Geofence(userFilter: $userFilter, connection: $connection);
            $auth = $geofence->authorize($rules);

            $this->assertSame('limit', $auth['access']);
            $this->assertSame('tenant_db', $geofence->postgisdb, "geofence for layer $layer must be bound to the tenant database");
            $this->assertSame('tenant_db', $connection->database, "connection retargeted after layer $layer");
        }
    }
}
