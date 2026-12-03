<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Util\HttpCode;

/**
 * /api/v4/features/database/{database}/schemas/{schema}/tables/{table}/[feature]
 * (app/api/v4/controllers/FeaturePublic.php): features without a token.
 *
 * What an anonymous caller may do follows the layer's authentication level: "None" reads
 * and writes, "Write" reads only, "Read/write" nothing. A token sent to this route does not
 * widen that; the token route is the one that takes a token.
 */
class FeaturePublicV4ApiCest
{
    private $ts;
    private $password = 'A1abcabcabc';
    private $userId;
    private $token;
    private $schemaName;
    private $key;
    private $writeKey;

    public function __construct()
    {
        $this->ts = time();
        $this->schemaName = 'feature_public_' . $this->ts;
    }

    private function uri(string $table, string $key = ''): string
    {
        return '/api/v4/features/database/' . $this->userId . '/schemas/' . $this->schemaName . '/tables/' . $table
            . ($key === '' ? '' : '/' . $key);
    }

    private function feature(string $name, ?string $gid = null): string
    {
        return json_encode([
            'type' => 'FeatureCollection',
            'features' => [[
                'type' => 'Feature',
                'properties' => ['name' => $name] + ($gid === null ? [] : ['gid' => (int)$gid]),
                'geometry' => ['type' => 'Point', 'coordinates' => [9.5, 55.7]],
            ]],
        ]);
    }

    private function anonymous(ApiTester $I): void
    {
        $I->deleteHeader('Authorization');
        $I->deleteHeader('Cookie');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->stopFollowingRedirects();
    }

    private function bearer(ApiTester $I): void
    {
        $I->deleteHeader('Cookie');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->stopFollowingRedirects();
    }

    private function denied(ApiTester $I): void
    {
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->seeResponseContainsJson(['errorCode' => 'AUTHENTICATION_REQUIRED']);
        $I->dontSeeHttpHeader('WWW-Authenticate');
    }

    public function shouldPrepareUserSchemaAndLayers(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => "feature public $this->ts", 'email' => "featurepublic$this->ts@example.com", 'password' => $this->password,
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
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schemaName]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        foreach (['free' => 'None', 'readable' => 'Write', 'secret' => 'Read/write'] as $table => $level) {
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
            $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [
                $this->schemaName . '.' . $table => ['authentication' => $level],
            ]]));
            $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
            // One feature in each, put there by the owner
            $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables/' . $table . '/features', $this->feature("$table by owner"));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            if ($table === 'readable') {
                $this->writeKey = basename(json_decode($I->grabResponse(), true)[0]['_links']['self']);
            }
        }
    }

    public function shouldInsertOnALayerOpenForWriting(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendPOST($this->uri('free'), $this->feature('anonymous'));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $self = json_decode($I->grabResponse(), true)[0]['_links']['self'];
        // The link is one the caller can follow without a token
        $I->assertStringStartsWith($this->uri('free') . '/', $self);
        $this->key = basename($self);
    }

    public function shouldReadWhatItInserted(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->uri('free', $this->key));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame('anonymous', json_decode($I->grabResponse(), true)['properties']['name']);
    }

    public function shouldUpdateOnALayerOpenForWriting(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendPATCH($this->uri('free'), $this->feature('changed', $this->key));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->sendGET($this->uri('free', $this->key));
        $I->assertSame('changed', json_decode($I->grabResponse(), true)['properties']['name']);
    }

    public function shouldDeleteOnALayerOpenForWriting(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendDELETE($this->uri('free', $this->key));
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
        $I->sendGET($this->uri('free', $this->key));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function shouldReadButNotWriteALayerOpenForReading(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->uri('readable', $this->writeKey));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame('readable by owner', json_decode($I->grabResponse(), true)['properties']['name']);

        $I->sendPOST($this->uri('readable'), $this->feature('anonymous'));
        $this->denied($I);
        $I->sendPATCH($this->uri('readable'), $this->feature('anonymous', $this->writeKey));
        $this->denied($I);
        $I->sendDELETE($this->uri('readable', $this->writeKey));
        $this->denied($I);

        $I->sendGET($this->uri('readable', $this->writeKey));
        $I->assertSame('readable by owner', json_decode($I->grabResponse(), true)['properties']['name'], 'nothing was written');
    }

    public function shouldNeitherReadNorWriteAProtectedLayer(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->uri('secret', '1'));
        $this->denied($I);
        $I->assertStringNotContainsString('secret by owner', $I->grabResponse());
        $I->sendPOST($this->uri('secret'), $this->feature('anonymous'));
        $this->denied($I);
        $I->sendDELETE($this->uri('secret', '1'));
        $this->denied($I);
    }

    // The route is for callers without a token; the owner's token does not open more here.
    public function aTokenDoesNotWidenThePublicRoute(ApiTester $I)
    {
        $this->bearer($I);
        $I->sendPOST($this->uri('readable'), $this->feature('with token'));
        $this->denied($I);
        $I->sendGET($this->uri('secret', '1'));
        $this->denied($I);
    }

    public function shouldReturn404ForAnUnknownTableAndDatabase(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->uri('no_such_table', '1'));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendGET('/api/v4/features/database/no_such_database_' . $this->ts . '/schemas/public/tables/x/1');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function shouldAnswerPreflight(ApiTester $I)
    {
        $this->anonymous($I);
        $I->haveHttpHeader('Access-Control-Request-Method', 'POST');
        $I->sendOPTIONS($this->uri('free'));
        $I->seeResponseCodeIsSuccessful();
        $I->deleteHeader('Access-Control-Request-Method');
    }
}
