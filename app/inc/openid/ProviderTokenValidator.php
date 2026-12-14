<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\inc\openid;

use app\exceptions\GC2Exception;
use app\inc\Cache;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\ClientInterface;
use stdClass;
use Throwable;

/**
 * Validates ID/access tokens issued by the external OpenID provider: signature (JWKS),
 * issuer, expiry (with 60 s clock tolerance), client (azp, else aud) and optionally nonce. Metadata and
 * JWKS are cached for an hour.
 */
final class ProviderTokenValidator
{
    private const TTL = 3600;
    private const REFETCH_COOLDOWN = 60;
    /** Seconds of clock difference to the provider tolerated on exp, nbf and iat. */
    private const LEEWAY = 60;

    public function __construct(private readonly ProviderConfig $config, private readonly ClientInterface $http)
    {
    }

    /** @throws GC2Exception PROVIDER_UNAVAILABLE */
    public function metadata(): array
    {
        $key = 'openid_meta_' . md5($this->config->metaDataUri);
        $meta = $this->cached($key, fn() => $this->fetchJson($this->config->metaDataUri));
        if (empty($meta['issuer']) || empty($meta['jwks_uri'])) {
            Cache::deleteItem($key);
            throw new GC2Exception('The OpenID provider metadata is incomplete', 502, null, 'PROVIDER_UNAVAILABLE');
        }
        return $meta;
    }

    /**
     * @param string[] $allowedClients client ids accepted: the azp when the token has one, else the aud
     * @throws GC2Exception INVALID_PROVIDER_TOKEN, PROVIDER_UNAVAILABLE
     */
    public function validate(string $jwt, array $allowedClients, ?string $nonce = null): stdClass
    {
        $meta = $this->metadata();
        $jwksKey = 'openid_jwks_' . md5($this->config->metaDataUri);
        $jwksUri = $meta['jwks_uri'];

        $refetchKey = 'openid_jwks_refetch_' . md5($this->config->metaDataUri);
        $kid = self::kidOf($jwt);
        $key = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $key = self::keyFor($this->keySet($jwksKey, $jwksUri), $kid);
            if ($key !== null) {
                break;
            }
            // Unknown key id: the provider may have rotated keys. Refetch once, but not more
            // than once per cooldown, so random kids cannot make every request hit the provider.
            if ($attempt === 0) {
                $marker = Cache::getItem($refetchKey);
                if ($marker !== null && $marker->isHit()) {
                    break;
                }
                $marker?->set(true)->expiresAfter(self::REFETCH_COOLDOWN);
                if ($marker !== null) {
                    Cache::save($marker);
                }
                Cache::deleteItem($jwksKey);
            }
        }
        if ($key === null) {
            throw self::invalid('Unknown signing key');
        }
        // Tolerates a provider clock a little ahead of or behind GC2's. JWT::$leeway is shared with
        // GC2's own token decoding, so it is put back whatever happens.
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;
        try {
            $claims = JWT::decode($jwt, $key);
        } catch (Throwable $e) {
            throw self::invalid($e->getMessage(), $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }
        // php-jwt only checks exp when present; a token without it would never expire.
        if (!isset($claims->exp) || !(is_int($claims->exp) || is_float($claims->exp))) {
            throw self::invalid('Token has no expiry');
        }

        if (($claims->iss ?? null) !== $meta['issuer']) {
            throw self::invalid('Wrong issuer');
        }
        self::checkClient($claims, $allowedClients);
        if ($nonce !== null && ($claims->nonce ?? null) !== $nonce) {
            throw self::invalid('Nonce mismatch');
        }
        return $claims;
    }

    /**
     * The token must be issued to a listed client: when it names its authorized party (azp), that
     * client must be listed; only a token without azp is judged by its audience (aud).
     */
    private static function checkClient(stdClass $claims, array $allowedClients): void
    {
        if (isset($claims->azp)) {
            if (!is_string($claims->azp) || !in_array($claims->azp, $allowedClients, true)) {
                throw self::invalid('Token was not issued for a trusted client');
            }
            return;
        }
        $aud = $claims->aud ?? [];
        $aud = is_string($aud) ? [$aud] : $aud;
        if (!is_array($aud)) {
            throw self::invalid('Token has an unreadable audience');
        }
        foreach ($aud as $entry) {
            if (!is_string($entry)) {
                throw self::invalid('Token has an unreadable audience');
            }
        }
        if (!array_intersect($aud, $allowedClients)) {
            throw self::invalid('Token was not issued for a trusted client');
        }
    }

    /**
     * The provider's key set (cached). A set without a usable "keys" list is a provider fault: it is
     * not kept in the cache, so the next request fetches it again.
     * @throws GC2Exception PROVIDER_UNAVAILABLE
     */
    private function keySet(string $cacheKey, string $uri): array
    {
        $jwks = $this->cached($cacheKey, fn() => $this->fetchJson($uri));
        if (!isset($jwks['keys']) || !is_array($jwks['keys']) || $jwks['keys'] === []) {
            Cache::deleteItem($cacheKey);
            throw new GC2Exception('The OpenID provider published no signing keys', 502, null, 'PROVIDER_UNAVAILABLE');
        }
        return $jwks;
    }

    /**
     * The key of the set whose kid is the token's, or null when the set has none. Only that entry is
     * parsed, so an entry php-jwt cannot read (another curve, an encryption key) does not matter. The
     * algorithm comes from the key (RS256 when it names none), never from the token alone.
     * @throws GC2Exception INVALID_PROVIDER_TOKEN when the matching entry cannot be used
     */
    private static function keyFor(array $jwks, string $kid): ?Key
    {
        $error = null;
        foreach ($jwks['keys'] as $entry) {
            if (!is_array($entry) || ($entry['kid'] ?? null) !== $kid) {
                continue;
            }
            try {
                $key = JWK::parseKey($entry, 'RS256');
            } catch (Throwable $e) {
                $error = $e;
                continue;
            }
            if ($key !== null) {
                return $key;
            }
        }
        if ($error !== null) {
            throw self::invalid('The signing key cannot be used: ' . $error->getMessage(), $error);
        }
        return null;
    }

    /** The kid from the JWT header; the token must be three segments with a readable header and a kid. */
    private static function kidOf(string $jwt): string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw self::invalid('Malformed token');
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $header = $json === false ? null : json_decode($json, true);
        if (!is_array($header)) {
            throw self::invalid('Unreadable token header');
        }
        if (!isset($header['kid']) || !is_string($header['kid']) || $header['kid'] === '') {
            throw self::invalid('Token has no key id');
        }
        return $header['kid'];
    }

    private static function invalid(string $message, ?Throwable $previous = null): GC2Exception
    {
        return new GC2Exception('Invalid provider token: ' . $message, 400, $previous, 'INVALID_PROVIDER_TOKEN');
    }

    private function cached(string $key, callable $fetch): array
    {
        $item = Cache::getItem($key);
        if ($item !== null && $item->isHit()) {
            $value = $item->get();
            if (is_array($value)) {
                return $value;
            }
        }
        $value = $fetch();
        if ($item !== null) {
            $item->set($value)->expiresAfter(self::TTL);
            Cache::save($item);
        }
        return $value;
    }

    private function fetchJson(string $uri): array
    {
        try {
            $body = (string)$this->http->request('GET', $uri)->getBody();
        } catch (Throwable $e) {
            throw new GC2Exception('The OpenID provider is not reachable', 502, $e, 'PROVIDER_UNAVAILABLE');
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new GC2Exception('The OpenID provider answered with something that is not JSON', 502, null, 'PROVIDER_UNAVAILABLE');
        }
        return $data;
    }
}
