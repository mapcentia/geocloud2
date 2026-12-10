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
use GuzzleHttp\ClientInterface;
use stdClass;
use Throwable;

/**
 * Validates ID/access tokens issued by the external OpenID provider: signature (JWKS),
 * issuer, expiry, audience/azp and optionally nonce. Metadata and JWKS are cached for an hour.
 */
final class ProviderTokenValidator
{
    private const TTL = 3600;
    private const REFETCH_COOLDOWN = 60;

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
     * @param string[] $allowedClients client ids accepted in aud or azp
     * @throws GC2Exception INVALID_PROVIDER_TOKEN, PROVIDER_UNAVAILABLE
     */
    public function validate(string $jwt, array $allowedClients, ?string $nonce = null): stdClass
    {
        $meta = $this->metadata();
        $jwksKey = 'openid_jwks_' . md5($this->config->metaDataUri);
        $jwksUri = $meta['jwks_uri'];

        $refetchKey = 'openid_jwks_refetch_' . md5($this->config->metaDataUri);
        $kid = self::kidOf($jwt);
        $keys = [];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $jwks = $this->cached($jwksKey, fn() => $this->fetchJson($jwksUri));
            try {
                $keys = JWK::parseKeySet($jwks, 'RS256');
            } catch (Throwable $e) {
                throw self::invalid($e->getMessage(), $e);
            }
            if (isset($keys[$kid])) {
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
        if (!isset($keys[$kid])) {
            throw self::invalid('Unknown signing key');
        }
        try {
            $claims = JWT::decode($jwt, $keys);
        } catch (Throwable $e) {
            throw self::invalid($e->getMessage(), $e);
        }
        // php-jwt only checks exp when present; a token without it would never expire.
        if (!isset($claims->exp) || !(is_int($claims->exp) || is_float($claims->exp))) {
            throw self::invalid('Token has no expiry');
        }

        if (($claims->iss ?? null) !== $meta['issuer']) {
            throw self::invalid('Wrong issuer');
        }
        $aud = (array)($claims->aud ?? []);
        $azp = isset($claims->azp) ? [$claims->azp] : [];
        if (!array_intersect(array_merge($aud, $azp), $allowedClients)) {
            throw self::invalid('Token was not issued for a trusted client');
        }
        if ($nonce !== null && ($claims->nonce ?? null) !== $nonce) {
            throw self::invalid('Nonce mismatch');
        }
        return $claims;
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
            return $item->get();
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
