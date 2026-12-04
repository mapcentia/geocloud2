<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Util\HttpCode;

/**
 * POST /api/v4/sql/database/{database} (app/api/v4/controllers/SqlPublic.php): SQL without a
 * token.
 *
 * The caller is anonymous and the relation's authentication level decides: "None" is read
 * and written, "Write" is read only, "Read/write" neither. A default user in the database plays no part; the route used
 * to need one and ran as it.
 */
class SqlPublicV4ApiCest
{
    private $ts;
    private $password = 'A1abcabcabc';
    private $userId;
    private $token;
    private $schemaName;

    public function __construct()
    {
        $this->ts = time();
        $this->schemaName = 'sql_public_' . $this->ts;
    }

    private function bearer(ApiTester $I): void
    {
        $I->deleteHeader('Cookie');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
    }

    private function anonymousSql(ApiTester $I, string $q, array $extra = []): void
    {
        $I->deleteHeader('Authorization');
        $I->deleteHeader('Cookie');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendPOST('/api/v4/sql/database/' . $this->userId, json_encode(['q' => $q] + $extra));
    }

    public function shouldPrepareUserSchemaAndLayers(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => "sql public $this->ts", 'email' => "sqlpublic$this->ts@example.com", 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;
        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        $this->bearer($I);
        $I->stopFollowingRedirects();
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schemaName]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        foreach (['open', 'secret', 'free'] as $table) {
            $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
                'name' => $table,
                'columns' => [
                    ['name' => 'gid', 'type' => 'serial'],
                    ['name' => 'name', 'type' => 'varchar'],
                    ['name' => 'the_geom', 'type' => 'geometry(Point,4326)'],
                ],
            ]));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables/' . $table . '/constraints', json_encode([
                'constraint' => 'primary', 'columns' => ['gid'],
            ]));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            $I->sendPOST('/api/v4/sql', json_encode([
                'q' => "INSERT INTO $this->schemaName.$table (name, the_geom) VALUES ('$table row', ST_SetSRID(ST_Point(10, 56), 4326))",
            ]));
            $I->seeResponseCodeIs(HttpCode::OK);
        }
        $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [
            $this->schemaName . '.secret' => ['authentication' => 'Read/write'],
            $this->schemaName . '.free' => ['authentication' => 'None'],
        ]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
    }

    public function shouldReadAnOpenRelation(ApiTester $I)
    {
        $this->anonymousSql($I, "SELECT name FROM $this->schemaName.open");
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame([['name' => 'open row']], json_decode($I->grabResponse(), true)['data']);
    }

    public function shouldStreamAnOpenRelation(ApiTester $I)
    {
        $this->anonymousSql($I, "SELECT name, the_geom FROM $this->schemaName.open", ['output_format' => 'ndjson', 'srs' => 4326]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertStringContainsString('"name":"open row"', $I->grabResponse());
    }

    public function shouldNotReadAProtectedRelation(ApiTester $I)
    {
        $this->anonymousSql($I, "SELECT name FROM $this->schemaName.secret");
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->assertStringNotContainsString('secret row', $I->grabResponse());
        // Not through a join with an open relation either
        $this->anonymousSql($I, "SELECT s.name FROM $this->schemaName.open o, $this->schemaName.secret s");
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    public function shouldNotWriteToARelationOpenForReadingOnly(ApiTester $I)
    {
        foreach ([
                     "INSERT INTO $this->schemaName.open (name) VALUES ('anonymous')",
                     "UPDATE $this->schemaName.open SET name = 'anonymous'",
                     "DELETE FROM $this->schemaName.open",
                 ] as $q) {
            $this->anonymousSql($I, $q);
            $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        }
        $this->anonymousSql($I, "SELECT name FROM $this->schemaName.open");
        $I->assertSame([['name' => 'open row']], json_decode($I->grabResponse(), true)['data'], 'nothing was written');
    }

    // "None" means no credentials for reading or writing, here as in anonymous WFS-T
    public function shouldWriteToARelationWithoutAuthentication(ApiTester $I)
    {
        $this->anonymousSql($I, "INSERT INTO $this->schemaName.free (name) VALUES ('anonymous')");
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->anonymousSql($I, "UPDATE $this->schemaName.free SET name = 'anonymous 2' WHERE name = 'anonymous'");
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->anonymousSql($I, "SELECT name FROM $this->schemaName.free ORDER BY gid");
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame([['name' => 'free row'], ['name' => 'anonymous 2']], json_decode($I->grabResponse(), true)['data']);
        $this->anonymousSql($I, "DELETE FROM $this->schemaName.free WHERE name = 'anonymous 2'");
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->anonymousSql($I, "SELECT name FROM $this->schemaName.free");
        $I->assertSame([['name' => 'free row']], json_decode($I->grabResponse(), true)['data']);
    }

    // The route used to run as the database's default user. It does not any more: what the
    // default user has been granted is not open to a caller without a token.
    public function aDefaultUserChangesNothing(ApiTester $I)
    {
        $sub = 'sqlpubdef' . $this->ts;
        $this->bearer($I);
        $I->sendPOST('/api/v4/users', json_encode([
            'name' => $sub, 'email' => $sub . '@example.com', 'password' => $this->password, 'default_user' => true,
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/schemas/' . $this->schemaName . '/tables/secret/privileges', json_encode(['subuser' => $sub, 'privilege' => 'read']));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);

        $this->anonymousSql($I, "SELECT name FROM $this->schemaName.open");
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->anonymousSql($I, "SELECT name FROM $this->schemaName.secret");
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $this->anonymousSql($I, "INSERT INTO $this->schemaName.secret (name) VALUES ('anonymous')");
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    public function shouldReturn404ForAnUnknownDatabase(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/sql/database/no_such_database_' . $this->ts, json_encode(['q' => 'SELECT 1 AS n']));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }
}
