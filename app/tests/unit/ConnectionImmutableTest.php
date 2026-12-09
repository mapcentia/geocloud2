<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\Connection;
use Codeception\Test\Unit;

/**
 * A Connection is shared by every model of a request, so it must not change after
 * construction. The with*() methods derive a new object and leave the original alone.
 */
class ConnectionImmutableTest extends Unit
{
    public function testPropertiesCannotBeWritten(): void
    {
        $connection = new Connection(database: 'tenant_db');
        $this->expectException(Error::class);
        $connection->database = 'mapcentia';
    }

    public function testWithDatabaseReturnsACopyAndKeepsTheRest(): void
    {
        $connection = new Connection(host: 'db.example', password: 'pw', database: 'tenant_db', port: '6543', schema: 'register', pgbouncer: true);

        $copy = $connection->withDatabase('other_db');

        $this->assertNotSame($connection, $copy);
        $this->assertSame('tenant_db', $connection->database);
        $this->assertSame('other_db', $copy->database);
        foreach (['host', 'user', 'password', 'port', 'schema', 'pgbouncer'] as $property) {
            $this->assertSame($connection->$property, $copy->$property, $property);
        }
    }

    public function testWithSchemaUserAndPasswordReplaceOnlyTheirOwnProperty(): void
    {
        $connection = new Connection(database: 'tenant_db', schema: 'public');

        $this->assertSame('register', $connection->withSchema('register')->schema);
        $this->assertSame('public', $connection->schema);

        // withUser() is literal: it does not go through the constructor's setUser switch.
        $this->assertSame('some_role', $connection->withUser('some_role')->user);
        $this->assertSame('secret', $connection->withPassword('secret')->password);

        $chained = $connection->withUser('some_role')->withSchema('register');
        $this->assertSame('some_role', $chained->user);
        $this->assertSame('register', $chained->schema);
        $this->assertSame('tenant_db', $chained->database);
    }
}
