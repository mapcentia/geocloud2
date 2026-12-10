<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace Helper;

use Codeception\Module;
use Firebase\JWT\JWT;

/**
 * Runs a stub OpenID provider (app/tests/_support/openid_stub.php) on 127.0.0.1:8099 for the api Cests,
 * and signs provider tokens with its key.
 *
 * The key pair and its kid are generated once and kept in app/tmp/openid-stub/, so every run and every
 * Cest signs with the same key: the server caches the JWKS and refetches it for an unknown kid at most
 * once a minute, so a new kid per run would make a second run within a minute fail.
 */
class OpenIdStub extends Module
{
    private const HOST = '127.0.0.1';
    private const PORT = 8099;
    private const ISSUER = 'http://127.0.0.1:8099';
    private const METADATA_URI = 'http://127.0.0.1:8099/metadata';

    /** @var resource|null the server this module started */
    private $process = null;
    private ?\OpenSSLAsymmetricKey $privateKey = null;
    private ?string $kid = null;

    public function startOpenIdStub(): void
    {
        $dir = $this->stubDir();
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            $this->fail("Could not create $dir");
        }
        $this->loadOrCreateKey();
        @unlink($dir . '/id_token.txt');
        @unlink($dir . '/token_request.json');

        // A stub left running by an earlier (crashed) run serves the same directory: reuse it.
        if ($this->stubAnswers()) {
            return;
        }
        $router = dirname(__DIR__) . '/openid_stub.php';
        $env = getenv();
        $env['OPENID_STUB_DIR'] = $dir;
        $process = proc_open(
            [PHP_BINARY, '-S', self::HOST . ':' . self::PORT, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $dir . '/server.log', 'a']],
            $pipes,
            $dir,
            $env,
        );
        if (!is_resource($process)) {
            $this->fail('Could not start the OpenID stub');
        }
        $this->process = $process;
        file_put_contents($dir . '/server.pid', (string)proc_get_status($process)['pid']);

        for ($i = 0; $i < 50; $i++) {
            if ($this->stubAnswers()) {
                return;
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(100_000);
        }
        $this->stopOpenIdStub();
        $this->fail('The OpenID stub did not answer on ' . self::METADATA_URI . ' (is port ' . self::PORT . ' used by something else? see ' . $dir . '/server.log)');
    }

    public function stopOpenIdStub(): void
    {
        $dir = $this->stubDir();
        $pidFile = $dir . '/server.pid';
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        } elseif (is_file($pidFile)) {
            // Started by an earlier run that did not stop it.
            $pid = (int)file_get_contents($pidFile);
            if ($pid > 0 && function_exists('posix_kill')) {
                posix_kill($pid, 15);
            } elseif ($pid > 0) {
                exec('kill ' . $pid . ' 2>/dev/null');
            }
        }
        @unlink($pidFile);
        @unlink($dir . '/id_token.txt');
    }

    /** A provider token with the given claims; adds iss, exp (+300 s) and iat when absent. */
    public function openIdToken(array $claims): string
    {
        $this->loadOrCreateKey();
        $now = time();
        $claims += ['iss' => self::ISSUER, 'exp' => $now + 300, 'iat' => $now];
        return JWT::encode($claims, $this->privateKey, 'RS256', $this->kid);
    }

    /** What the stub's token endpoint answers as id_token. */
    public function setStubIdToken(string $jwt): void
    {
        $dir = $this->stubDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($dir . '/id_token.txt', $jwt);
    }

    /** The form fields of the last request to the stub's token endpoint; [] when there was none. */
    public function grabStubTokenRequest(): array
    {
        $body = @file_get_contents($this->stubDir() . '/token_request.json');
        $fields = $body === false ? null : json_decode($body, true);
        return is_array($fields) ? $fields : [];
    }

    /** True when the server under test is configured with the stub as its OpenID provider. */
    public function haveOpenIdStubConfigured(): bool
    {
        /** @var \Codeception\Module\REST $rest */
        $rest = $this->getModule('REST');
        $rest->sendGet('/api/v4/options');
        $options = json_decode((string)$rest->grabResponse(), true);
        return is_array($options) && ($options['open_id']['metadata_uri'] ?? null) === self::METADATA_URI;
    }

    private function stubDir(): string
    {
        return dirname(__DIR__, 3) . '/tmp/openid-stub';
    }

    private function stubAnswers(): bool
    {
        $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
        $body = @file_get_contents(self::METADATA_URI, false, $context);
        if ($body === false) {
            return false;
        }
        $meta = json_decode($body, true);
        return is_array($meta) && ($meta['issuer'] ?? null) === self::ISSUER;
    }

    private function loadOrCreateKey(): void
    {
        if ($this->privateKey !== null) {
            return;
        }
        $dir = $this->stubDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $pemFile = $dir . '/private.pem';
        $kidFile = $dir . '/kid.txt';
        $jwksFile = $dir . '/jwks.json';
        if (is_file($pemFile) && is_file($kidFile) && is_file($jwksFile)) {
            $key = openssl_pkey_get_private((string)file_get_contents($pemFile));
            $kid = trim((string)file_get_contents($kidFile));
            if ($key !== false && $kid !== '') {
                $this->privateKey = $key;
                $this->kid = $kid;
                return;
            }
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = openssl_pkey_get_details($key);
        $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $kid = 'stub-' . bin2hex(random_bytes(8));
        openssl_pkey_export($key, $pem);
        file_put_contents($pemFile, $pem);
        chmod($pemFile, 0600);
        file_put_contents($kidFile, $kid);
        file_put_contents($jwksFile, json_encode(['keys' => [[
            'kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig',
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
        ]]]));
        $this->privateKey = $key;
        $this->kid = $kid;
    }
}
