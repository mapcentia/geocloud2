<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Scenario;
use Codeception\Util\HttpCode;

/**
 * Sign-in through the external OpenID provider on GC2's own sign-in page (/openid/start,
 * /openid/callback, /openid/choose), ending in GC2's ordinary code flow. Runs against the stub
 * provider of \Helper\OpenIdStub and needs the test openIdConfig block in app/conf/App.php; skips
 * itself without it. Redirects are not followed, so every hop is checked.
 *
 * Creates a database (owner) and a sub-user; they are left in place as the other Cests do.
 */
class OpenIdBrokerApiCest
{
    private const CLIENT = 'gc2-cli';
    private const CLIENT_REDIRECT = 'http://127.0.0.1:5657/auth/callback';

    private string $password = 'A1abcabcabc';
    private string $db;
    private string $verifier;
    private ?array $happyState = null;
    private ?string $chooseToken = null;

    private static function claims(string $jwt): array
    {
        $payload = explode('.', $jwt)[1];
        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    private static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function skipUnlessConfigured(ApiTester $I, Scenario $scenario): void
    {
        if (!$I->haveOpenIdStubConfigured()) {
            $scenario->skip('openIdConfig test block not in app/conf/App.php');
        }
    }

    private function brokerUser(array $extra = []): array
    {
        return array_merge([
            'aud' => 'gc2-test',
            'database' => $this->db,
            'preferred_username' => 'broker_user',
            'email' => 'broker@example.com',
        ], $extra);
    }

    /** The query a client's /auth carries, as the sign-in page hands it to /openid/start. */
    private function authQuery(bool $withParentDb = true): array
    {
        $query = [
            'client_id' => self::CLIENT,
            'response_type' => 'code',
            'code_challenge' => self::challenge($this->verifier),
            'code_challenge_method' => 'S256',
            'action' => 'signin',
        ];
        if ($withParentDb) {
            $query['parentdb'] = $this->db;
        }
        return $query;
    }

    /** GET /openid/start; returns the query of the redirect to the provider. */
    private function start(ApiTester $I, array $query): array
    {
        $I->stopFollowingRedirects();
        $I->sendGET('/openid/start', $query);
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $location = (string)$I->grabHttpHeader('Location');
        $I->assertStringStartsWith('http://127.0.0.1:8099/authorize?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $params);
        return $params;
    }

    /** Provider answers with an ID token carrying $claims (nonce from $params unless given). */
    private function callback(ApiTester $I, array $params, array $claims): void
    {
        $I->setStubIdToken($I->openIdToken($claims + ['nonce' => $params['nonce']]));
        $I->stopFollowingRedirects();
        $I->sendGET('/openid/callback', ['code' => 'x', 'state' => $params['state']]);
    }

    /** Follows the callback's redirect to /auth and exchanges the code; returns the access token's claims. */
    private function tokenFromAuth(ApiTester $I, string $authLocation): array
    {
        $I->assertStringStartsWith('/auth?', $authLocation);
        $I->stopFollowingRedirects();
        $I->sendGET($authLocation);
        $location = $I->grabHttpHeader('Location') ?: html_entity_decode($I->grabResponse());
        $I->assertSame(1, preg_match('/[?&]code=([^&"\'\s<]+)/', (string)$location, $m), 'the answer should carry a code');

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'authorization_code', 'code' => urldecode($m[1]), 'code_verifier' => $this->verifier, 'client_id' => self::CLIENT, 'redirect_uri' => self::CLIENT_REDIRECT]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        return self::claims(json_decode($I->grabResponse(), true)['access_token']);
    }

    /** /auth in the current browser session shows the sign-in page, i.e. nobody is signed in. */
    private function seeNotSignedIn(ApiTester $I): void
    {
        $I->stopFollowingRedirects();
        $I->sendGET('/auth', ['client_id' => self::CLIENT, 'response_type' => 'code']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains("hx-post='/signin'");
        $I->dontSeeResponseContains('code=');
        $I->dontSeeHttpHeader('Location');
    }

    /** /auth in the current browser session answers with a code, i.e. somebody is signed in. */
    private function seeSignedIn(ApiTester $I): void
    {
        $I->stopFollowingRedirects();
        $I->sendGET('/auth', ['client_id' => self::CLIENT, 'response_type' => 'code']);
        $location = $I->grabHttpHeader('Location') ?: html_entity_decode($I->grabResponse());
        $I->assertSame(1, preg_match('/[?&]code=/', (string)$location), 'the session should still be signed in');
    }

    /** A session signed in with the password, as the other sign-in paths make it. */
    private function passwordSession(ApiTester $I): void
    {
        $I->resetCookies();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/session/start', json_encode(['user' => $this->db, 'password' => $this->password, 'schema' => 'public']));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->seeSignedIn($I);
    }

    /** Runs start + callback without parentdb up to the choice page. */
    private function pendingChoice(ApiTester $I, array $claims): void
    {
        $I->resetCookies();
        $params = $this->start($I, $this->authQuery(false));
        $this->callback($I, $params, $claims);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('action="/openid/choose"');
        $I->assertSame(1, preg_match('/name="choose_token" value="([0-9a-f]+)"/', $I->grabResponse(), $m), 'the page carries the form token');
        $this->chooseToken = $m[1];
    }

    /** Posts a choice with the token of the choice page, or $token (false: none). */
    private function choose(ApiTester $I, string $database, string $owner, string|false|null $token = null): void
    {
        $body = ['database' => $database, 'owner' => $owner];
        $token = $token ?? $this->chooseToken;
        if ($token !== false && $token !== null) {
            $body['choose_token'] = $token;
        }
        $I->stopFollowingRedirects();
        $I->haveHttpHeader('Content-Type', 'application/x-www-form-urlencoded');
        $I->sendPOST('/openid/choose', $body);
    }

    public function shouldPrepareStubAndOwner(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->startOpenIdStub();
        $this->verifier = bin2hex(random_bytes(32));

        $ts = time();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode(['name' => "brokerowner $ts", 'email' => "brokerowner$ts@example.com", 'password' => $this->password]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->db = json_decode($I->grabResponse())->data->screenname;
    }

    public function shouldShowProviderButtonInsteadOfPasswordForm(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->haveHttpHeader('Content-Type', 'application/x-www-form-urlencoded');
        $I->sendPOST('/signin', ['action' => 'device', 'social_signup' => 'true']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('/openid/start?');
        $I->seeResponseContains('action=device');
        $I->seeResponseContains('Continue with Test IdP');
        $I->dontSeeResponseContains('type="password"');
        $I->dontSeeResponseContains('/github/start');

        // A label posted by the browser does not replace the server's.
        $I->sendPOST('/signin', ['action' => 'signin', 'openid_label' => '<b>evil</b>']);
        $I->seeResponseContains('Continue with Test IdP');
        $I->dontSeeResponseContains('evil');
    }

    public function shouldSendTheBrowserToTheProvider(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $params = $this->start($I, $this->authQuery());
        $I->assertSame('gc2-test', $params['client_id'] ?? null);
        $I->assertSame('code', $params['response_type'] ?? null);
        $I->assertSame('openid', $params['scope'] ?? null);
        $I->assertNotEmpty($params['state'] ?? null, 'state');
        $I->assertNotEmpty($params['nonce'] ?? null, 'nonce');
        $I->assertNotEmpty($params['code_challenge'] ?? null, 'code_challenge');
        $I->assertSame('S256', $params['code_challenge_method'] ?? null);
        $I->assertStringEndsWith('/openid/callback', $params['redirect_uri'] ?? '');
        $I->assertStringStartsWith('http', $params['redirect_uri'] ?? '');
        // The client's own PKCE challenge stays with GC2; the provider gets GC2's.
        $I->assertNotSame(self::challenge($this->verifier), $params['code_challenge']);
        $I->assertArrayNotHasKey('code_verifier', $params);

        // Every start makes new values.
        $again = $this->start($I, $this->authQuery());
        $I->assertNotSame($params['state'], $again['state']);
        $I->assertNotSame($params['nonce'], $again['nonce']);
        $I->assertNotSame($params['code_challenge'], $again['code_challenge']);
    }

    public function shouldRefuseUnregisteredRedirectUri(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->stopFollowingRedirects();
        $I->sendGET('/openid/start', ['client_id' => self::CLIENT, 'response_type' => 'code', 'parentdb' => $this->db, 'redirect_uri' => 'https://evil.example/']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('redirect_uri is not allowed');
        $I->dontSeeHttpHeader('Location');
    }

    public function shouldSignInAndReturnToAuth(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        $query = $this->authQuery();
        $params = $this->start($I, $query);
        $this->callback($I, $params, $this->brokerUser());
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $location = (string)$I->grabHttpHeader('Location');
        $I->assertStringStartsWith('/auth?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $returned);
        $I->assertSame($query, $returned, 'the original query comes back');

        // GC2 is a confidential client using PKCE at the provider's token endpoint.
        $sent = $I->grabStubTokenRequest();
        $I->assertSame('authorization_code', $sent['grant_type'] ?? null);
        $I->assertSame('gc2-test', $sent['client_id'] ?? null);
        $I->assertNotEmpty($sent['client_secret'] ?? null, 'client_secret');
        $I->assertSame('x', $sent['code'] ?? null);
        $I->assertSame($params['redirect_uri'], $sent['redirect_uri'] ?? null);
        $I->assertSame($params['code_challenge'], self::challenge((string)($sent['code_verifier'] ?? '')), 'code_verifier matches the challenge');

        $claims = $this->tokenFromAuth($I, $location);
        $I->assertSame('broker_user', $claims['uid']);
        $I->assertSame($this->db, $claims['database']);
        $I->assertFalse($claims['superUser']);
        $I->assertSame('broker@example.com', $claims['email']);
        $this->happyState = $params;
    }

    public function shouldReturnToDeviceForTheDeviceFlow(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        // As the device page's sign-in link: no client query, and the claim names one database.
        $params = $this->start($I, ['client_id' => '', 'action' => 'device']);
        $this->callback($I, $params, $this->brokerUser());
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $I->seeHttpHeader('Location', '/device');
        $I->sendGET('/device');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains("hx-post='/device'");
    }

    public function shouldRefuseWrongNonce(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        // Signed in as broker_user first: a failed provider login must not leave that session in place.
        $params = $this->start($I, $this->authQuery());
        $this->callback($I, $params, $this->brokerUser());
        $I->seeResponseCodeIs(HttpCode::FOUND);

        $params = $this->start($I, $this->authQuery());
        $this->callback($I, $params, $this->brokerUser(['nonce' => 'not-the-nonce']));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->dontSeeHttpHeader('Location');
        $I->seeResponseContains('Nonce mismatch');
        $this->seeNotSignedIn($I);
    }

    public function shouldRefuseReplayedState(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        $params = $this->start($I, $this->authQuery());
        $this->callback($I, $params, $this->brokerUser());
        $I->seeResponseCodeIs(HttpCode::FOUND);
        // The same answer again, in the same browser session and in a fresh one. In the same session it
        // is refused and changes nothing: the session stays the one of the completed sign-in.
        $this->callback($I, $params, $this->brokerUser());
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('Invalid OAuth state');
        $I->dontSeeHttpHeader('Location');

        $I->resetCookies();
        $this->callback($I, $this->happyState ?? $params, $this->brokerUser());
        $I->seeResponseContains('Invalid OAuth state');
        $this->seeNotSignedIn($I);
    }

    public function shouldOfferChoiceForSeveralDatabases(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->pendingChoice($I, $this->brokerUser(['database' => "$this->db,other", 'superuser' => $this->db]));
        $page = $I->grabResponse();
        $I->assertSame(2, substr_count($page, 'name="database" value="' . $this->db . '"'), 'the database as user and as owner');
        $I->assertSame(1, substr_count($page, 'name="database" value="other"'));
        $I->assertSame(1, substr_count($page, 'name="owner" value="1"'));
        $I->seeResponseContains('as owner');
        $this->seeNotSignedIn($I);
    }

    public function shouldSignInWithTheChosenDatabase(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->pendingChoice($I, $this->brokerUser(['database' => "$this->db,other", 'superuser' => $this->db]));
        $this->choose($I, $this->db, '0');
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $claims = $this->tokenFromAuth($I, (string)$I->grabHttpHeader('Location'));
        $I->assertSame('broker_user', $claims['uid']);
        $I->assertSame($this->db, $claims['database']);
        $I->assertFalse($claims['superUser']);

        // The pending choice is used up.
        $this->choose($I, $this->db, '1');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('No sign-in is waiting for a choice');
    }

    public function shouldSignInAsOwnerWhenChosen(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->pendingChoice($I, $this->brokerUser(['database' => "$this->db,other", 'superuser' => $this->db]));
        $this->choose($I, $this->db, '1');
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $claims = $this->tokenFromAuth($I, (string)$I->grabHttpHeader('Location'));
        $I->assertSame($this->db, $claims['uid']);
        $I->assertSame($this->db, $claims['database']);
        $I->assertTrue($claims['superUser']);
    }

    public function shouldRefuseChoiceTheClaimsDoNotAllow(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->pendingChoice($I, $this->brokerUser(['database' => "$this->db,other"]));
        $this->choose($I, 'other2', '0');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->dontSeeHttpHeader('Location');
        $I->seeResponseContains('does not allow');
        $this->seeNotSignedIn($I);
        // The refused attempt used the pending claims up: an allowed choice now needs a new sign-in.
        $this->choose($I, $this->db, '0');
        $I->dontSeeHttpHeader('Location');
        $I->seeResponseContains('No sign-in is waiting for a choice');

        // Owner without the superuser claim is refused too.
        $this->pendingChoice($I, $this->brokerUser(['database' => "$this->db,other"]));
        $this->choose($I, $this->db, '1');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->dontSeeHttpHeader('Location');
        $I->seeResponseContains('does not allow');
        $this->seeNotSignedIn($I);
    }

    public function shouldRefuseChoiceWithoutTheFormToken(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        foreach ([false, str_repeat('0', 64)] as $token) {
            $this->pendingChoice($I, $this->brokerUser(['database' => "$this->db,other"]));
            $this->choose($I, $this->db, '0', $token);
            $I->seeResponseCodeIs(HttpCode::OK);
            $I->dontSeeHttpHeader('Location');
            $I->seeResponseContains('did not come from the sign-in page');
            $this->seeNotSignedIn($I);
            // The pending sign-in is abandoned: the page's own token no longer helps.
            $this->choose($I, $this->db, '0');
            $I->dontSeeHttpHeader('Location');
            $I->seeResponseContains('No sign-in is waiting for a choice');
        }
    }

    public function shouldRenewTheSessionIdAtSignIn(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        $params = $this->start($I, $this->authQuery());
        $before = $I->capturePHPSESSID();
        $I->assertNotEmpty($before, 'start sets a session cookie');
        $this->callback($I, $params, $this->brokerUser());
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $after = $I->capturePHPSESSID();
        $I->assertNotEmpty($after);
        $I->assertNotSame($before, $after, 'the signed-in session has a new id');
        $this->seeSignedIn($I);

        // The id from before the sign-in is not signed in.
        $I->resetCookies();
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $before);
        $this->seeNotSignedIn($I);
        $I->deleteHeader('Cookie');
    }

    public function shouldRefuseChoiceWithoutPendingLogin(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        $this->choose($I, $this->db, '1');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->dontSeeHttpHeader('Location');
        $I->seeResponseContains('No sign-in is waiting for a choice');
        $this->seeNotSignedIn($I);
    }

    public function shouldNotSignOutOnACallbackWithoutAnAttempt(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->passwordSession($I);
        $I->stopFollowingRedirects();
        $I->sendGET('/openid/callback', ['code' => 'x', 'state' => 'bogus']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('Invalid OAuth state');
        $I->dontSeeHttpHeader('Location');
        $this->seeSignedIn($I);
    }

    public function shouldNotSignOutOnAChoiceWithoutAPendingLogin(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->passwordSession($I);
        $this->choose($I, $this->db, '1');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('No sign-in is waiting for a choice');
        $I->dontSeeHttpHeader('Location');
        $this->seeSignedIn($I);
    }

    public function shouldAskForDatabaseWhenClaimIsAny(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->pendingChoice($I, $this->brokerUser(['database' => '*']));
        $I->seeResponseContains('type="text" name="database"');
        $I->dontSeeResponseContains('name="owner"');
        $this->choose($I, $this->db, '0');
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $claims = $this->tokenFromAuth($I, (string)$I->grabHttpHeader('Location'));
        $I->assertSame('broker_user', $claims['uid']);
        $I->assertSame($this->db, $claims['database']);

        // A typed name that is not a database name is refused before it reaches the database.
        $this->pendingChoice($I, $this->brokerUser(['database' => '*']));
        $this->choose($I, "x'; select 1", '0');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains('not a valid database name');
        $this->seeNotSignedIn($I);
    }

    public function shouldRefuseParentDbNotInClaim(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        $params = $this->start($I, $this->authQuery());
        $this->callback($I, $params, $this->brokerUser(['database' => 'other']));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->dontSeeHttpHeader('Location');
        $I->seeResponseContains('does not allow');
        $this->seeNotSignedIn($I);
    }

    public function shouldCleanUp(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->stopOpenIdStub();
    }
}
