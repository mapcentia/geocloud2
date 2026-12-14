<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Scenario;
use Codeception\Util\HttpCode;
use Firebase\JWT\JWT;

/**
 * The token-exchange grant of /api/v4/oauth (RFC 8693): a token of the external OpenID provider
 * is exchanged for GC2 tokens. Runs against the stub provider of \Helper\OpenIdStub and needs the
 * test openIdConfig block in app/conf/App.php; skips itself without it.
 *
 * Creates a database (owner) and sub-users; they are left in place as the other Cests do.
 */
class OpenIdTokenExchangeApiCest
{
    private const GRANT = 'urn:ietf:params:oauth:grant-type:token-exchange';
    private const ID_TOKEN = 'urn:ietf:params:oauth:token-type:id_token';
    private const ACCESS_TOKEN = 'urn:ietf:params:oauth:token-type:access_token';

    private string $password = 'A1abcabcabc';
    private string $db;
    private string $ownerToken;
    private string $firstRefreshToken;

    private static function claims(string $jwt): array
    {
        $payload = explode('.', $jwt)[1];
        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    private function skipUnlessConfigured(ApiTester $I, Scenario $scenario): void
    {
        if (!$I->haveOpenIdStubConfigured()) {
            $scenario->skip('openIdConfig test block not in app/conf/App.php');
        }
    }

    private function kcUser(array $extra = []): array
    {
        return array_merge([
            'aud' => 'gc2-test',
            'database' => $this->db,
            'preferred_username' => 'kc_user',
            'email' => 'kc@example.com',
        ], $extra);
    }

    /** Posts the exchange grant with a stub-signed token carrying $claims; returns the decoded body. */
    private function exchange(ApiTester $I, array $claims, array $extra = []): ?array
    {
        return $this->exchangeToken($I, $I->openIdToken($claims), $extra);
    }

    private function exchangeToken(ApiTester $I, string $subjectToken, array $extra = []): ?array
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode(array_merge([
            'grant_type' => self::GRANT,
            'subject_token' => $subjectToken,
            'subject_token_type' => self::ID_TOKEN,
            'client_id' => 'gc2-cli',
        ], $extra)));
        return json_decode($I->grabResponse(), true);
    }

    private function seeError(ApiTester $I, ?array $body, string $error): void
    {
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->assertSame($error, $body['error'] ?? null, json_encode($body));
    }

    /** @return string[] screen names of the database's sub-users */
    private function subUsers(ApiTester $I): array
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->ownerToken);
        $I->sendGET('/api/v4/users');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->deleteHeader('Authorization');
        $users = json_decode($I->grabResponse(), true);
        $users = array_is_list($users) ? $users : [$users];
        return array_map(fn(array $u) => $u['name'] ?? $u['userid'] ?? $u['screenname'] ?? '', $users);
    }

    public function shouldPrepareStubAndOwner(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->startOpenIdStub();

        $ts = time();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode(['name' => "kcowner $ts", 'email' => "kcowner$ts@example.com", 'password' => $this->password]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->db = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'password', 'username' => $this->db, 'password' => $this->password, 'database' => $this->db, 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->ownerToken = json_decode($I->grabResponse())->access_token;
    }

    public function shouldCreateSubUserAtFirstLogin(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['gc2_properties' => ['org' => 'acme']]), ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertSame(self::ACCESS_TOKEN, $body['issued_token_type'] ?? null);
        $I->assertNotEmpty($body['refresh_token'] ?? null, 'refresh_token');
        $claims = self::claims($body['access_token']);
        $I->assertSame('kc_user', $claims['uid']);
        $I->assertSame($this->db, $claims['database']);
        $I->assertFalse($claims['superUser']);
        $I->assertSame('kc@example.com', $claims['email']);
        $I->assertSame(['org' => 'acme'], $claims['properties']);
        $this->firstRefreshToken = $body['refresh_token'];

        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->ownerToken);
        $I->sendGET('/api/v4/users/kc_user');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->deleteHeader('Authorization');
    }

    public function shouldFindTheSameSubUserAgain(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['gc2_properties' => ['org' => 'acme']]), ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertSame('kc_user', self::claims($body['access_token'])['uid']);
        $I->assertSame(1, count(array_keys($this->subUsers($I), 'kc_user')));
    }

    public function shouldKeepOneUserForARewrittenName(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $claims = $this->kcUser(['preferred_username' => 'Some.User@Example.com', 'email' => 'Some.User@Example.com']);
        $first = $this->exchange($I, $claims, ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $second = $this->exchange($I, $claims, ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $uid = self::claims($first['access_token'])['uid'];
        $I->assertSame($uid, self::claims($second['access_token'])['uid']);
        $I->assertSame(1, count(array_keys($this->subUsers($I), $uid)));
    }

    public function shouldLeavePropertiesWhenClaimIsAbsent(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(), ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertSame(['org' => 'acme'], self::claims($body['access_token'])['properties']);
    }

    public function shouldReplacePropertiesWhenClaimChanges(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['gc2_properties' => ['org' => 'other']]), ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertSame(['org' => 'other'], self::claims($body['access_token'])['properties']);
    }

    public function shouldTakeTheOnlyDatabaseFromTheClaim(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser());
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertSame($this->db, self::claims($body['access_token'])['database']);
    }

    public function shouldRequireDatabaseWhenClaimNamesSeveral(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['database' => $this->db . ',other']));
        $this->seeError($I, $body, 'invalid_request');
    }

    public function shouldRefuseDatabaseNotInClaim(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['database' => 'other']), ['database' => $this->db]);
        $this->seeError($I, $body, 'invalid_grant');
    }

    public function shouldSignInAsOwner(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['superuser' => $this->db, 'gc2_properties' => ['role' => 'admin']]), ['database' => $this->db, 'superuser' => true]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $claims = self::claims($body['access_token']);
        $I->assertSame($this->db, $claims['uid']);
        $I->assertTrue($claims['superUser']);
        $I->assertSame(['role' => 'admin'], $claims['properties']);
    }

    public function shouldRefuseOwnerWithoutClaim(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(), ['database' => $this->db, 'superuser' => true]);
        $this->seeError($I, $body, 'invalid_grant');
    }

    public function shouldAcceptTokenOfATrustedClient(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->exchange($I, $this->kcUser(['aud' => 'account', 'azp' => 'portal']), ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    public function shouldRefuseTokenOfAnotherClient(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['aud' => 'account', 'azp' => 'other']), ['database' => $this->db]);
        $this->seeError($I, $body, 'invalid_grant');
    }

    public function shouldRefuseExpiredAndForeignTokens(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['exp' => time() - 60]), ['database' => $this->db]);
        $this->seeError($I, $body, 'invalid_grant');

        // Signed with a throwaway key but naming the stub's kid: a signature failure. (An unknown
        // kid would arm the server's JWKS refetch cooldown and is covered by the unit tests.)
        $good = $I->openIdToken($this->kcUser());
        $kid = json_decode(base64_decode(strtr(explode('.', $good)[0], '-_', '+/')), true)['kid'];
        $foreignKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $foreign = JWT::encode(self::claims($good), $foreignKey, 'RS256', $kid);
        $body = $this->exchangeToken($I, $foreign, ['database' => $this->db]);
        $this->seeError($I, $body, 'invalid_grant');
    }

    /** Exchanges $claims twice; both succeed with the same user, which is listed once. Returns the uid. */
    private function seeSameSubUserTwice(ApiTester $I, array $claims): string
    {
        $first = $this->exchange($I, $claims, ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $second = $this->exchange($I, $claims, ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $uid = self::claims($first['access_token'])['uid'];
        $I->assertSame($uid, self::claims($second['access_token'])['uid']);
        $I->assertSame(1, count(array_keys($this->subUsers($I), $uid)));
        return $uid;
    }

    public function shouldAcceptAnApostropheInTheUserName(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $uid = $this->seeSameSubUserTwice($I, $this->kcUser(['preferred_username' => "o'brien@example.com", 'email' => "o'brien@example.com"]));
        $I->assertSame("o'brien@example.com", $uid);
    }

    public function shouldAcceptAQuotedLocalPartInTheUserName(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        // A quoted local part may hold an escaped double quote and is a valid e-mail address; the
        // sub-user's screen name keeps an e-mail-shaped name as it is.
        $name = '"o\\"neil"@example.com';
        $uid = $this->seeSameSubUserTwice($I, $this->kcUser(['preferred_username' => $name, 'email' => $name]));
        $I->assertSame($name, $uid);
    }

    public function shouldRefuseAMalformedEmailClaim(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['preferred_username' => 'kc_bad_email', 'email' => 'kc.bad.example.com']), ['database' => $this->db]);
        $this->seeError($I, $body, 'invalid_grant');
        $I->assertStringContainsString('not a valid e-mail address', $body['error_description'] ?? '');
        $I->assertArrayNotHasKey('access_token', $body);
    }

    public function shouldNeverResolveASubUserToTheOwnerByName(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        // The provider user is named as the database, but the token has no superuser claim.
        $body = $this->exchange($I, $this->kcUser(['preferred_username' => $this->db, 'email' => 'kc_named_db@example.com']), ['database' => $this->db]);
        $this->seeError($I, $body, 'invalid_grant');
        $I->assertArrayNotHasKey('access_token', $body);
        $I->assertNotContains($this->db, $this->subUsers($I));
    }

    public function shouldRefuseADatabaseNameThatIsNotOne(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        foreach (['kc.db', 'kc/db', 'kc db', "kc\n"] as $database) {
            $body = $this->exchange($I, $this->kcUser(['database' => '*']), ['database' => $database]);
            $this->seeError($I, $body, 'invalid_request');
            $I->assertArrayNotHasKey('access_token', $body);
        }
    }

    public function shouldAcceptAnyDatabaseWhenTheClaimIsAny(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $body = $this->exchange($I, $this->kcUser(['database' => '*']), ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $claims = self::claims($body['access_token']);
        $I->assertSame('kc_user', $claims['uid']);
        $I->assertSame($this->db, $claims['database']);
    }

    public function shouldRefreshKeepingClaims(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'refresh_token', 'refresh_token' => $this->firstRefreshToken, 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $claims = self::claims(json_decode($I->grabResponse(), true)['access_token']);
        $I->assertSame('kc@example.com', $claims['email'] ?? null);
        $I->assertSame(['org' => 'acme'], $claims['properties'] ?? null);
    }

    public function shouldNotStartASession(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $this->exchange($I, $this->kcUser(), ['database' => $this->db]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $cookies = $I->grabHttpHeader('Set-Cookie', false) ?? [];
        foreach ((array)$cookies as $cookie) {
            $I->assertStringNotContainsString('PHPSESSID', (string)$cookie);
        }
    }

    public function shouldCleanUp(ApiTester $I, Scenario $scenario): void
    {
        $this->skipUnlessConfigured($I, $scenario);
        $I->stopOpenIdStub();
    }
}
