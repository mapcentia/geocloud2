<?php

use Codeception\Util\HttpCode;

/**
 * Rate limit headers on /api/v4 (public/index.php, app/inc/RateLimiter.php). A call with a
 * token reports its budget; a call without one is not counted and reports nothing. The 429
 * itself depends on the configured limit and is covered by RateLimiterStatusTest.
 * Creates only a user, so there is nothing to clean up.
 */
class RateLimitHeadersV4ApiCest
{
    private $password = 'A1abcabcabc';
    private $token;

    public function shouldPrepareUser(ApiTester $I)
    {
        $ts = time();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode(['name' => "ratelimit $ts", 'email' => "ratelimit$ts@example.com", 'password' => $this->password]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $uid = json_decode($I->grabResponse())->data->screenname;
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'password', 'username' => $uid, 'password' => $this->password, 'database' => $uid, 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;
    }

    public function shouldReportBudgetOnCallsWithToken(ApiTester $I)
    {
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendGET('/api/v4/schemas');
        $I->seeResponseCodeIs(HttpCode::OK);
        $limit = $I->grabHttpHeader('X-RateLimit-Limit');
        $first = $I->grabHttpHeader('X-RateLimit-Remaining');
        $I->assertMatchesRegularExpression('/^\d+$/', (string)$limit);
        $I->assertMatchesRegularExpression('/^\d+$/', (string)$first);
        $I->assertMatchesRegularExpression('/^\d+$/', (string)$I->grabHttpHeader('X-RateLimit-Reset'));
        $I->assertLessThan((int)$limit, (int)$first);
        $I->dontSeeHttpHeader('Retry-After');

        $I->sendGET('/api/v4/schemas');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertLessThan((int)$first, (int)$I->grabHttpHeader('X-RateLimit-Remaining'));
    }

    public function shouldExposeTheHeadersToBrowsers(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendGET('/api/v4/schemas');
        $exposed = (string)$I->grabHttpHeader('Access-Control-Expose-Headers');
        foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $header) {
            $I->assertStringContainsString($header, $exposed);
        }
    }

    public function shouldNotReportBudgetWithoutToken(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->sendGET('/api/v4/schemas');
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->dontSeeHttpHeader('X-RateLimit-Limit');
    }
}
