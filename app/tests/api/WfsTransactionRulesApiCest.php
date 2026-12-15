<?php

use Codeception\Util\HttpCode;

/**
 * Rules (settings.geofence, service "wfst") must hold for WFS-T on both the v4 route and
 * the legacy /wfs route: deny and limit for insert, update and delete, and an anonymous
 * request must be judged as "*", never as the owner of the database.
 */
class WfsTransactionRulesApiCest
{
    private const array ROUTES = ['v4', 'legacy'];
    private const string FILTER = "name like 'in%'";

    private $date;
    private $userName;
    private $password;
    private $userEmail;
    private $userId;
    private $token;
    private $schemaName;
    private array $ruleIds = [];

    public function __construct()
    {
        $this->date = new DateTime();
        $this->userName = 'Wfs rules test user ' . $this->date->getTimestamp();
        $this->password = 'A1abcabcabc';
        $this->userEmail = 'wfsrulestest' . $this->date->getTimestamp() . '@example.com';
        $this->schemaName = 'wfs_rules_test_' . $this->date->getTimestamp();
    }

    private function ns(): string
    {
        return 'http://localhost/' . $this->userId . '/' . $this->schemaName;
    }

    private function insertXml(string $name): string
    {
        $ns = $this->ns();
        return '<Transaction xmlns="http://www.opengis.net/wfs" service="WFS" version="1.1.0"
             xmlns:gml="http://www.opengis.net/gml">
                <Insert xmlns="http://www.opengis.net/wfs">
                    <poi xmlns="' . $ns . '">
                        <name xmlns="' . $ns . '">' . $name . '</name>
                        <the_geom xmlns="' . $ns . '">
                            <gml:Point srsName="urn:ogc:def:crs:EPSG::4326">
                                <gml:pos>55.7 9.5</gml:pos>
                            </gml:Point>
                        </the_geom>
                    </poi>
                </Insert>
            </Transaction>';
    }

    private function updateXml(int $gid, string $name): string
    {
        return '<Transaction xmlns="http://www.opengis.net/wfs" service="WFS" version="1.1.0"
             xmlns:s="' . $this->ns() . '">
                <Update typeName="s:poi">
                    <Property><Name>s:name</Name><Value>' . $name . '</Value></Property>
                    <Filter xmlns="http://www.opengis.net/ogc"><FeatureId fid="poi.' . $gid . '"/></Filter>
                </Update>
            </Transaction>';
    }

    private function deleteXml(int $gid): string
    {
        return '<Transaction xmlns="http://www.opengis.net/wfs" service="WFS" version="1.1.0"
             xmlns:s="' . $this->ns() . '">
                <Delete typeName="s:poi">
                    <Filter xmlns="http://www.opengis.net/ogc"><FeatureId fid="poi.' . $gid . '"/></Filter>
                </Delete>
            </Transaction>';
    }

    private function sql(ApiTester $I, string $q): array
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/sql', json_encode(['q' => $q]));
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true)['data'] ?? [];
    }

    /** The rows of poi as "gid:name", read straight from the table. */
    private function rows(ApiTester $I): array
    {
        return array_column($this->sql($I, "SELECT gid || ':' || name AS r FROM {$this->schemaName}.poi ORDER BY gid"), 'r');
    }

    /** Row 1 is inside the limit filter, row 2 outside. The rules are service "wfst", so the SQL API is not bound by them. */
    private function seed(ApiTester $I): void
    {
        $this->sql($I, "DELETE FROM {$this->schemaName}.poi");
        $this->sql($I, "INSERT INTO {$this->schemaName}.poi (gid, name, the_geom) VALUES "
            . "(1, 'in_a', ST_SetSRID(ST_MakePoint(9.5, 55.7), 4326)), (2, 'out_b', ST_SetSRID(ST_MakePoint(9.5, 55.7), 4326))");
        $this->sql($I, "SELECT setval(pg_get_serial_sequence('{$this->schemaName}.poi', 'gid'), 100)");
    }

    private function clearRules(ApiTester $I): void
    {
        if (!$this->ruleIds) {
            return;
        }
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendDELETE('/api/v4/rules/' . implode(',', $this->ruleIds));
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
        $this->ruleIds = [];
    }

    private function rule(ApiTester $I, int $priority, string $username, string $request, string $access, ?string $filter = null): void
    {
        $body = [
            'priority' => $priority, 'username' => $username, 'service' => 'wfst', 'request' => $request,
            'schema' => $this->schemaName, 'table' => 'poi', 'iprange' => '*', 'access' => $access,
        ];
        if ($filter !== null) {
            $body['filter'] = $filter;
        }
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/rules', json_encode($body));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $location = $I->grabHttpHeader('Location');
        $this->ruleIds[] = substr($location, strrpos($location, '/') + 1);
    }

    /** Sends a transaction on one route; $anonymous leaves the credentials out. */
    private function transact(ApiTester $I, string $route, string $xml, bool $anonymous = false): string
    {
        $I->deleteHeader('Authorization');
        if (!$anonymous) {
            $I->haveHttpHeader('Authorization', $route === 'v4'
                ? 'Bearer ' . $this->token
                : 'Basic ' . base64_encode($this->userId . ':' . $this->password));
        }
        $I->haveHttpHeader('Content-Type', 'text/xml');
        $I->sendPOST($route === 'v4'
            ? '/api/v4/wfs/schema/' . $this->schemaName . '/database/' . $this->userId . '/srs/4326'
            : '/wfs/' . $this->userId . '/' . $this->schemaName . '/4326', $xml);
        $I->seeResponseCodeIs(HttpCode::OK);
        $body = $I->grabResponse();
        $I->deleteHeader('Authorization');
        return $body;
    }

    private function assertRefused(ApiTester $I, string $body, string $route): void
    {
        $I->assertStringContainsString('Exception', $body, $route);
        $I->assertStringNotContainsString('TransactionResponse', $body, $route);
    }

    public function shouldPrepareUserSchemaAndLayer(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => $this->userName, 'email' => $this->userEmail, 'password' => $this->password,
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
    }

    public function shouldTransactWithoutRules(ApiTester $I)
    {
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            $body = $this->transact($I, $route, $this->insertXml('new'));
            $I->assertStringContainsString('<wfs:totalInserted>1</wfs:totalInserted>', $body, $route);
            $I->assertSame(['1:in_a', '2:out_b', '101:new'], $this->rows($I), $route);
        }
    }

    public function shouldRefuseInsertOnDenyRule(ApiTester $I)
    {
        $this->rule($I, 1, '*', 'insert', 'deny');
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            $body = $this->transact($I, $route, $this->insertXml('new'));
            $this->assertRefused($I, $body, $route);
            $I->assertStringContainsString('DENY', $body, $route);
            $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I), $route);
        }
        $this->clearRules($I);
    }

    public function shouldRefuseUpdateOnDenyRule(ApiTester $I)
    {
        $this->rule($I, 1, '*', 'update', 'deny');
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            $body = $this->transact($I, $route, $this->updateXml(1, 'in_x'));
            $this->assertRefused($I, $body, $route);
            $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I), $route);
        }
        $this->clearRules($I);
    }

    public function shouldRefuseDeleteOnDenyRule(ApiTester $I)
    {
        $this->rule($I, 1, '*', 'delete', 'deny');
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            $body = $this->transact($I, $route, $this->deleteXml(1));
            $this->assertRefused($I, $body, $route);
            $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I), $route);
        }
        $this->clearRules($I);
    }

    public function shouldHoldInsertToLimitRule(ApiTester $I)
    {
        $this->rule($I, 1, '*', 'insert', 'limit', self::FILTER);
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            $body = $this->transact($I, $route, $this->insertXml('out_new'));
            $this->assertRefused($I, $body, $route);
            $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I), $route);

            $body = $this->transact($I, $route, $this->insertXml('in_new'));
            $I->assertStringContainsString('<wfs:totalInserted>1</wfs:totalInserted>', $body, $route);
            $I->assertContains('in_new', array_map(fn($r) => explode(':', $r)[1], $this->rows($I)), $route);
        }
        $this->clearRules($I);
    }

    public function shouldHoldUpdateToLimitRule(ApiTester $I)
    {
        $this->rule($I, 1, '*', 'update', 'limit', self::FILTER);
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            // A row inside the filter that stays inside
            $body = $this->transact($I, $route, $this->updateXml(1, 'in_x'));
            $I->assertStringContainsString('<wfs:totalUpdated>1</wfs:totalUpdated>', $body, $route);
            $I->assertSame(['1:in_x', '2:out_b'], $this->rows($I), $route);
            // A row inside the filter may not be moved out of it
            $this->assertRefused($I, $this->transact($I, $route, $this->updateXml(1, 'out_x')), $route);
            $I->assertSame(['1:in_x', '2:out_b'], $this->rows($I), $route);
            // A row outside the filter may not be touched, nor moved into it
            $this->transact($I, $route, $this->updateXml(2, 'out_x'));
            $this->transact($I, $route, $this->updateXml(2, 'in_y'));
            $I->assertSame(['1:in_x', '2:out_b'], $this->rows($I), $route);
        }
        $this->clearRules($I);
    }

    public function shouldHoldDeleteToLimitRule(ApiTester $I)
    {
        $this->rule($I, 1, '*', 'delete', 'limit', self::FILTER);
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            $this->transact($I, $route, $this->deleteXml(2));
            $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I), $route);

            $body = $this->transact($I, $route, $this->deleteXml(1));
            $I->assertStringContainsString('<wfs:totalDeleted>1</wfs:totalDeleted>', $body, $route);
            $I->assertSame(['2:out_b'], $this->rows($I), $route);
        }
        $this->clearRules($I);
    }

    public function shouldOpenLayerForAnonymousWrites(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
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
    }

    // "Allow the owner, deny everybody else": an anonymous request is everybody else.
    public function shouldJudgeAnonymousRequestsAsEverybodyNotAsOwner(ApiTester $I)
    {
        $this->rule($I, 1, $this->userId, '*', 'allow');
        $this->rule($I, 2, '*', '*', 'deny');
        foreach (self::ROUTES as $route) {
            $this->seed($I);
            foreach ([$this->insertXml('new'), $this->updateXml(1, 'in_x'), $this->deleteXml(1)] as $xml) {
                $this->assertRefused($I, $this->transact($I, $route, $xml, anonymous: true), $route);
                $I->assertSame(['1:in_a', '2:out_b'], $this->rows($I), $route);
            }
            $body = $this->transact($I, $route, $this->updateXml(1, 'in_x'));
            $I->assertStringContainsString('<wfs:totalUpdated>1</wfs:totalUpdated>', $body, $route);
            $I->assertSame(['1:in_x', '2:out_b'], $this->rows($I), $route);
        }
        $this->clearRules($I);
    }

    public function shouldCleanUpRules(ApiTester $I)
    {
        $this->clearRules($I);
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendGET('/api/v4/rules');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame('[]', trim($I->grabResponse()));
    }
}
