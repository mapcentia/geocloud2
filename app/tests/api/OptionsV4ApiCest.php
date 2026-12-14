<?php

use Codeception\Util\HttpCode;

/**
 * GET /api/v4/options (app/api/v4/controllers/Options.php): the server settings a map
 * client needs before anyone has signed in. It replaces the script /api/v1/baselayerjs
 * for clients on v4. What it may and may not give is covered by OptionsPresenterTest;
 * this suite covers the route.
 */
class OptionsV4ApiCest
{
    public function shouldAnswerWithoutAToken(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendGET('/api/v4/options');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseIsJson();
        // Fetched on every start of a client: a browser may reuse it for a while
        $I->seeHttpHeader('Cache-Control', 'private, max-age=300');
        $I->dontSeeHttpHeader('Pragma');
        $options = json_decode($I->grabResponse(), true);
        $I->assertSame(['base_layers', 'map_attribution', 'sub_domains_for_tiles', 'open_id', 'client_keys', 'host'], array_keys($options));
        // The configured public address or null, never one made from the request
        $I->assertTrue($options['host'] === null || (bool)preg_match('#^https?://[^/]+$#', $options['host']));
        $I->assertTrue(array_is_list($options['base_layers']));
        $I->assertSame(['bing', 'google', 'digital_globe', 'here'], array_keys($options['client_keys']));
    }

    public function shouldAnswerPreflight(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Access-Control-Request-Method', 'GET');
        $I->sendOPTIONS('/api/v4/options');
        $I->seeResponseCodeIsSuccessful();
        $I->deleteHeader('Access-Control-Request-Method');
    }

    public function shouldBeReadOnly(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/options', json_encode(['map_attribution' => 'x']));
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
        $I->sendPATCH('/api/v4/options', json_encode(['map_attribution' => 'x']));
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
        $I->sendDELETE('/api/v4/options');
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
    }
}
