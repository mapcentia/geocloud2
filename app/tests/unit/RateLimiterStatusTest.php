<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\RateLimiter;
use Codeception\Test\Unit;

/**
 * The budget the rate limiter reports to clients (X-RateLimit-*, Retry-After). The numbers
 * must be exact: a client that waits "reset" seconds after a 429 must then be let through.
 */
class RateLimiterStatusTest extends Unit
{
    public function testFixedWindowCountsDownAndResetsAtTheMinute(): void
    {
        $now = 1_800_000_000 - (1_800_000_000 % 60) + 45; // 45 s into a minute

        $this->assertSame(
            ['limit' => 120, 'remaining' => 119, 'reset' => 15, 'exceeded' => false],
            RateLimiter::fixedStatus(1, $now, 120)
        );
        $this->assertFalse(RateLimiter::fixedStatus(120, $now, 120)['exceeded']);
        $over = RateLimiter::fixedStatus(121, $now, 120);
        $this->assertTrue($over['exceeded']);
        $this->assertSame(0, $over['remaining']);
        $this->assertSame(15, $over['reset']);
    }

    public function testSlidingWindowPrunesCountsAndReports(): void
    {
        $now = 1000;
        // window 10 s covers seconds 991..1000; 990 has left it
        [$counts, $status] = RateLimiter::slidingStatus([990 => 50, 995 => 3, '998' => 2], $now, 10, 10);

        $this->assertSame([995 => 3, 998 => 2, 1000 => 1], $counts);
        $this->assertSame(['limit' => 10, 'remaining' => 4, 'reset' => 5, 'exceeded' => false], $status);
    }

    public function testSlidingWindowRetryAfterIsWhenOneCallFitsAgain(): void
    {
        $now = 1000;
        // 4 + 4 + 3 + this call = 12 with a limit of 10. Dropping second 992 leaves 8 < 10,
        // and 992 leaves the window at 1002.
        [, $status] = RateLimiter::slidingStatus([992 => 4, 996 => 4, 999 => 3], $now, 10, 10);
        $this->assertTrue($status['exceeded']);
        $this->assertSame(0, $status['remaining']);
        $this->assertSame(2, $status['reset']);

        // Further over the limit (14): second 992 leaving is not enough (10 left, no room),
        // 996 must go too, and it leaves the window at 1006.
        [, $status] = RateLimiter::slidingStatus([992 => 4, 996 => 4, 999 => 5], $now, 10, 10);
        $this->assertSame(6, $status['reset']);
    }

    public function testClientThatWaitsRetryAfterIsLetThrough(): void
    {
        $counts = [];
        $now = 5000;
        for ($i = 0; $i < 11; $i++) {
            [$counts, $status] = RateLimiter::slidingStatus($counts, $now, 10, 10);
        }
        $this->assertTrue($status['exceeded']);
        $this->assertSame(10, $status['reset']);

        [, $status] = RateLimiter::slidingStatus($counts, $now + $status['reset'], 10, 10);
        $this->assertFalse($status['exceeded']);
    }

    public function testNoTokenOrNonPositiveLimitIsNotLimited(): void
    {
        $this->assertNull(RateLimiter::consume(null, 120));
        $this->assertNull(RateLimiter::consume('some.jwt.token', 0));
        RateLimiter::consumeForJwt(null, 120); // must not throw
    }
}
