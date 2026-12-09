<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2021 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\inc;

use app\conf\App;
use app\exceptions\GC2Exception;

class RateLimiter
{
    /**
     * Applies rate limiting based on a provided JWT (JSON Web Token) and throws when the
     * budget is spent. See consume() for the parameters; this is consume() for callers that
     * do not report the budget to the client.
     *
     * @throws GC2Exception 429 RATE_LIMIT_EXCEEDED
     */
    public static function consumeForJwt(?string $jwtToken, ?int $maxPerMinute = null, string $bucket = 'api'): void
    {
        $status = self::consume($jwtToken, $maxPerMinute, $bucket);
        if ($status !== null && $status['exceeded']) {
            throw self::exceeded();
        }
    }

    public static function exceeded(): GC2Exception
    {
        return new GC2Exception("Too Many Requests", 429, null, "RATE_LIMIT_EXCEEDED");
    }

    /**
     * Counts one call against the budget of a JWT and reports where the budget stands, so
     * the front controller can tell the client (X-RateLimit-*, Retry-After) before it
     * refuses. Does not throw.
     *
     * Depending on configuration the window is fixed (calendar minute) or sliding. Without
     * a token nothing is counted.
     *
     * @param string|null $jwtToken The JWT identifying the consumer. Null: not limited.
     * @param int|null $maxPerMinute Allowed calls per window. Defaults to the configured value;
     *                               a non-positive value disables the limit.
     * @param string $bucket Counter bucket name. Callers that should not share a counter with
     *                       the default v4 API traffic (e.g. OWS tile/GetMap requests) pass a
     *                       distinct bucket so heavy traffic on one doesn't 429 the other.
     *
     * @return array{limit:int, remaining:int, reset:int, exceeded:bool}|null null when the call
     *         is not limited. "reset" is seconds: until a call is accepted again when exceeded,
     *         otherwise until the budget starts to refill.
     */
    public static function consume(?string $jwtToken, ?int $maxPerMinute = null, string $bucket = 'api'): ?array
    {
        if (!$jwtToken) {
            // No token -> nothing to limit here (v4 endpoints that require token will fail elsewhere if missing)
            return null;
        }

        $limit = $maxPerMinute ?? (App::$param['apiV4']['rateLimitPerMinute'] ?? 1200);
        if ($limit <= 0) {
            // Non-positive -> treat as disabled
            return null;
        }

        $hash = substr(hash('sha256', $jwtToken), 0, 32);
        $now = time();
        $mode = strtolower(App::$param['apiV4']['rateLimitMode'] ?? 'fixed');
        if ($mode === 'sliding') {
            $windowSeconds = (int)(App::$param['apiV4']['rateLimitWindowSeconds'] ?? 60);
            if ($windowSeconds <= 0) {
                $windowSeconds = 60;
            }
            $item = Cache::getItem("ratelimit_v4_sw_{$bucket}_$hash");
            $data = $item->isHit() ? $item->get() : [];
            [$counts, $status] = self::slidingStatus(is_array($data) ? $data : [], $now, $limit, $windowSeconds);
            // Short TTL beyond the window
            $item->set($counts)->expiresAfter($windowSeconds + 10);
            Cache::save($item);
            return $status;
        }

        // Default: fixed window per minute
        $item = Cache::getItem("ratelimit_v4_fw_{$bucket}_{$hash}" . intdiv($now, 60));
        $count = ($item->isHit() ? (int)($item->get() ?? 0) : 0) + 1;
        $item->set($count)->expiresAfter(70); // expire slightly after a minute window
        Cache::save($item);
        return self::fixedStatus($count, $now, $limit);
    }

    /**
     * Budget of a fixed one-minute window after its $count-th call.
     *
     * @return array{limit:int, remaining:int, reset:int, exceeded:bool}
     */
    public static function fixedStatus(int $count, int $now, int $limit): array
    {
        return [
            'limit' => $limit,
            'remaining' => max(0, $limit - $count),
            'reset' => 60 - ($now % 60),
            'exceeded' => $count > $limit,
        ];
    }

    /**
     * Adds one call at $now to a sliding window of per-second counters and reports the budget.
     * Refused calls are counted too, as before.
     *
     * @param array<int|string,int|string> $counts unix second => calls in that second
     * @return array{0: array<int,int>, 1: array{limit:int, remaining:int, reset:int, exceeded:bool}}
     *         the pruned counters to store, and the status
     */
    public static function slidingStatus(array $counts, int $now, int $limit, int $windowSeconds): array
    {
        $cutoff = $now - ($windowSeconds - 1);
        $kept = [];
        foreach ($counts as $sec => $cnt) {
            if ((int)$sec >= $cutoff) {
                $kept[(int)$sec] = (int)$cnt;
            }
        }
        $kept[$now] = ($kept[$now] ?? 0) + 1;
        ksort($kept);
        $sum = array_sum($kept);
        $exceeded = $sum > $limit;

        // A second leaves the window $windowSeconds after it was counted. Not exceeded: the
        // budget starts to refill when the oldest second leaves. Exceeded: wait until enough
        // seconds have left to make room for one call.
        $reset = array_key_first($kept) + $windowSeconds - $now;
        if ($exceeded) {
            $running = $sum;
            foreach ($kept as $sec => $cnt) {
                $running -= $cnt;
                if ($running < $limit) {
                    $reset = $sec + $windowSeconds - $now;
                    break;
                }
            }
        }
        return [$kept, [
            'limit' => $limit,
            'remaining' => max(0, $limit - $sum),
            'reset' => max(1, $reset),
            'exceeded' => $exceeded,
        ]];
    }
}
