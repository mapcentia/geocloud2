<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 * Router for `php -S 127.0.0.1:8099`: a minimal OpenID provider for the api Cests.
 * State (jwks.json, id_token.txt) is read from the directory in env OPENID_STUB_DIR.
 * Started and stopped by \Helper\OpenIdStub.
 */

const STUB_ISSUER = 'http://127.0.0.1:8099';

$dir = getenv('OPENID_STUB_DIR') ?: '';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function stubJson(int $status, string $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo $body;
}

if ($method === 'GET' && $path === '/metadata') {
    stubJson(200, json_encode([
        'issuer' => STUB_ISSUER,
        'jwks_uri' => STUB_ISSUER . '/jwks',
        'authorization_endpoint' => STUB_ISSUER . '/authorize',
        'token_endpoint' => STUB_ISSUER . '/token',
        'end_session_endpoint' => STUB_ISSUER . '/logout',
    ], JSON_UNESCAPED_SLASHES));
    return true;
}

if ($method === 'GET' && $path === '/jwks') {
    $jwks = @file_get_contents($dir . '/jwks.json');
    if ($jwks === false) {
        stubJson(500, '{"error":"no jwks"}');
        return true;
    }
    stubJson(200, $jwks);
    return true;
}

if ($method === 'POST' && $path === '/token') {
    // Kept so a Cest can check what the server sent (client secret, PKCE verifier, redirect_uri).
    file_put_contents($dir . '/token_request.json', json_encode($_POST));
    $idToken = @file_get_contents($dir . '/id_token.txt');
    stubJson(200, json_encode([
        'access_token' => 'stub',
        'token_type' => 'Bearer',
        'id_token' => $idToken === false ? '' : trim($idToken),
    ]));
    return true;
}

stubJson(404, '{"error":"not_found"}');
return true;
