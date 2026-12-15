<?php

use Codeception\Util\HttpCode;

/**
 * A MapCache tile is rendered once and served to everybody, so it cannot honour a rule
 * (settings.geofence) that denies a layer or narrows it to some rows. The v4 MapCache proxy
 * therefore refuses the tiles with 403 GEOFENCE_RULES_APPLY to an anonymous caller or a
 * sub-user that such a rule matches, as the snapshot and search APIs do. The owner is not
 * bound by rules, and an allow rule is no reason to refuse.
 *
 * "Past auth" is asserted as "not 401 and not 403": the freshly created database has no
 * generated MapCache config, so an authorized request reaches the backend and comes back
 * 200/404.
 *
 * The rules are created before the first tile request, because an allow decision is cached
 * for a minute.
 */
class MapcacheRulesApiCest
{
    private $date;
    private $password = 'A1abcabcabc';
    private $userId;
    private $subUserId;
    private $token;
    private $subToken;
    private array $ruleIds = [];

    public function __construct()
    {
        $this->date = new DateTime();
    }

    private function wmts(string $tileset): string
    {
        return '/api/v4/mapcache/database/' . $this->userId . '/wmts/1.0.0/' . $tileset . '/default/g20/8/136/78.png';
    }

    private function wms(string $layer): string
    {
        return '/api/v4/mapcache/database/' . $this->userId . '/wms?'
            . 'SERVICE=WMS&REQUEST=GetMap&VERSION=1.3.0&LAYERS=' . $layer
            . '&CRS=EPSG:4326&BBOX=-1,-1,1,1&WIDTH=32&HEIGHT=32&FORMAT=image/png&STYLES=';
    }

    private function anonymous(ApiTester $I): void
    {
        $I->deleteHeader('Authorization');
        $I->deleteHeader('Cookie');
    }

    private function basic(ApiTester $I, string $user): void
    {
        $I->deleteHeader('Cookie');
        $I->haveHttpHeader('Authorization', 'Basic ' . base64_encode($user . ':' . $this->password));
    }

    private function bearer(ApiTester $I, string $token): void
    {
        $I->deleteHeader('Cookie');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $token);
    }

    private function seePastAuth(ApiTester $I): void
    {
        $I->dontSeeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->dontSeeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    private function seeRefusedByRule(ApiTester $I): void
    {
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->assertStringContainsString('GEOFENCE_RULES_APPLY', $I->grabResponse());
    }

    private function rule(ApiTester $I, array $rule): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/rules', json_encode($rule + ['schema' => 's1', 'iprange' => '*']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->ruleIds[] = basename($I->grabHttpHeader('Location'));
    }

    public function shouldPrepare(ApiTester $I)
    {
        $ts = $this->date->getTimestamp();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'mcr_owner_' . $ts, 'email' => 'mcrowner' . $ts . '@example.com', 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        // A sub-user of the database
        $I->sendPOST('/api/v2/session/start', json_encode([
            'user' => $this->userId, 'password' => $this->password, 'schema' => 'public',
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $I->capturePHPSESSID());
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'mcr_sub_' . $ts, 'email' => 'mcrsub' . $ts . '@example.com', 'password' => $this->password, 'subuser' => true,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->subUserId = json_decode($I->grabResponse())->data->screenname;
        $I->deleteHeader('Cookie');
        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->subUserId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->subToken = json_decode($I->grabResponse())->access_token;

        // s1: one layer per case. s2: a schema no rule touches.
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        foreach (['s1' => ['open', 'limited', 'denied', 'subonly', 'allowed'], 's2' => ['open']] as $schema => $tables) {
            $I->sendPOST('/api/v4/schemas', json_encode(['name' => $schema]));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            foreach ($tables as $t) {
                $I->sendPOST('/api/v4/schemas/' . $schema . '/tables', json_encode([
                    'name' => $t, 'columns' => [['name' => 'the_geom', 'type' => 'geometry(LineString,4326)']],
                ]));
                $I->seeResponseCodeIs(HttpCode::CREATED);
                $I->sendPOST('/api/v4/layers', json_encode([
                    'name' => $schema . '.' . $t . '.the_geom',
                    'classes' => [['name' => 'All', 'sortid' => 10, 'styles' => [['color' => '#008000', 'width' => '1']]]],
                ]));
                $I->seeResponseCodeIs(HttpCode::CREATED);
                $I->sendPATCH('/api/v4/schemas/' . $schema . '/tables/' . $t . '/privileges', json_encode([
                    'subuser' => $this->subUserId, 'privilege' => 'read',
                ]));
                $I->seeResponseCodeIsSuccessful();
            }
        }

        $this->rule($I, ['username' => '*', 'service' => 'ows', 'request' => 'select', 'table' => 'limited', 'access' => 'limit', 'filter' => '1=2']);
        $this->rule($I, ['username' => '*', 'service' => '*', 'request' => '*', 'table' => 'denied', 'access' => 'deny']);
        $this->rule($I, ['username' => $this->subUserId, 'service' => 'ows', 'request' => 'select', 'table' => 'subonly', 'access' => 'deny']);
        $this->rule($I, ['username' => '*', 'service' => 'ows', 'request' => 'select', 'table' => 'allowed', 'access' => 'allow']);
        $I->deleteHeader('Authorization');
    }

    public function layerWithoutRulePassesForEverybody(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->wmts('s1.open'));
        $this->seePastAuth($I);
        $this->bearer($I, $this->subToken);
        $I->sendGET($this->wmts('s1.open'));
        $this->seePastAuth($I);
        $this->basic($I, $this->subUserId);
        $I->sendGET($this->wmts('s1.open'));
        $this->seePastAuth($I);
    }

    public function limitRuleRefusesAnonymous(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->wmts('s1.limited'));
        $this->seeRefusedByRule($I);
        $I->sendGET($this->wms('s1.limited'));
        $this->seeRefusedByRule($I);
        // The vector tileset of the layer is the same layer
        $I->sendGET($this->wmts('s1.limited.mvt'));
        $this->seeRefusedByRule($I);
    }

    public function limitRuleRefusesSubUser(ApiTester $I)
    {
        $this->bearer($I, $this->subToken);
        $I->sendGET($this->wmts('s1.limited'));
        $this->seeRefusedByRule($I);
        $this->basic($I, $this->subUserId);
        $I->sendGET($this->wmts('s1.limited'));
        $this->seeRefusedByRule($I);
    }

    public function denyRuleRefusesAnonymousAndSubUser(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->wmts('s1.denied'));
        $this->seeRefusedByRule($I);
        $this->bearer($I, $this->subToken);
        $I->sendGET($this->wmts('s1.denied'));
        $this->seeRefusedByRule($I);
    }

    public function ownerIsNotBoundByRules(ApiTester $I)
    {
        $this->bearer($I, $this->token);
        $I->sendGET($this->wmts('s1.limited'));
        $this->seePastAuth($I);
        $I->sendGET($this->wmts('s1.denied'));
        $this->seePastAuth($I);
        $this->basic($I, $this->userId);
        $I->sendGET($this->wmts('s1.limited'));
        $this->seePastAuth($I);
    }

    public function ruleForASubUserDoesNotBindAnonymous(ApiTester $I)
    {
        $this->bearer($I, $this->subToken);
        $I->sendGET($this->wmts('s1.subonly'));
        $this->seeRefusedByRule($I);
        $this->basic($I, $this->subUserId);
        $I->sendGET($this->wmts('s1.subonly'));
        $this->seeRefusedByRule($I);
        $this->anonymous($I);
        $I->sendGET($this->wmts('s1.subonly'));
        $this->seePastAuth($I);
    }

    public function allowRuleIsNoReasonToRefuse(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->wmts('s1.allowed'));
        $this->seePastAuth($I);
        $this->bearer($I, $this->subToken);
        $I->sendGET($this->wmts('s1.allowed'));
        $this->seePastAuth($I);
    }

    // The merged tileset of a schema shows every layer in it, the ruled ones too.
    public function schemaTilesetIsRefusedWhenItHoldsARuledLayer(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->wmts('s1'));
        $this->seeRefusedByRule($I);
        $this->bearer($I, $this->subToken);
        $I->sendGET($this->wmts('s1'));
        $this->seeRefusedByRule($I);
        $this->bearer($I, $this->token);
        $I->sendGET($this->wmts('s1'));
        $this->seePastAuth($I);
        $this->anonymous($I);
        $I->sendGET($this->wmts('s2'));
        $this->seePastAuth($I);
    }

    public function shouldCleanUpRules(ApiTester $I)
    {
        $this->bearer($I, $this->token);
        $I->sendDELETE('/api/v4/rules/' . implode(',', $this->ruleIds));
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
    }
}
