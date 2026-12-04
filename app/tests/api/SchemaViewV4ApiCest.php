<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Util\HttpCode;

/**
 * Tests app/api/v4/controllers/SchemaView.php: creating views and materialized views
 * from a SELECT and replacing a plain view's definition
 * (docs/superpowers/specs/2026-12-04-views-api-design.md). A materialized view is
 * created without data; dropping, renaming and columns stay with the Table API.
 */
class SchemaViewV4ApiCest
{
    private DateTime $date;
    private string $password = 'A1abcabcabc';
    private string $userId;
    private string $token;
    private string $subUserToken;
    private string $schemaName;

    public function __construct()
    {
        $this->date = new DateTime();
        $this->schemaName = 'view_test_' . $this->date->getTimestamp();
    }

    private function owner(ApiTester $I): void
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
    }

    private function views(string $view = ''): string
    {
        return '/api/v4/schemas/' . $this->schemaName . '/views' . ($view === '' ? '' : '/' . $view);
    }

    private function src(): string
    {
        return $this->schemaName . '.src';
    }

    private function view(ApiTester $I, string $name): array
    {
        $I->sendGET($this->views($name));
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true);
    }

    public function shouldPrepare(ApiTester $I)
    {
        $ts = $this->date->getTimestamp();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'View test ' . $ts, 'email' => 'viewtest' . $ts . '@example.com', 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        $this->owner($I);
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schemaName]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
            'name' => 'src',
            'columns' => [['name' => 'gid', 'type' => 'int4'], ['name' => 'name', 'type' => 'text'], ['name' => 'the_geom', 'type' => 'geometry(Point,4326)']],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/v4/sql', json_encode([
            'q' => "INSERT INTO {$this->src()} (gid, name, the_geom) VALUES (1, 'a', ST_GeomFromText('POINT(1 1)', 4326)), (2, 'b', ST_GeomFromText('POINT(2 2)', 4326))",
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);

        $I->sendPOST('/api/v2/session/start', json_encode([
            'user' => $this->userId, 'password' => $this->password, 'schema' => 'public',
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $I->capturePHPSESSID());
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'view sub ' . $ts, 'email' => 'viewsub' . $ts . '@example.com',
            'password' => $this->password, 'subuser' => true,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $subUserId = json_decode($I->grabResponse())->data->screenname;
        $I->deleteHeader('Cookie');
        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $subUserId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->subUserToken = json_decode($I->grabResponse())->access_token;
    }

    public function shouldCreateAPlainView(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode(['name' => 'v_plain', 'definition' => "SELECT gid, name, the_geom FROM {$this->src()}"]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertStringEndsWith('/views/v_plain', $I->grabHttpHeader('Location'));
        $view = $this->view($I, 'v_plain');
        $I->assertSame('v_plain', $view['name']);
        $I->assertFalse($view['materialized']);
        $I->assertNull($view['populated']);
        $I->assertStringContainsString('FROM', $view['definition']);
        $I->assertSame($this->views('v_plain'), $view['_links']['self']);
        $I->assertSame('/api/v4/schemas/' . $this->schemaName . '/tables/v_plain', $view['_links']['table']);
    }

    public function shouldCreateAMaterializedViewWithoutData(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode(['name' => 'v_mat', 'definition' => "SELECT gid, name, the_geom FROM {$this->src()}", 'materialized' => true]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $view = $this->view($I, 'v_mat');
        $I->assertTrue($view['materialized']);
        $I->assertFalse($view['populated']);
    }

    // A later view in a list may select from an earlier one
    public function shouldCreateAListInOrder(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode([
            ['name' => 'v_a', 'definition' => "SELECT gid FROM {$this->src()}"],
            ['name' => 'v_b', 'definition' => "SELECT gid FROM {$this->schemaName}.v_a"],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertStringEndsWith('/views/v_a,v_b', $I->grabHttpHeader('Location'));
        $I->sendGET($this->views('v_a,v_b'));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertCount(2, json_decode($I->grabResponse(), true));
    }

    public function aFailureInAListCreatesNone(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode([
            ['name' => 'v_ok', 'definition' => "SELECT gid FROM {$this->src()}"],
            ['name' => 'v_bad', 'definition' => 'SELECT FROM nowhere_at_all'],
        ]));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INVALID_DEFINITION']);
        $I->sendGET($this->views('v_ok'));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'VIEW_NOT_FOUND']);
    }

    public function shouldListViewsOfTheSchema(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET($this->views());
        $I->seeResponseCodeIs(HttpCode::OK);
        $rows = json_decode($I->grabResponse(), true);
        $I->assertTrue(array_is_list($rows));
        $I->assertSame(['v_a', 'v_b', 'v_mat', 'v_plain'], array_column($rows, 'name'));
    }

    public function aTableIsNotAView(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET($this->views('src'));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'VIEW_NOT_FOUND']);
    }

    public function shouldRefuseAnExistingName(ApiTester $I)
    {
        $this->owner($I);
        foreach (['v_plain', 'src'] as $name) {
            $I->sendPOST($this->views(), json_encode(['name' => $name, 'definition' => 'SELECT 1 AS a']));
            $I->seeResponseCodeIs(HttpCode::CONFLICT);
            $I->seeResponseContainsJson(['errorCode' => 'RELATION_EXISTS']);
        }
    }

    public function shouldRefuseNamesThatAreNotIdentifiers(ApiTester $I)
    {
        $this->owner($I);
        foreach (['1abc', 'a-b', 'a"b', str_repeat('a', 64)] as $name) {
            $I->sendPOST($this->views(), json_encode(['name' => $name, 'definition' => 'SELECT 1 AS a']));
            $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
            $I->seeResponseContainsJson(['errorCode' => 'INVALID_NAME']);
        }
    }

    // The definition is SQL from the caller; it must not be a way to run a second statement
    public function shouldRefuseAStackedStatement(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode(['name' => 'v_stack', 'definition' => "SELECT 1 AS a; CREATE TABLE {$this->schemaName}.hacked (i int)"]));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INVALID_DEFINITION']);
        $I->sendGET('/api/v4/schemas/' . $this->schemaName . '/tables/hacked');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendGET($this->views('v_stack'));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function aTrailingCommentDoesNotSwallowWithNoData(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode(['name' => 'v_comment', 'definition' => "SELECT gid FROM {$this->src()} -- note", 'materialized' => true]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertFalse($this->view($I, 'v_comment')['populated']);
    }

    // A NUL byte ends the statement for PostgreSQL's client library; WITH NO DATA would be cut off
    public function aNulByteInADefinitionIsRefused(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode(['name' => 'v_nul', 'definition' => "SELECT gid FROM {$this->src()}\0", 'materialized' => true]));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INVALID_DEFINITION']);
        $I->sendGET($this->views('v_nul'));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function aJsonbQuestionMarkOperatorWorks(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->views(), json_encode(['name' => 'v_json', 'definition' => "SELECT '{\"a\":1}'::jsonb ? 'a' AS has_a"]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    public function shouldReplaceAPlainView(ApiTester $I)
    {
        $this->owner($I);
        // Read the columns first, so a stale cache would show
        $I->sendGET('/api/v4/schemas/' . $this->schemaName . '/tables/v_plain');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->stopFollowingRedirects();
        $I->sendPATCH($this->views('v_plain'), json_encode(['definition' => "SELECT gid, name, the_geom, 1 AS extra FROM {$this->src()}"]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->assertStringEndsWith('/views/v_plain', $I->grabHttpHeader('Location'));
        $I->assertStringContainsString('extra', $this->view($I, 'v_plain')['definition']);
        $I->sendGET('/api/v4/schemas/' . $this->schemaName . '/tables/v_plain');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertContains('extra', json_decode($I->grabResponse(), true)['_columns']);
    }

    public function shouldRefuseAnIncompatibleReplacement(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPATCH($this->views('v_plain'), json_encode(['definition' => "SELECT name FROM {$this->src()}"]));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INVALID_DEFINITION']);
    }

    public function shouldRefuseReplacingAMaterializedView(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPATCH($this->views('v_mat'), json_encode(['definition' => 'SELECT 1 AS a']));
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->seeResponseContainsJson(['errorCode' => 'MATERIALIZED_VIEW_NOT_REPLACEABLE']);
        $I->assertStringContainsString('/api/v4/schemas/' . $this->schemaName . '/tables/v_mat', json_decode($I->grabResponse(), true)['message']);
    }

    public function patchNeverCreates(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPATCH($this->views('nope'), json_encode(['definition' => 'SELECT 1 AS a']));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'VIEW_NOT_FOUND']);
        $I->sendPATCH($this->views('src'), json_encode(['definition' => 'SELECT 1 AS a']));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function patchTakesOnlyADefinition(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPATCH($this->views('v_plain'), json_encode(['name' => 'x']));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INPUT_VALIDATION_ERROR']);
    }

    public function deleteAndPutAreNotAllowed(ApiTester $I)
    {
        $this->owner($I);
        $I->sendDELETE($this->views('v_plain'));
        $I->seeResponseCodeIs(HttpCode::METHOD_NOT_ALLOWED);
        $I->sendPUT($this->views('v_plain'), json_encode(['definition' => 'SELECT 1 AS a']));
        $I->seeResponseCodeIs(HttpCode::METHOD_NOT_ALLOWED);
        $this->view($I, 'v_plain');
    }

    // A materialized view holds nothing until its first refresh and cannot be selected
    // from. It must still be there for everything that lists or describes relations.
    public function anUnpopulatedMaterializedViewIsListedEverywhere(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET('/api/v4/schemas/' . $this->schemaName . '/tables/v_mat');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame('MATERIALIZED VIEW', json_decode($I->grabResponse(), true)['_type']);
        $I->sendGET('/api/v4/schemas/' . $this->schemaName . '/tables');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertContains('v_mat', array_column(json_decode($I->grabResponse(), true), 'name'));
        $I->sendGET('/api/v4/layers/' . $this->schemaName . '.v_mat.the_geom');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET($this->views());
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    public function aViewIsALayerStraightAway(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET('/api/v4/layers/' . $this->schemaName . '.v_plain.the_geom');
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    public function subUserIsRefused(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->subUserToken);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendGET($this->views());
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->seeResponseContainsJson(['errorCode' => 'SUPER_USER_ONLY']);
        $I->sendPOST($this->views(), json_encode(['name' => 'v_sub', 'definition' => 'SELECT 1 AS a']));
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    public function shouldAnswerPreflight(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Origin', 'https://app.example.com');
        $I->haveHttpHeader('Access-Control-Request-Method', 'POST');
        foreach ([$this->views(), $this->views('v_plain')] as $uri) {
            $I->sendOPTIONS($uri);
            $I->seeResponseCodeIsSuccessful();
        }
    }

    public function unknownSchemaIsNotFound(ApiTester $I)
    {
        $this->owner($I);
        $I->sendGET('/api/v4/schemas/no_such_schema_' . $this->date->getTimestamp() . '/views');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function shouldCleanUp(ApiTester $I)
    {
        $this->owner($I);
        $I->sendDELETE('/api/v4/schemas/' . $this->schemaName);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
    }
}
