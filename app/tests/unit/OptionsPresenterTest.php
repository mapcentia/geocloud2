<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

use app\api\v4\controllers\Options;
use Codeception\Test\Unit;

/**
 * GET /api/v4/options is read without a token, so what it gives of App.php is picked by
 * name. A setting that is not on the list must not reach the answer, whatever is added
 * to the configuration later.
 */
class OptionsPresenterTest extends Unit
{
    public function testGivesOnlyTheNamedSettings(): void
    {
        $out = Options::present([
            'baseLayers' => [['id' => 'osm', 'name' => 'OSM']],
            'mapAttribution' => 'Powered by x',
            'subDomainsForTiles' => ['a', 'b'],
            'bingApiKey' => 'bing', 'googleApiKey' => 'google', 'digitalGlobeKey' => 'dg',
            'hereApp' => ['App_Id' => 'id', 'App_Code' => 'code'],
            'masterPw' => 'secret', 'host' => 'http://internal', 'gc2scheduler' => ['x' => 1],
            'configuredHost' => 'https://gc2.example.com/',
        ]);
        $this->assertSame(['base_layers', 'map_attribution', 'sub_domains_for_tiles', 'open_id', 'client_keys', 'host'], array_keys($out));
        $this->assertSame('https://gc2.example.com', $out['host']);
        $this->assertSame([['id' => 'osm', 'name' => 'OSM']], $out['base_layers']);
        $this->assertSame('Powered by x', $out['map_attribution']);
        $this->assertSame(['a', 'b'], $out['sub_domains_for_tiles']);
        $this->assertNull($out['open_id']);
        $this->assertSame(['bing' => 'bing', 'google' => 'google', 'digital_globe' => 'dg',
            'here' => ['app_id' => 'id', 'app_code' => 'code']], $out['client_keys']);
        $this->assertStringNotContainsString('secret', json_encode($out));
        $this->assertStringNotContainsString('internal', json_encode($out));
    }

    public function testAnEmptyConfigurationGivesTheSameShape(): void
    {
        $out = Options::present([]);
        $this->assertSame([], $out['base_layers']);
        $this->assertNull($out['map_attribution']);
        $this->assertNull($out['sub_domains_for_tiles']);
        $this->assertNull($out['open_id']);
        $this->assertSame(['bing' => null, 'google' => null, 'digital_globe' => null, 'here' => null], $out['client_keys']);
        $this->assertNull($out['host']);
    }

    public function testHostIsTheConfiguredOneNeverTheRequestDefault(): void
    {
        // public/index.php fills "host" from the request when App.php has none
        $this->assertNull(Options::present(['host' => 'http://gc2core:80'])['host']);
        $this->assertNull(Options::present(['host' => 'http://gc2core:80', 'configuredHost' => null])['host']);
        $this->assertNull(Options::present(['configuredHost' => '/'])['host']);
        $this->assertSame('https://gc2.example.com:8443', Options::present(['configuredHost' => 'https://gc2.example.com:8443'])['host']);
    }

    public function testOpenIdIsPickedByNameSoAClientSecretStaysOnTheServer(): void
    {
        $out = Options::present(['openIdConfig' => [
            'clientId' => 'vidi', 'host' => 'https://idp.example.com', 'authUri' => 'https://idp.example.com/auth',
            'tokenUri' => 'https://idp.example.com/token', 'logoutUri' => 'https://idp.example.com/logout',
            'metaDataUri' => 'https://idp.example.com/.well-known/openid-configuration', 'scope' => 'openid',
            'redirectUris' => ['vidi' => 'https://vidi.example.com/openid.html'],
            'clientSecret' => 'do-not-leak',
        ]]);
        $this->assertSame([
            'client_id' => 'vidi', 'host' => 'https://idp.example.com', 'auth_uri' => 'https://idp.example.com/auth',
            'token_uri' => 'https://idp.example.com/token', 'logout_uri' => 'https://idp.example.com/logout',
            'metadata_uri' => 'https://idp.example.com/.well-known/openid-configuration', 'scope' => 'openid',
            'redirect_uris' => ['vidi' => 'https://vidi.example.com/openid.html'],
        ], $out['open_id']);
        $this->assertStringNotContainsString('do-not-leak', json_encode($out));
    }
}
