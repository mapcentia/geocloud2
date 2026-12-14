<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Scenario;
use Codeception\Util\HttpCode;

/**
 * Sign-out of a session that was signed in through the external OpenID provider: /signout ends the GC2
 * session and sends the browser to the provider's end_session_endpoint, which returns it to
 * /signout/done, which sends it on to the client. Runs against the stub provider of \Helper\OpenIdStub
 * and needs the test openIdConfig block in app/conf/App.php; skips itself without it. Redirects are not
 * followed, so every hop is checked.
 *
 * Creates a database (owner) and a sub-user; they are left in place as the other Cests do.
 */
class OpenIdSignoutApiCest
{
    private const CLIENT = 'gc2-cli';
    /** Registered on gc2-cli in every database. */
    private const CLIENT_REDIRECT = 'http://127.0.0.1:5657/auth/callback';
    private const PROVIDER_LOGOUT = 'http://127.0.0.1:8099/logout';

    private string $password = 'A1abcabcabc';
    private string $db;
    private ?string $state = null;
    private ?string $newCookie = null;

    private function skipUnlessConfigured(ApiTester $I, Scenario $scenario): void
    {
        if (!$I->haveOpenIdStubConfigured()) {
            $scenario->skip('openIdConfig test block not in app/conf/App.php');
        }
    }

    /** Signs in through the provider in a fresh browser session; returns the provider's ID token. */
    private function providerSession(ApiTester $I): string
    {
        $I->resetCookies();
        $I->stopFollowingRedirects();
        $I->sendGET('/openid/start', [
            'client_id' => self::CLIENT, 'response_type' => 'code', 'action' => 'signin', 'parentdb' => $this->db,
            'code_challenge' => 'x', 'code_challenge_method' => 'S256',
        ]);
        $I->seeResponseCodeIs(HttpCode::FOUND);
        parse_str((string)parse_url((string)$I->grabHttpHeader('Location'), PHP_URL_QUERY), $params);
        $idToken = $I->openIdToken([
            'aud' => 'gc2-test', 'database' => $this->db, 'preferred_username' => 'signout_user',
            'email' => 'signout@example.com', 'nonce' => $params['nonce'],
        ]);
        $I->setStubIdToken($idToken);
        $I->sendGET('/openid/callback', ['code' => 'x', 'state' => $params['state']]);
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $I->assertStringStartsWith('/auth?', (string)$I->grabHttpHeader('Location'));
        $this->seeSignedIn($I);
        return $idToken;
    }

    /** GET /signout; returns the query of the redirect to the provider's logout endpoint. */
    private function signOutAtProvider(ApiTester $I, string $redirectUri): array
    {
        $I->stopFollowingRedirects();
        $I->sendGET('/signout', ['redirect_uri' => $redirectUri]);
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $location = (string)$I->grabHttpHeader('Location');
        $I->assertStringStartsWith(self::PROVIDER_LOGOUT . '?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $params);
        return $params;
    }

    private function done(ApiTester $I, string $state): void
    {
        $I->stopFollowingRedirects();
        $I->sendGET('/signout/done', ['state' => $state]);
        $I->seeResponseCodeIs(HttpCode::FOUND);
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
        $I->assertSame(1, preg_match('/[?&]code=/', (string)$location), 'the session should be signed in');
    }

    /** Continues in a browser that holds only the given session cookie. */
    private function withCookie(ApiTester $I, string $cookie): void
    {
        $I->resetCookies();
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $cookie);
    }

    public function shouldPrepareStubAndOwner(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->startOpenIdStub();
        $ts = time();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode(['name' => "signoutowner $ts", 'email' => "signoutowner$ts@example.com", 'password' => $this->password]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->db = json_decode($I->grabResponse())->data->screenname;
        $I->deleteHeader('Content-Type');
    }

    public function shouldSignOutAtTheProvider(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $idToken = $this->providerSession($I);
        $oldCookie = $I->capturePHPSESSID();

        $params = $this->signOutAtProvider($I, self::CLIENT_REDIRECT);
        $I->assertSame($idToken, $params['id_token_hint'] ?? null);
        $I->assertStringStartsWith('http', $params['post_logout_redirect_uri'] ?? '');
        $I->assertStringEndsWith('/signout/done', $params['post_logout_redirect_uri'] ?? '');
        $I->assertNotEmpty($params['state'] ?? null, 'state');
        $I->assertArrayNotHasKey('redirect_uri', $params, 'the client address stays with GC2');
        $this->state = $params['state'];
        $this->newCookie = $I->capturePHPSESSID();
        $I->assertNotSame($oldCookie, $this->newCookie, 'the session after sign-out is a new one');

        // The old cookie no longer signs anybody in.
        $this->withCookie($I, $oldCookie);
        $this->seeNotSignedIn($I);
        $I->deleteHeader('Cookie');
    }

    public function shouldReturnToTheClientAfterwards(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->withCookie($I, (string)$this->newCookie);
        $this->done($I, (string)$this->state);
        $I->seeHttpHeader('Location', self::CLIENT_REDIRECT);

        // Single use.
        $this->done($I, (string)$this->state);
        $I->seeHttpHeader('Location', '/');
        $this->seeNotSignedIn($I);
        $I->deleteHeader('Cookie');
    }

    public function shouldFallBackToRootOnWrongState(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->providerSession($I);
        $params = $this->signOutAtProvider($I, self::CLIENT_REDIRECT);
        $this->done($I, 'nope');
        $I->seeHttpHeader('Location', '/');
        // The wrong state used the sign-out up: the right one no longer sends the browser on.
        $this->done($I, $params['state']);
        $I->seeHttpHeader('Location', '/');

        // Without any sign-out in the session.
        $I->resetCookies();
        $this->done($I, 'nope');
        $I->seeHttpHeader('Location', '/');
    }

    public function shouldFallBackToRootForUnregisteredRedirect(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->providerSession($I);
        $params = $this->signOutAtProvider($I, 'https://evil.example/');
        $I->assertStringEndsWith('/signout/done', $params['post_logout_redirect_uri'] ?? '');
        $this->done($I, $params['state']);
        $I->seeHttpHeader('Location', '/');
    }

    public function shouldSignOutLocallyForAPasswordSession(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->resetCookies();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/session/start', json_encode(['user' => $this->db, 'password' => $this->password, 'schema' => 'public']));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->deleteHeader('Content-Type');
        $this->seeSignedIn($I);

        $I->stopFollowingRedirects();
        $I->sendGET('/signout', ['redirect_uri' => self::CLIENT_REDIRECT]);
        $I->seeResponseCodeIs(HttpCode::FOUND);
        $I->seeHttpHeader('Location', self::CLIENT_REDIRECT);
        $this->seeNotSignedIn($I);
    }

    public function shouldCleanUp(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->stopOpenIdStub();
    }
}
