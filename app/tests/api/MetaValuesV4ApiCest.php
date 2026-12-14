<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Util\HttpCode;

/**
 * GET /api/v4/meta-values (app/api/v4/controllers/MetaValues.php): the groups and tags
 * in use on the relations of the database, across every schema. Checks that the lists
 * are unique, sorted and free of empty values, that a tag with a comma stays one tag,
 * that odd stored tags do no harm, that a sub-user may read it, and that a token is required.
 */
class MetaValuesV4ApiCest
{
    private $password = 'A1abcabcabc';
    private $userId;
    private $token;
    private $subUserId;
    private $subToken;
    private $s1;
    private $s2;

    private function asSuper(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
    }

    private function asSub(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->subToken);
    }

    public function shouldPrepareUsersAndTokens(ApiTester $I)
    {
        $ts = time();

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => "metavalues super $ts", 'email' => "metavaluessuper$ts@example.com", 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        // Sub-user, created through the super-user's session
        $I->sendPOST('/api/v2/session/start', json_encode([
            'user' => $this->userId, 'password' => $this->password, 'schema' => 'public',
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $sessionCookie = $I->capturePHPSESSID();

        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $sessionCookie);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => "metavalues sub $ts", 'email' => "metavaluessub$ts@example.com",
            'password' => $this->password, 'subuser' => true,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->subUserId = json_decode($I->grabResponse())->data->screenname;
        $I->deleteHeader('Cookie');

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->subUserId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->subToken = json_decode($I->grabResponse())->access_token;
    }

    private function values(ApiTester $I): array
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/meta-values');
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true);
    }

    private function patch(ApiTester $I, string $rel, array $meta): void
    {
        $this->asSuper($I);
        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [$rel => $meta]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();
    }

    public function shouldPrepareTablesInTwoSchemas(ApiTester $I)
    {
        $ts = time();
        $this->s1 = "mv_a_$ts";
        $this->s2 = "mv_b_$ts";
        $this->asSuper($I);
        foreach ([$this->s1 => ['a', 'c', 'd', 'e', 'f'], $this->s2 => ['b']] as $schema => $tables) {
            $I->sendPOST('/api/v4/schemas', json_encode(['name' => $schema]));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            foreach ($tables as $table) {
                $I->sendPOST("/api/v4/schemas/$schema/tables", json_encode([
                    'name' => $table,
                    'columns' => [['name' => 'gid', 'type' => 'serial'], ['name' => 'the_geom', 'type' => 'geometry(Point,4326)']],
                ]));
                $I->seeResponseCodeIs(HttpCode::CREATED);
            }
        }
    }

    public function shouldBeEmptyBeforeAnythingIsSet(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/meta-values');
        $I->seeResponseCodeIs(HttpCode::OK);
        // JSON arrays, not objects or null
        $I->assertSame('{"groups":[],"tags":[]}', $I->grabResponse());
    }

    public function shouldListValuesAcrossSchemas(ApiTester $I)
    {
        $this->patch($I, "$this->s1.a", ['group' => 'Veje', 'tags' => ['vand, spildevand', 'plan']]);
        $this->patch($I, "$this->s2.b", ['group' => 'veje', 'tags' => ['plan', 'natur']]);
        $this->patch($I, "$this->s1.c", ['group' => '', 'tags' => null]);
        $this->patch($I, "$this->s1.d", ['group' => '   ']);

        $values = $this->values($I);
        // Unique and sorted; an empty or blank group is left out, case is kept
        $I->assertSame(['Veje', 'veje'], $values['groups']);
        // A tag with a comma is one tag
        $I->assertSame(['natur', 'plan', 'vand, spildevand'], $values['tags']);
    }

    /** Tags older code may have left behind: a JSON string, the string "null", an empty list. */
    public function shouldSurviveOddStoredTags(ApiTester $I)
    {
        // The Metadata API only stores lists, so these are written straight to the table
        $connection = new \app\inc\Connection(database: $this->userId);
        $model = new \app\inc\Model(connection: $connection);
        foreach (['d' => '"null"', 'e' => '"just a string"', 'f' => '[]'] as $table => $json) {
            $res = $model->prepare("UPDATE settings.geometry_columns_join SET tags = :tags::jsonb WHERE _key_ = :key");
            $model->execute($res, ['tags' => $json, 'key' => "$this->s1.$table.the_geom"]);
            $I->assertSame(1, $res->rowCount());
        }
        \app\inc\Model::disconnect($connection);
        $I->assertSame(['natur', 'plan', 'vand, spildevand'], $this->values($I)['tags']);
    }

    public function subUserMayRead(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendGET('/api/v4/meta-values');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame(['Veje', 'veje'], json_decode($I->grabResponse(), true)['groups']);
    }

    public function shouldRequireAToken(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendGET('/api/v4/meta-values');
        // v4 answers a missing token with 401 MISSING_TOKEN
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->seeResponseContainsJson(['success' => false]);
    }

    public function shouldAnswerPreflight(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Access-Control-Request-Method', 'GET');
        $I->sendOPTIONS('/api/v4/meta-values');
        $I->seeResponseCodeIsSuccessful();
        $I->deleteHeader('Access-Control-Request-Method');
    }

    public function shouldRejectWrite(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendPOST('/api/v4/meta-values', json_encode([]));
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
        $I->seeResponseContainsJson(['errorCode' => 'NOT_ACCEPTABLE']);
    }
}
