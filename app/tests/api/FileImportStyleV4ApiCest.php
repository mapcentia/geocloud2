<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Util\HttpCode;

/**
 * A file with geometry imported through /api/v4/file gets one class, so the new layer
 * draws in WMS straight away (app/api/v4/controllers/File.php, Classification::defaultClass):
 * points a circle of size 10, polygons a fill and an outline, lines a width of 1, each
 * in a random colour. A layer that already has classes keeps them.
 */
class FileImportStyleV4ApiCest
{
    private const string HEX = '/^#[0-9A-F]{6}$/';

    private $ts;
    private $password = 'A1abcabcabc';
    private $userId;
    private $token;
    private $schemaName;

    public function __construct()
    {
        $this->ts = time();
        $this->schemaName = 'import_style_' . $this->ts;
    }

    private function bearer(ApiTester $I): void
    {
        $I->deleteHeader('Cookie');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
    }

    private function geojson(string $geometry): string
    {
        return json_encode(['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['name' => 'a'], 'geometry' => json_decode($geometry, true)],
        ]]);
    }

    /** Uploads a file under the given name and imports it into the test schema. */
    private function import(ApiTester $I, string $name, string $content, array $options = []): void
    {
        $path = sys_get_temp_dir() . "/$name";
        file_put_contents($path, $content);
        try {
            $I->deleteHeader('Cookie');
            $I->deleteHeader('Content-Type');
            $I->haveHttpHeader('Accept', 'application/json');
            $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
            $I->sendPOST('/api/v4/file/upload', [], ['filename' => $path]);
            $I->seeResponseCodeIs(HttpCode::CREATED);
        } finally {
            unlink($path);
        }
        $this->bearer($I);
        $I->sendPOST('/api/v4/file/process', json_encode(['file' => $name, 'schema' => $this->schemaName, 'import' => true] + $options));
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    private function classes(ApiTester $I, string $table): array
    {
        $this->bearer($I);
        $I->sendGET("/api/v4/layers/$this->schemaName.$table.the_geom/classes");
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true);
    }

    public function shouldPrepareUser(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => "import style $this->ts", 'email' => "importstyle$this->ts@example.com", 'password' => $this->password,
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
    }

    public function importedPointsGetACircleOfSizeTen(ApiTester $I)
    {
        $this->import($I, "trees_$this->ts.geojson", $this->geojson('{"type":"Point","coordinates":[0,0]}'));
        $classes = $this->classes($I, "trees_$this->ts");
        $I->assertCount(1, $classes);
        $I->assertCount(1, $classes[0]['styles']);
        $style = $classes[0]['styles'][0];
        $I->assertSame('circle', $style['symbol']);
        $I->assertEquals(10, $style['size']);
        $I->assertMatchesRegularExpression(self::HEX, $style['color']);
    }

    public function importedPolygonsGetAFillAndAnOutline(ApiTester $I)
    {
        $this->import($I, "lots_$this->ts.geojson", $this->geojson('{"type":"Polygon","coordinates":[[[-2,-2],[2,-2],[2,2],[-2,2],[-2,-2]]]}'));
        $classes = $this->classes($I, "lots_$this->ts");
        $I->assertCount(1, $classes);
        $style = $classes[0]['styles'][0];
        $I->assertMatchesRegularExpression(self::HEX, $style['color']);
        $I->assertMatchesRegularExpression(self::HEX, $style['outlinecolor']);
    }

    public function importedLinesGetAWidthOfOne(ApiTester $I)
    {
        $this->import($I, "roads_$this->ts.geojson", $this->geojson('{"type":"LineString","coordinates":[[-2,-2],[2,2]]}'));
        $classes = $this->classes($I, "roads_$this->ts");
        $I->assertCount(1, $classes);
        $style = $classes[0]['styles'][0];
        $I->assertEquals(1, $style['width']);
        $I->assertMatchesRegularExpression(self::HEX, $style['color']);
    }

    /** The point of it all: the layer draws in WMS without anyone styling it. */
    public function theImportedLayerDrawsInWms(ApiTester $I)
    {
        $fill = $this->classes($I, "lots_$this->ts")[0]['styles'][0]['color'];
        $this->bearer($I);
        $I->haveHttpHeader('Accept', '*/*');
        $I->sendGET('/api/v4/ows/schema/' . $this->schemaName . '/database/' . $this->userId
            . '?SERVICE=WMS&REQUEST=GetMap&VERSION=1.1.1&LAYERS=' . "$this->schemaName.lots_$this->ts"
            . '&SRS=EPSG:4326&BBOX=-1,-1,1,1&WIDTH=64&HEIGHT=64&FORMAT=image/png&STYLES=');
        $I->seeResponseCodeIs(HttpCode::OK);
        $body = $I->grabResponse();
        $I->assertSame("\x89PNG", substr($body, 0, 4), 'the map is a PNG, got: ' . substr($body, 0, 300));
        $im = imagecreatefromstring($body);
        $c = imagecolorsforindex($im, imagecolorat($im, 32, 32));
        $I->assertSame(strtoupper($fill), sprintf('#%02X%02X%02X', $c['red'], $c['green'], $c['blue']), 'the polygon is filled with its class colour');
    }

    /** Appending to a layer someone has styled must not add to or change their classes. */
    public function appendingToAStyledLayerLeavesItsClassesAlone(ApiTester $I)
    {
        $before = $this->classes($I, "trees_$this->ts");
        $this->import($I, "trees_$this->ts.geojson", $this->geojson('{"type":"Point","coordinates":[1,1]}'), ['append' => true]);
        $I->assertSame($before, $this->classes($I, "trees_$this->ts"));
    }

    /** A dry run imports nothing and so styles nothing. */
    public function aDryRunCreatesNoLayer(ApiTester $I)
    {
        $path = sys_get_temp_dir() . "/dry_$this->ts.geojson";
        file_put_contents($path, $this->geojson('{"type":"Point","coordinates":[0,0]}'));
        $I->deleteHeader('Content-Type');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/file/upload', [], ['filename' => $path]);
        unlink($path);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->bearer($I);
        $I->sendPOST('/api/v4/file/process', json_encode(['file' => "dry_$this->ts.geojson", 'import' => false]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendGET("/api/v4/layers/$this->schemaName.dry_$this->ts.the_geom/classes");
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function shouldCleanUp(ApiTester $I)
    {
        $this->bearer($I);
        $I->sendDELETE('/api/v4/schemas/' . $this->schemaName);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
    }
}
