<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\exceptions\GC2Exception;
use app\inc\Cache;
use app\inc\openid\ProviderConfig;
use app\inc\openid\ProviderTokenValidator;
use Codeception\Test\Unit;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

class OpenIdProviderTokenValidatorTest extends Unit
{
    private const ISSUER = 'https://idp';

    private MockHandler $mock;
    private ProviderTokenValidator $validator;
    private ProviderConfig $config;

    protected function _before(): void
    {
        Cache::setInstance();
        $this->config = new ProviderConfig(
            clientId: 'gc2',
            clientSecret: null,
            metaDataUri: 'https://idp/' . uniqid('', true) . '/.well-known/openid-configuration',
        );
        $this->mock = new MockHandler();
        $this->validator = new ProviderTokenValidator($this->config, new Client(['handler' => HandlerStack::create($this->mock)]));
    }

    protected function _after(): void
    {
        Cache::deleteItem('openid_meta_' . md5($this->config->metaDataUri));
        Cache::deleteItem('openid_jwks_' . md5($this->config->metaDataUri));
        Cache::deleteItem('openid_jwks_refetch_' . md5($this->config->metaDataUri));
    }

    /** @return array{0: \OpenSSLAsymmetricKey, 1: array} private key and its JWK */
    private function makeKey(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $d = openssl_pkey_get_details($key);
        $b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        return [$key, [
            'kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig',
            'n' => $b64($d['rsa']['n']), 'e' => $b64($d['rsa']['e']),
        ]];
    }

    private function json(mixed $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
    }

    private function meta(): Response
    {
        return $this->json(['issuer' => self::ISSUER, 'jwks_uri' => 'https://idp/jwks']);
    }

    private function token(\OpenSSLAsymmetricKey $key, string $kid, array $override = []): string
    {
        return JWT::encode(array_merge(['iss' => self::ISSUER, 'aud' => 'gc2', 'exp' => time() + 60], $override), $key, 'RS256', $kid);
    }

    private function assertInvalid(callable $f): void
    {
        try {
            $f();
            $this->fail('Expected INVALID_PROVIDER_TOKEN');
        } catch (GC2Exception $e) {
            $this->assertSame('INVALID_PROVIDER_TOKEN', $e->getErrorCode());
            $this->assertSame(400, $e->getCode());
        }
    }

    /** One key served by a fresh mock queue; returns the private key. */
    private function serveOneKey(): \OpenSSLAsymmetricKey
    {
        [$key, $jwk] = $this->makeKey('k1');
        $this->mock->append($this->meta(), $this->json(['keys' => [$jwk]]));
        return $key;
    }

    public function testAcceptsTokenForTrustedClientByAud(): void
    {
        $key = $this->serveOneKey();
        $claims = $this->validator->validate($this->token($key, 'k1'), ['gc2']);
        $this->assertSame('gc2', $claims->aud);
    }

    public function testAcceptsAudList(): void
    {
        $key = $this->serveOneKey();
        $claims = $this->validator->validate($this->token($key, 'k1', ['aud' => ['account', 'gc2']]), ['gc2']);
        $this->assertSame(['account', 'gc2'], $claims->aud);
    }

    public function testAcceptsClientNamedInAzp(): void
    {
        $key = $this->serveOneKey();
        $claims = $this->validator->validate($this->token($key, 'k1', ['aud' => 'account', 'azp' => 'portal']), ['gc2', 'portal']);
        $this->assertSame('portal', $claims->azp);
    }

    public function testRejectsOtherClient(): void
    {
        $key = $this->serveOneKey();
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key, 'k1', ['aud' => 'account', 'azp' => 'other']), ['gc2', 'portal']));
    }

    public function testRejectsWrongIssuer(): void
    {
        $key = $this->serveOneKey();
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key, 'k1', ['iss' => 'https://evil']), ['gc2']));
    }

    public function testRejectsExpired(): void
    {
        $key = $this->serveOneKey();
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key, 'k1', ['exp' => time() - 60]), ['gc2']));
    }

    public function testRejectsWrongSignature(): void
    {
        $this->serveOneKey();
        [$other] = $this->makeKey('k1');
        $this->assertInvalid(fn() => $this->validator->validate($this->token($other, 'k1'), ['gc2']));
    }

    public function testRejectsTokenWithoutKid(): void
    {
        $key = $this->serveOneKey();
        $jwt = JWT::encode(['iss' => self::ISSUER, 'aud' => 'gc2', 'exp' => time() + 60], $key, 'RS256');
        $this->assertInvalid(fn() => $this->validator->validate($jwt, ['gc2']));
    }

    public function testRejectsMalformedToken(): void
    {
        $this->serveOneKey();
        $this->assertInvalid(fn() => $this->validator->validate('not-a-jwt', ['gc2']));
    }

    public function testNonceMustMatchWhenGiven(): void
    {
        $key = $this->serveOneKey();
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key, 'k1', ['nonce' => 'a']), ['gc2'], 'b'));
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key, 'k1'), ['gc2'], 'b'));
    }

    public function testNonceIgnoredWhenNotGiven(): void
    {
        $key = $this->serveOneKey();
        $claims = $this->validator->validate($this->token($key, 'k1', ['nonce' => 'a']), ['gc2'], null);
        $this->assertSame('a', $claims->nonce);
    }

    public function testRefetchesJwksOnceForUnknownKid(): void
    {
        [, $jwk1] = $this->makeKey('k1');
        [$key2, $jwk2] = $this->makeKey('k2');
        $this->mock->append($this->meta(), $this->json(['keys' => [$jwk1]]), $this->json(['keys' => [$jwk1, $jwk2]]));
        $claims = $this->validator->validate($this->token($key2, 'k2'), ['gc2']);
        $this->assertSame('gc2', $claims->aud);
        $this->assertCount(0, $this->mock);
    }

    public function testUnknownKidAfterRefetchIsRejected(): void
    {
        [, $jwk1] = $this->makeKey('k1');
        [$key2] = $this->makeKey('k2');
        $this->mock->append($this->meta(), $this->json(['keys' => [$jwk1]]), $this->json(['keys' => [$jwk1]]));
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key2, 'k2'), ['gc2']));
    }

    public function testUnknownKidDoesNotRefetchWithinCooldown(): void
    {
        [, $jwk1] = $this->makeKey('k1');
        [$key2] = $this->makeKey('k2');
        [$key3] = $this->makeKey('k3');
        $this->mock->append($this->meta(), $this->json(['keys' => [$jwk1]]), $this->json(['keys' => [$jwk1]]));
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key2, 'k2'), ['gc2']));
        $this->assertCount(0, $this->mock);
        $this->mock->append($this->json(['keys' => [$jwk1]]));
        $this->assertInvalid(fn() => $this->validator->validate($this->token($key3, 'k3'), ['gc2']));
        $this->assertCount(1, $this->mock, 'no request may be made while the cooldown holds');
    }

    public function testRejectsTokenWithoutExp(): void
    {
        $key = $this->serveOneKey();
        $jwt = JWT::encode(['iss' => self::ISSUER, 'aud' => 'gc2'], $key, 'RS256', 'k1');
        $this->assertInvalid(fn() => $this->validator->validate($jwt, ['gc2']));
    }

    public function testCachesMetadataAndJwks(): void
    {
        $key = $this->serveOneKey();
        $this->validator->validate($this->token($key, 'k1'), ['gc2']);
        $this->validator->validate($this->token($key, 'k1'), ['gc2']);
        $this->assertCount(0, $this->mock);
    }

    public function testProviderDownIs502(): void
    {
        $this->mock->append(new ConnectException('down', new Request('GET', 'https://idp')));
        try {
            $this->validator->metadata();
            $this->fail('Expected PROVIDER_UNAVAILABLE');
        } catch (GC2Exception $e) {
            $this->assertSame(502, $e->getCode());
            $this->assertSame('PROVIDER_UNAVAILABLE', $e->getErrorCode());
        }
    }

    public function testProviderAnswersGarbageIs502(): void
    {
        $this->mock->append(new Response(200, [], '<html>'));
        try {
            $this->validator->metadata();
            $this->fail('Expected PROVIDER_UNAVAILABLE');
        } catch (GC2Exception $e) {
            $this->assertSame('PROVIDER_UNAVAILABLE', $e->getErrorCode());
        }
    }
}
