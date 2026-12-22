<?php

use app\inc\Connection;
use app\inc\Model;
use app\models\Database;
use Codeception\Test\Unit;

/**
 * The worker scripts visit every database of the cluster. Database::isGc2() tells them
 * which ones are GC2 databases, so the others are skipped without a failing query.
 */
class DatabaseIsGc2Test extends Unit
{
    protected UnitTester $tester;

    public function testGc2DatabaseIsRecognised(): void
    {
        $connection = new Connection(database: 'mydb');
        try {
            new Model($connection)->prepare("SELECT 1")->execute();
        } catch (Throwable $e) {
            $this->markTestSkipped('mydb not reachable: ' . $e->getMessage());
        }
        $this->assertTrue(Database::isGc2($connection));
    }

    public function testDatabaseWithoutSettingsSchemaIsNot(): void
    {
        $this->assertFalse(Database::isGc2(new Connection(database: 'postgres')));
    }

    public function testUnreachableDatabaseIsNot(): void
    {
        $this->assertFalse(Database::isGc2(new Connection(database: 'no_such_database_' . uniqid())));
    }
}
