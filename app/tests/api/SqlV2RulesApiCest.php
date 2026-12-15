<?php

use Codeception\Util\HttpCode;

/**
 * Rules (settings.geofence, service "sql") on the v2 SQL API for a caller without
 * credentials. The caller is "*" to the rules, never the owner of the database: with
 * "allow the owner, limit everybody else" an anonymous write must stay inside the limit.
 */
class SqlV2RulesApiCest
{
    private $date;
    private $password = 'A1abcabcabc';
    private $userId;
    private $token;
    private $schemaName;
    private array $ruleIds = [];

    public function __construct()
    {
        $this->date = new DateTime();
        $this->schemaName = 'sql_v2_rules_test_' . $this->date->getTimestamp();
    }

    /** As the owner, over v4: seeds and reads the table. */
    private function ownerSql(ApiTester $I, string $q): array
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/sql', json_encode(['q' => $q]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->deleteHeader('Authorization');
        return json_decode($I->grabResponse(), true)['data'] ?? [];
    }

    /** Without credentials, over v2. */
    private function anonymousSql(ApiTester $I, string $q): array
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/sql/' . $this->userId, json_encode(['q' => $q]));
        return json_decode($I->grabResponse(), true) ?? [];
    }

    private function rows(ApiTester $I): array
    {
        return array_column($this->ownerSql($I, "SELECT gid || ':' || name AS r FROM {$this->schemaName}.poi ORDER BY gid"), 'r');
    }

    private function seed(ApiTester $I): void
    {
        $this->ownerSql($I, "DELETE FROM {$this->schemaName}.poi");
        $this->ownerSql($I, "INSERT INTO {$this->schemaName}.poi (gid, name) VALUES (1, 'in_a'), (2, 'out_b')");
        $this->ownerSql($I, "SELECT setval(pg_get_serial_sequence('{$this->schemaName}.poi', 'gid'), 100)");
    }

    private function rule(ApiTester $I, int $priority, string $username, string $access, ?string $filter = null): void
    {
        $body = [
            'priority' => $priority, 'username' => $username, 'service' => 'sql', 'request' => '*',
            'schema' => $this->schemaName, 'table' => 'poi', 'iprange' => '*', 'access' => $access,
        ];
        if ($filter !== null) {
            $body['filter'] = $filter;
        }
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/rules', json_encode($body));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->ruleIds[] = basename($I->grabHttpHeader('Location'));
        $I->deleteHeader('Authorization');
    }

    public function shouldPrepare(ApiTester $I)
    {
        $ts = $this->date->getTimestamp();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'Sql v2 rules test user ' . $ts, 'email' => 'sqlv2rules' . $ts . '@example.com', 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schemaName]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
            'name' => 'poi',
            'columns' => [
                ['name' => 'gid', 'type' => 'serial'],
                ['name' => 'name', 'type' => 'varchar'],
                ['name' => 'the_geom', 'type' => 'geometry(Point,4326)'],
            ],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables/poi/constraints', json_encode([
            'constraint' => 'primary', 'columns' => ['gid'],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->deleteHeader('Authorization');

        // Open the layer for writes without credentials
        $I->sendPOST('/api/v2/session/start', json_encode([
            'user' => $this->userId, 'password' => $this->password, 'schema' => $this->schemaName,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $I->capturePHPSESSID());
        $I->sendPUT('/controllers/layer/records/' . $this->schemaName . '.poi.the_geom', json_encode([
            'data' => ['authentication' => 'None', '_key_' => $this->schemaName . '.poi.the_geom'],
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->deleteHeader('Cookie');
        $I->sendGET('/api/v2/session/stop');
    }

    public function shouldWriteAnonymouslyWithoutRules(ApiTester $I)
    {
        $this->seed($I);
        $res = $this->anonymousSql($I, "UPDATE {$this->schemaName}.poi SET name = 'out_x' WHERE gid = 1");
        $I->assertTrue($res['success'] ?? false);
        $I->assertSame(['1:out_x', '2:out_b'], $this->rows($I));
    }

    public function shouldHoldAnonymousWritesToTheLimitForEverybody(ApiTester $I)
    {
        $this->rule($I, 1, $this->userId, 'allow');
        $this->rule($I, 2, '*', 'limit', "name like 'in%'");

        $this->seed($I);
        // A row inside the limit may not be moved out of it
        $res = $this->anonymousSql($I, "UPDATE {$this->schemaName}.poi SET name = 'out_x' WHERE gid = 1");
        $I->assertFalse($res['success'] ?? true);
        $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I));
        // A row outside the limit may not be inserted
        $res = $this->anonymousSql($I, "INSERT INTO {$this->schemaName}.poi (name) VALUES ('out_new')");
        $I->assertFalse($res['success'] ?? true);
        $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I));
        // A row outside the limit may not be touched or deleted
        $this->anonymousSql($I, "UPDATE {$this->schemaName}.poi SET name = 'out_x' WHERE gid = 2");
        $this->anonymousSql($I, "DELETE FROM {$this->schemaName}.poi WHERE gid = 2");
        $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I));
        // Inside the limit the write goes through
        $res = $this->anonymousSql($I, "UPDATE {$this->schemaName}.poi SET name = 'in_x' WHERE gid = 1");
        $I->assertTrue($res['success'] ?? false);
        $I->assertSame(['1:in_x', '2:out_b'], $this->rows($I));
        // And only the rows inside it are read
        $res = $this->anonymousSql($I, "SELECT name FROM {$this->schemaName}.poi");
        $I->assertSame(['in_x'], array_map(fn($f) => $f['properties']['name'], $res['features'] ?? []));
    }

    public function shouldLeaveTheOwnerOutsideTheLimit(ApiTester $I)
    {
        $this->seed($I);
        $this->ownerSql($I, "UPDATE {$this->schemaName}.poi SET name = 'out_x' WHERE gid = 1");
        $I->assertSame(['1:out_x', '2:out_b'], $this->rows($I));
    }

    public function shouldCleanUpRules(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendDELETE('/api/v4/rules/' . implode(',', $this->ruleIds));
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
    }
}
