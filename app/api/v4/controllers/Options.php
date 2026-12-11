<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\api\v4\controllers;

use app\api\v4\AbstractApi;
use app\api\v4\AcceptableAccepts;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\GetResponse;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\conf\App;
use app\inc\Connection;
use app\inc\Route2;
use OpenApi\Attributes as OA;
use Override;

/**
 * The server settings a map client needs before anyone has signed in: base layers,
 * attribution, tile sub-domains, how to sign in with OpenID Connect, and the third-party
 * keys the browser uses itself.
 *
 * It replaces the script /api/v1/baselayerjs for clients on v4. That script writes most
 * of App.php into window.gc2Options; this gives only the settings picked by name in
 * present(), because the route needs no token. A new setting is public only when it is
 * added there.
 *
 * The settings are the server's, not a database's, so the route has no database segment.
 *
 * @package app\api\v4
 */
#[OA\Schema(
    schema: "Options",
    description: "Server settings for map clients. Read without a token, so everything in it is public.",
    required: ["base_layers", "map_attribution", "sub_domains_for_tiles", "open_id", "client_keys", "host"],
    properties: [
        new OA\Property(property: "base_layers", description: "The base layers configured on the server, in the order they are offered. Each has at least `id` and `name`; an entry may carry more (for example `db`, `host`, `abstract`) as it is configured.", type: "array", items: new OA\Items(type: "object", additionalProperties: true), example: [["id" => "osm", "name" => "OSM"]]),
        new OA\Property(property: "map_attribution", description: "Attribution to show in the map. May contain HTML.", type: ["string", "null"], example: "Powered by <a href=\"https://example.com\">Example</a>"),
        new OA\Property(property: "sub_domains_for_tiles", description: "Sub-domains tiles may be fetched from in parallel, or null.", type: ["array", "null"], items: new OA\Items(type: "string"), example: ["a", "b", "c"]),
        new OA\Property(property: "open_id", description: "How a client signs users in with OpenID Connect, or null when it is not configured. Never holds a client secret.", properties: [
            new OA\Property(property: "client_id", type: ["string", "null"], example: "vidi"),
            new OA\Property(property: "host", type: ["string", "null"], example: "https://idp.example.com"),
            new OA\Property(property: "auth_uri", type: ["string", "null"], example: "https://idp.example.com/auth"),
            new OA\Property(property: "token_uri", type: ["string", "null"], example: "https://idp.example.com/token"),
            new OA\Property(property: "logout_uri", type: ["string", "null"], example: "https://idp.example.com/logout"),
            new OA\Property(property: "metadata_uri", type: ["string", "null"], example: "https://idp.example.com/.well-known/openid-configuration"),
            new OA\Property(property: "scope", type: ["string", "null"], example: "openid"),
            new OA\Property(property: "redirect_uris", description: "Redirect URI per client application.", type: ["object", "null"], example: ["vidi" => "https://vidi.example.com/openid.html"], additionalProperties: new OA\AdditionalProperties(type: "string")),
        ], type: ["object", "null"]),
        new OA\Property(property: "client_keys", description: "Third-party keys the browser itself sends to the provider. They are public by nature: restrict them at the provider (referrer, quota), not here.", properties: [
            new OA\Property(property: "bing", type: ["string", "null"]),
            new OA\Property(property: "google", type: ["string", "null"]),
            new OA\Property(property: "digital_globe", type: ["string", "null"]),
            new OA\Property(property: "here", properties: [
                new OA\Property(property: "app_id", type: ["string", "null"]),
                new OA\Property(property: "app_code", type: ["string", "null"]),
            ], type: ["object", "null"]),
        ], type: "object"),
        new OA\Property(property: "host", description: "The address browsers reach this server on: scheme, host name and port, without a trailing slash. It is the `host` setting of the server, never taken from the request, so a client that calls the server on an internal address still gets the public one. Null when the server has no `host` set; the client then uses the address it already has.", type: ["string", "null"], example: "https://gc2.example.com"),
    ],
    type: "object"
)]
#[AcceptableMethods(['GET', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/options', scope: Scope::PUBLIC)]
class Options extends AbstractApi
{
    /** openIdConfig in App.php => name in the API. Anything else in it stays on the server. */
    private const array OPEN_ID = [
        'clientId' => 'client_id', 'host' => 'host', 'authUri' => 'auth_uri', 'tokenUri' => 'token_uri',
        'logoutUri' => 'logout_uri', 'metaDataUri' => 'metadata_uri', 'scope' => 'scope', 'redirectUris' => 'redirect_uris',
    ];

    /** Seconds a browser may reuse the answer. */
    private const int MAX_AGE = 300;

    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->resource = 'options';
    }

    #[OA\Get(path: '/api/v4/options', operationId: 'getOptions', description: "Get the server settings a map client needs before anyone has signed in: base layers, attribution, tile sub-domains, OpenID Connect sign-in, the third-party keys the browser uses and the public address of the server. No token is needed. A browser may reuse the answer for 5 minutes (`Cache-Control: private, max-age=300`). Replaces the script `/api/v1/baselayerjs`.", summary: 'Get server settings for map clients', tags: ['Options'],
        responses: [
            new OA\Response(response: 200, description: 'Ok', content: new OA\JsonContent(ref: "#/components/schemas/Options")),
        ],
    )]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        // The settings change with a deploy, and a client fetches them before it can set up
        // its map, on every start. "private": a v4 answer may still carry a session
        // cookie (routes sorted after the auth controllers), and such an answer must not be kept by a shared cache.
        return new GetResponse(data: self::present(App::$param), headers: ['Cache-Control' => 'private, max-age=' . self::MAX_AGE]);
    }

    /**
     * The public part of the server configuration. Every setting is picked by name.
     *
     * @param array<string,mixed> $param App::$param
     * @return array<string,mixed>
     */
    public static function present(array $param): array
    {
        $string = fn(mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $openId = null;
        if (!empty($param['openIdConfig']) && is_array($param['openIdConfig'])) {
            foreach (self::OPEN_ID as $stored => $name) {
                $openId[$name] = $param['openIdConfig'][$stored] ?? null;
            }
        }
        $here = null;
        if (!empty($param['hereApp']) && is_array($param['hereApp'])) {
            $here = ['app_id' => $string($param['hereApp']['App_Id'] ?? null), 'app_code' => $string($param['hereApp']['App_Code'] ?? null)];
        }
        return [
            'base_layers' => !empty($param['baseLayers']) && is_array($param['baseLayers']) ? array_values($param['baseLayers']) : [],
            'map_attribution' => $string($param['mapAttribution'] ?? null),
            'sub_domains_for_tiles' => !empty($param['subDomainsForTiles']) && is_array($param['subDomainsForTiles']) ? array_values($param['subDomainsForTiles']) : null,
            'open_id' => $openId,
            'client_keys' => [
                'bing' => $string($param['bingApiKey'] ?? null),
                'google' => $string($param['googleApiKey'] ?? null),
                'digital_globe' => $string($param['digitalGlobeKey'] ?? null),
                'here' => $here,
            ],
            // "configuredHost" is "host" as App.php sets it (public/index.php); "host" itself
            // may be a default made from the request, which is wrong for a caller on an internal address.
            'host' => ($host = $string($param['configuredHost'] ?? null)) !== null && rtrim($host, '/') !== '' ? rtrim($host, '/') : null,
        ];
    }

    #[Override]
    public function post_index(): Response
    {
        // Read only
    }

    #[Override]
    public function put_index(): Response
    {
        // Read only
    }

    #[Override]
    public function patch_index(): Response
    {
        // Read only
    }

    #[Override]
    public function delete_index(): Response
    {
        // Read only
    }

    #[Override]
    public function validate(): void
    {
    }
}
