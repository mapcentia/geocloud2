<?php

use Codeception\Util\HttpCode;

/**
 * Every grant of /api/v4/oauth must put the user's email and properties in the tokens it
 * issues, and keep them through a refresh. Clients read them from the token (Vidi's editor
 * reads properties).
 *
 * Regression guard — the password grant left out the email, the code grant built its
 * refresh token without either, so the access token of a refresh lost both, and the device
 * grant issued both its tokens without either.
 * Creates only a user, so there is nothing to clean up.
 */
class OauthGrantClaimsApiCest
{
    private string $password = 'A1abcabcabc';
    private string $userId;
    private string $email;

    private static function claims(string $jwt): array
    {
        $payload = explode('.', $jwt)[1];
        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    private function seeUserClaims(ApiTester $I, ?string $jwt, string $what): void
    {
        $I->assertNotEmpty($jwt, "$what is missing");
        $claims = self::claims($jwt);
        $I->assertSame($this->email, $claims['email'] ?? null, "email in $what");
        $I->assertSame(['org' => 'acme'], $claims['properties'] ?? null, "properties in $what");
    }

    private function refresh(ApiTester $I, string $refreshToken): string
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        return json_decode($I->grabResponse(), true)['access_token'];
    }

    private function startSession(ApiTester $I): string
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/session/start', json_encode(['user' => $this->userId, 'password' => $this->password, 'schema' => 'public']));
        $I->seeResponseCodeIs(HttpCode::OK);
        return $I->capturePHPSESSID();
    }

    public function shouldPrepareUserWithProperties(ApiTester $I)
    {
        $ts = time();
        $this->email = "grantclaims$ts@example.com";
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode(['name' => "grantclaims $ts", 'email' => $this->email, 'password' => $this->password]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password, 'database' => $this->userId, 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $token = json_decode($I->grabResponse())->access_token;

        $I->haveHttpHeader('Authorization', 'Bearer ' . $token);
        $I->sendPATCH('/api/v4/users/' . $this->userId, json_encode(['properties' => ['org' => 'acme']]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->deleteHeader('Authorization');
    }

    public function shouldCarryClaimsInPasswordGrantAndItsRefresh(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password, 'database' => $this->userId, 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $token = json_decode($I->grabResponse(), true);
        $this->seeUserClaims($I, $token['access_token'] ?? null, 'the access token');
        $this->seeUserClaims($I, $this->refresh($I, $token['refresh_token']), 'the refreshed access token');
    }

    public function shouldCarryClaimsInCodeGrantAndItsRefresh(ApiTester $I)
    {
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $cookie = $this->startSession($I);

        $I->stopFollowingRedirects();
        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $cookie);
        $I->sendGET('/auth', ['response_type' => 'code', 'client_id' => 'gc2-cli', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']);
        $I->deleteHeader('Cookie');
        // The client either redirects straight away or asks the user to confirm on a page
        // that carries the same address.
        $location = $I->grabHttpHeader('Location') ?: html_entity_decode($I->grabResponse());
        $I->assertSame(1, preg_match('/[?&]code=([^&"\'\s<]+)/', (string)$location, $m), 'the answer should carry a code');

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'authorization_code', 'code' => urldecode($m[1]), 'code_verifier' => $verifier, 'client_id' => 'gc2-cli', 'redirect_uri' => 'http://127.0.0.1:5657/auth/callback']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $token = json_decode($I->grabResponse(), true);
        $this->seeUserClaims($I, $token['access_token'] ?? null, 'the access token');
        $this->seeUserClaims($I, $token['refresh_token'] ?? null, 'the refresh token');
        $this->seeUserClaims($I, $this->refresh($I, $token['refresh_token']), 'the refreshed access token');
    }

    public function shouldCarryClaimsInDeviceGrantAndItsRefresh(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth/device', json_encode(['client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $codes = json_decode($I->grabResponse(), true);

        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $this->startSession($I));
        $I->haveHttpHeader('Content-Type', 'application/x-www-form-urlencoded');
        $I->sendPOST('/device', ['user-code' => $codes['user_code']]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->deleteHeader('Cookie');

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'device_code', 'device_code' => $codes['device_code'], 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $token = json_decode($I->grabResponse(), true);
        $this->seeUserClaims($I, $token['access_token'] ?? null, 'the access token');
        $this->seeUserClaims($I, $token['refresh_token'] ?? null, 'the refresh token');
        $this->seeUserClaims($I, $this->refresh($I, $token['refresh_token']), 'the refreshed access token');
    }
}
