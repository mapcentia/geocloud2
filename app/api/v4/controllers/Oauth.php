<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-20204 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\api\v4\controllers;

use app\api\v4\AbstractApi;
use app\api\v4\AcceptableContentTypes;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\ErrorResponse;
use app\api\v4\Responses\GetResponse;
use app\api\v4\Responses\PostResponse;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\auth\types\GrantType;
use app\conf\App;
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Input;
use app\inc\Jwt;
use app\inc\openid\ProviderClaims;
use app\inc\openid\ProviderConfig;
use app\inc\openid\ProviderLogin;
use app\inc\openid\ProviderTokenValidator;
use app\inc\Route2;
use app\models\Session;
use app\models\Setting;
use app\models\User as UserModel;
use PDOException;
use stdClass;
use Phpfastcache\Exceptions\PhpfastcacheInvalidArgumentException;
use Psr\Cache\InvalidArgumentException;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Class Oauth
 * @package app\api\v4
 */
#[OA\Info(version: '1.0.0', title: 'GC2 API', contact: new OA\Contact(email: 'mh@mapcentia.com'))]
#[OA\Schema(
    schema: "OAuth",
    description: "OAuth token request payload for supported grant types.",
    required: ["grant_type"],
    properties: [
        new OA\Property(
            property: "grant_type",
            title: "OAuth grant type",
            description: "OAuth grant type to use. The device grant is `urn:ietf:params:oauth:grant-type:device_code` (RFC 8628); the short name `device_code` is accepted too.",
            type: "string",
            enum: ["password", "authorization_code", "refresh_token", "urn:ietf:params:oauth:grant-type:device_code", "device_code", "urn:ietf:params:oauth:grant-type:token-exchange"],
            example: "password",
        ),
        new OA\Property(
            property: "username",
            title: "Username",
            description: "Username (database user or sub-user). Used only with password grant.",
            type: "string",
            example: "mydb",
        ),
        new OA\Property(
            property: "password",
            title: "Password",
            description: "Password for password grant.",
            type: "string",
            example: "abc123!"
        ),
        new OA\Property(
            property: "database",
            title: "Database",
            description: "Database name the user belongs to. With token-exchange it may be left out when the provider token's database claim names exactly one database.",
            type: "string",
            example: "mydb"
        ),
        new OA\Property(
            property: "client_id",
            title: "Client id",
            description: "OAuth client id.",
            type: "string",
            example: "djskjskdj"
        ),
        new OA\Property(
            property: "client_secret",
            title: "Client secret",
            description: "OAuth client secret.",
            type: "string",
            example: "xxx"
        ),
        new OA\Property(
            property: "code",
            title: "Code",
            description: "Authorization code exchanged for tokens (authorization_code grant).",
            type: "string",
            example: "xxx"
        ),
        new OA\Property(
            property: "redirect_uri",
            title: "Redirect uri",
            description: "Redirect URI for authorization_code grant.",
            type: "string",
            example: "xxx"
        ),
        new OA\Property(
            property: "code_verifier",
            title: "Code verifier",
            description: "PKCE code verifier.",
            type: "string",
            example: "xxx"
        ),
        new OA\Property(
            property: "subject_token",
            title: "Subject token",
            description: "Token-exchange grant (RFC 8693): an ID or access token (JWT) issued by the configured OpenID provider.",
            type: "string",
            example: "eyJhbGciOiJSUzI1NiIs..."
        ),
        new OA\Property(
            property: "subject_token_type",
            title: "Subject token type",
            description: "Token-exchange grant: the type of subject_token.",
            type: "string",
            enum: ["urn:ietf:params:oauth:token-type:id_token", "urn:ietf:params:oauth:token-type:access_token"],
            example: "urn:ietf:params:oauth:token-type:id_token"
        ),
        new OA\Property(
            property: "superuser",
            title: "Sign in as owner",
            description: "Token-exchange grant: sign in as the database owner. Allowed only when the provider token's superuser claim covers the database. Default false.",
            type: "boolean",
            example: false
        ),
    ],
    type: "object"
)]
#[OA\Schema(
    schema: "OAuthResponse",
    description: "OAuth token response payload.",
    required: ["access_token", "token_type", "expires_in", "refresh_token", "scope"],
    properties: [
        new OA\Property(
            property: "access_token",
            title: "JWT access token",
            description: "The JWT access token.",
            type: "string",
            example: "MTQ0NjJkZmQ5OTM2NDE1ZTZjNGZmZjI3",
        ),
        new OA\Property(
            property: "token_type",
            title: "Token type",
            description: "Always 'bearer'.",
            type: "string",
            enum: ["bearer"],
            example: "bearer",
        ),
        new OA\Property(
            property: "expires_in",
            title: "Expiration time",
            description: "Token lifetime in seconds.",
            type: "integer",
            example: 3600,
        ),
        new OA\Property(
            property: "refresh_token",
            title: "JWT refresh token",
            description: "Refresh token.",
            type: "string",
            example: "MTQ0NjJkZmQ5OTM2NDE1ZTZjNGZmZjI3",
        ),
        new OA\Property(
            property: "scope",
            title: "Scope",
            description: "Granted scope.",
            type: "string",
            example: "sql",
        ),
        new OA\Property(
            property: "issued_token_type",
            title: "Issued token type",
            description: "Token-exchange grant only: the type of access_token.",
            type: "string",
            enum: ["urn:ietf:params:oauth:token-type:access_token"],
            example: "urn:ietf:params:oauth:token-type:access_token",
        ),
    ],
    type: "object"
)]
#[OA\Schema(
    schema: "OAuthDeviceResponse",
    description: "Device flow response with user code and verification URI.",
    required: ["device_code", "user_code", "verification_uri", "expires_in", "interval"],
    properties: [
        new OA\Property(
            property: "device_code",
            title: "Device code",
            description: "Device code.",
            type: "string",
            example: "MTQ0NjJkZmQ5OTM2NDE1ZTZjNGZmZjI3",
        ),
        new OA\Property(
            property: "user_code",
            title: "User code",
            description: "User code to show to the user.",
            type: "string",
            example: "AB12-CD34",
        ),
        new OA\Property(
            property: "verification_uri",
            title: "Verification uri",
            description: "Verification URI where the user completes authorization.",
            type: "string",
            format: "url",
            example: "https://api.centia.io/api/v4/oauth",
        ),
        new OA\Property(
            property: "expires_in",
            title: "Expiration time",
            description: "Device code lifetime in seconds.",
            type: "integer",
            example: "1800",
        ),
        new OA\Property(
            property: "interval",
            title: "Interval",
            description: "Polling interval in seconds.",
            type: "integer",
            example: 5,
        ),
    ],
    type: "object"
)]
#[OA\Schema(
    schema: "OAuthDevice",
    description: "Device flow request payload.",
    required: ["client_id"],
    properties: [
        new OA\Property(
            property: "client_id",
            title: "Client id",
            description: "OAuth client id.",
            type: "string",
            example: "MTQ0NjJkZmQ5OTM2NDE1ZTZjNGZmZjI3",
        )
    ],
    type: "object"
)]
#[OA\Schema(
    schema: "OAuthGuest",
    description: "Guest token request payload.",
    required: ["client_id", "database"],
    properties: [
        new OA\Property(
            property: "database",
            title: "Database",
            description: "Database name the guest token will be created for.",
            type: "string",
            example: "my_database",
        ),
        new OA\Property(
            property: "client_id",
            title: "Client id",
            description: "OAuth client id.",
            type: "string",
            example: "MTQ0NjJkZmQ5OTM2NDE1ZTZjNGZmZjI3",
        ),
        new OA\Property(
            property: "client_secret",
            title: "Client secret",
            description: "OAuth client secret.",
            type: "string",
            example: "xxx"
        )
    ],
    type: "object"
)]
#[AcceptableMethods(['POST', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/oauth/(action)', scope: Scope::PUBLIC)]
class Oauth extends AbstractApi
{
    private const SUBJECT_TOKEN_TYPES = ['urn:ietf:params:oauth:token-type:id_token', 'urn:ietf:params:oauth:token-type:access_token'];

    public Session $session;

    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->resource = 'oauth';
    }

    /**
     * @return Response
     * @throws PhpfastcacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws GC2Exception
     */
    #[OA\Post(path: '/api/v4/oauth', operationId: 'postOauth', description: 'Create token.', tags: ['OAuth'])]
    #[OA\RequestBody(description: 'OAuth token request.', required: true, content: new OA\JsonContent(ref: "#/components/schemas/OAuth"))]
    #[OA\Response(response: 201, description: 'Created', content: new OA\JsonContent(ref: "#/components/schemas/OAuthResponse"))]
    #[OA\Response(response: 400, description: 'Bad request')]
    #[OA\Response(response: 401, description: 'Invalid client')]
    #[OA\Response(response: 502, description: 'Token-exchange grant: the OpenID provider is not reachable')]
    #[AcceptableContentTypes(['application/json', 'application/x-www-form-urlencoded'])]
    public function post_index(): Response
    {
        $this->session = new Session();

        if (Input::getContentType() == 'application/json') {
            $data = json_decode(Input::getBody(), true) ?: [];
        } else {
            // Parse application/x-www-form-urlencoded body into array
            $body = Input::getBody();
            $data = [];
            if (!empty($body)) {
                parse_str($body, $data);
            }
        }
        // Password grant.
        if ($data['grant_type'] == GrantType::PASSWORD->value) {
            $client = new \app\models\Client(new Connection(database: $data['database']));
            $clientData = $client->get($data['client_id']);
            if (!$clientData[0]['public']) {
                if (empty($data['client_secret'])) {
                    return self::error("invalid_client", "Client secret is missing. Client is not public", 401);
                }
                try {
                    $client->verifySecret($data['client_id'], $data['client_secret']);
                } catch (GC2Exception) {
                    return self::error("invalid_client", "Client secret is wrong", 401);
                }
            }
            try {
                $data = $this->session->start($data["username"], $data["password"], "public", $data["database"], true);
                return new PostResponse($data);
            } catch (GC2Exception) {
                return self::error("invalid_grant", "Could not authenticate the user. Check username and password", 400);
            }
        }

        // Refresh grant
        // If refresh we parse the refresh token and turn it into an access token
        if ($data['grant_type'] == GrantType::REFRESH_TOKEN->value) {
            try {
                $parsedToken = Jwt::parse($data["refresh_token"])['data'];
            } catch (GC2Exception $e) {
                return self::error("invalid_request", "Token could not be parsed: {$e->getMessage()}", 400);
            }
            if ($parsedToken['response_type'] != 'refresh') {
                return self::error("invalid_grant", "Not an refresh token", 400);
            }
            try {
                $client = new \app\models\Client(connection: new Connection(database: $parsedToken['database']));
                $clientData = $client->get($data['client_id']);
            } catch (GC2Exception) {
                return self::error("invalid_client", "Client with identifier '{$data['client_id']}' was not found in the directory", 401);
            }
            if (!$clientData[0]['public']) {
                try {
                    $client->verifySecret($data['client_id'], $data['client_secret']);
                } catch (GC2Exception) {
                    return self::error("invalid_client", "Client secret is wrong", 401);
                }
            }
            $superUserApiKey = (new Setting(connection: new Connection(database: $parsedToken['database'])))->getApiKeyForSuperUser();
            $accessToken = Jwt::createJWT($superUserApiKey, $parsedToken['database'], $parsedToken['uid'], $parsedToken['superUser'], $parsedToken['userGroup'], true, false, null, null, $parsedToken['properties'], $parsedToken['email']);
            $data = [
                "access_token" => $accessToken['token'],
                "token_type" => "bearer",
                "expires_in" => $accessToken["ttl"],
                "scope" => "",
            ];
            return new PostResponse($data);
        }
        // Code grant
        if ($data['grant_type'] == GrantType::AUTHORIZATION_CODE->value) {
            try {
                $token = Jwt::changeCodeForAccessToken($data['code'], $data['code_verifier']);
                $tokenData = Jwt::parse($token)['data'];
                // Create a refresh token from the access token. It carries the same user
                // claims: the refresh grant mints the next access token from them alone.
                $superUserApiKey = new Setting(connection: new Connection(database: $tokenData['database']))->getApiKeyForSuperUser();
                $refreshToken = Jwt::createJWT($superUserApiKey, $tokenData['database'], $tokenData['uid'], $tokenData['superUser'], $tokenData['userGroup'], false, false, null, null, $tokenData['properties'] ?? null, $tokenData['email'] ?? null);
            } catch (GC2Exception) {
                return self::error("invalid_grant", "Code doesn't exists, is expired or code challenge failed.", 400);
            }
            try {
                $client = new \app\models\Client(connection: new Connection(database: $tokenData['database']));
                $clientData = $client->get($data['client_id']);
            } catch (GC2Exception) {
                return self::error("invalid_grant", "Client with identifier '{$data['client_id']}' was not found in the directory", 401);
            }
            if (!$clientData[0]['public']) {
                try {
                    $client->verifySecret($data['client_id'], $data['client_secret']);
                } catch (GC2Exception) {
                    return self::error("invalid_client", "Client secret is wrong", 401);
                }
            }
            $data = [
                "access_token" => $token,
                "refresh_token" => $refreshToken['token'],
                "token_type" => "bearer",
                "expires_in" => Jwt::ACCESS_TOKEN_TTL,
                "scope" => "",
            ];
            return new PostResponse($data);

        }
        // Device code grant
        if (in_array($data['grant_type'], [GrantType::DEVICE_CODE->value, GrantType::DEVICE_CODE_URN], true)) {
            try {
                $user = Jwt::checkDeviceCode($data['device_code']);
            } catch (GC2Exception $e) {
                if ($e->getErrorCode() == 'AUTHORIZATION_PENDING')
                    return self::error("authorization_pending", "Authorization is pending", 400);
                else
                    return self::error("invalid_request", $e->getMessage(), 400);
            }
            try {
                $client = new \app\models\Client(connection: new Connection(database: $user['parentdb']));
                $clientData = $client->get($data['client_id']);
            } catch (GC2Exception) {
                return self::error("invalid_grant", "Client with identifier '{$data['client_id']}' was not found in the directory", 401);
            }
            if (!$clientData[0]['public']) {
                try {
                    $client->verifySecret($data['client_id'], $data['client_secret']);
                } catch (GC2Exception) {
                    return self::error("invalid_client", "Client secret is wrong", 401);
                }
            }
            // $user is the session of whoever approved the code.
            $token = (new Session())->createOAuthResponse($user['parentdb'], $user['screen_name'], !$user['subuser'], false, $user['usergroup'], properties: $user['properties'] ?? null, email: $user['email'] ?? null);
            Jwt::clearDeviceCode($data['device_code']);
            return new PostResponse($token);
        }
        // Token exchange (RFC 8693): a token of the external OpenID provider for GC2 tokens
        if ($data['grant_type'] == GrantType::TOKEN_EXCHANGE->value) {
            return $this->tokenExchange($data);
        }
        return self::error("unsupported_grant_type", "grant_type must be either password, refresh_token or authorization_code", 401);
    }


    #[OA\Post(path: '/api/v4/oauth/device', operationId: 'postDevice', description: 'Start device flow.', tags: ['OAuth'])]
    #[OA\RequestBody(description: 'Device flow request.', required: true, content: new OA\JsonContent(ref: "#/components/schemas/OAuthDevice"))]
    #[OA\Response(response: 201, description: 'Created', content: new OA\JsonContent(ref: "#/components/schemas/OAuthDeviceResponse"))]
    #[OA\Response(response: 400, description: 'Bad request')]
    #[AcceptableContentTypes(['application/json', 'application/x-www-form-urlencoded'])]
    public function post_device(): PostResponse
    {
        $codes = Jwt::createDeviceAndUserCode();
        $data = [
            "device_code" => $codes['device_code'],
            "user_code" => $codes['user_code'],
            "verification_uri" => App::$param['host'] . '/device',
            "interval" => 5,
            "expires_in" => Jwt::DEVICE_CODE_TTL,
        ];
        return new PostResponse($data);
    }

    /**
     * @throws GC2Exception
     * @throws \Throwable
     */
    #[OA\Post(path: '/api/v4/oauth/guest', operationId: 'postGuest', description: 'Get a guest token.', tags: ['OAuth'])]
    #[OA\RequestBody(description: 'Get a guest token. A default user must be present.', required: true, content: new OA\JsonContent(ref: "#/components/schemas/OAuthGuest"))]
    #[OA\Response(response: 201, description: 'Created', content: new OA\JsonContent(ref: "#/components/schemas/OAuthResponse"))]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function post_guest(): Response
    {
        $data = json_decode(Input::getBody(), true) ?: [];
        $db = $data['database'];
        $clientId = $data['client_id'];
        $superUserApiKey = new Setting(connection: new Connection(database: $db))->getApiKeyForSuperUser();
        $defaultUser = new \app\models\User(parentDb: $db)->getDefaultUser();
        $accessToken = Jwt::createJWT($superUserApiKey, $db, $defaultUser['screenname'], false, null);
        $refreshToken = Jwt::createJWT($superUserApiKey, $db, $defaultUser['screenname'], false, null, false);

        try {
            $client = new \app\models\Client(connection: new Connection(database: $db));
            $clientData = $client->get($clientId);
        } catch (GC2Exception) {
            return self::error("invalid_grant", "Client with identifier '$clientId' was not found in the directory", 401);
        }
        if (!$clientData[0]['public']) {
            try {
                $client->verifySecret($clientId, $data['client_secret']);
            } catch (GC2Exception) {
                return self::error("invalid_client", "Client secret is wrong", 401);
            }
        }

        $data = [
            "access_token" => $accessToken['token'],
            "refresh_token" => $refreshToken['token'],
            "token_type" => "bearer",
            "expires_in" => Jwt::ACCESS_TOKEN_TTL,
            "scope" => "",
        ];
        return new PostResponse($data);
    }

    /**
     * Validates the provider token, finds or creates the user through ProviderLogin and mints GC2 tokens.
     * Starts no session.
     */
    private function tokenExchange(array $data): Response
    {
        $config = ProviderConfig::fromApp();
        if ($config === null) {
            return self::error("unsupported_grant_type", "Token exchange needs an OpenID provider, and none is configured", 400);
        }
        $subjectToken = $data['subject_token'] ?? null;
        if (!is_string($subjectToken) || $subjectToken === '' || !in_array($data['subject_token_type'] ?? null, self::SUBJECT_TOKEN_TYPES, true)) {
            return self::error("invalid_request", "subject_token and a supported subject_token_type are required", 400);
        }
        $clientId = $data['client_id'] ?? null;
        if (!is_string($clientId) || $clientId === '') {
            return self::error("invalid_request", "client_id is required", 400);
        }

        try {
            $validator = new ProviderTokenValidator($config, new \GuzzleHttp\Client(['timeout' => 5]));
            $claims = new ProviderClaims($validator->validate($subjectToken, $config->exchangeClients()));
        } catch (GC2Exception $e) {
            if ($e->getErrorCode() === 'PROVIDER_UNAVAILABLE') {
                return self::error("temporarily_unavailable", $e->getMessage(), 502);
            }
            return self::error("invalid_grant", $e->getMessage(), 400);
        }

        $asOwner = filter_var($data['superuser'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $database = $data['database'] ?? null;
        if (!is_string($database) || $database === '') {
            $databases = array_values(array_unique(array_column($claims->choices() ?? [], 'database')));
            if (count($databases) !== 1) {
                return self::error("invalid_request", "database is required: the provider token does not name exactly one database", 400);
            }
            $database = $databases[0];
        }
        if (!ProviderLogin::isDatabaseName($database)) {
            return self::error("invalid_request", "database is not a valid database name", 400);
        }
        // Refuse before the database is touched.
        if (!$claims->allows($database, $asOwner)) {
            return self::error("invalid_grant", $asOwner ? "The provider token does not allow signing in as owner of $database" : "The provider token does not allow the database $database", 400);
        }

        try {
            $client = new \app\models\Client(connection: new Connection(database: $database));
            $clientData = $client->get($clientId);
        } catch (GC2Exception|PDOException) {
            return self::error("invalid_client", "Client with identifier '$clientId' was not found in the directory", 401);
        }
        if (!$clientData[0]['public']) {
            if (empty($data['client_secret']) || !is_string($data['client_secret'])) {
                return self::error("invalid_client", "Client secret is missing. Client is not public", 401);
            }
            try {
                $client->verifySecret($clientId, $data['client_secret']);
            } catch (GC2Exception) {
                return self::error("invalid_client", "Client secret is wrong", 401);
            }
        }

        try {
            $row = ProviderLogin::login($claims, $database, $asOwner);
        } catch (GC2Exception $e) {
            return self::error("invalid_grant", $e->getMessage(), 400);
        } catch (\Throwable $e) {
            // Not GC2's own error: its message may carry database detail, so it is only logged.
            error_log('Token exchange failed: ' . $e::class . ': ' . $e->getMessage());
            return self::error("server_error", "The sign-in could not be completed", 500);
        }

        $userGroup = $asOwner ? null : new UserModel(parentDb: $database, connection: new Connection(database: $database))
            ->getFullInheritance(UserModel::toGroupArray($row['usergroup'] ?? null), $database);
        $properties = !empty($row['properties']) ? json_decode($row['properties']) : null;
        $token = $this->session->createOAuthResponse(
            db: $database,
            user: $row['screenname'],
            isSuperUser: $asOwner,
            code: false,
            userGroup: $userGroup,
            properties: $properties instanceof stdClass ? $properties : null,
            email: !empty($row['email']) ? $row['email'] : null,
        );
        $token['issued_token_type'] = 'urn:ietf:params:oauth:token-type:access_token';
        return new PostResponse($token);
    }

    private static function error(string $err, string $message, int $code): ErrorResponse
    {
        $res = [
            "error" => $err,
            "error_description" => $message,
        ];
        return new ErrorResponse($res, $code);
    }

    /**
     */
    public function get_index(): Response
    {
    }

    /**
     */
    public function patch_index(): Response
    {
    }

    /**
     */
    public function delete_index(): Response
    {
    }

    public function put_index(): Response
    {
        // TODO: Implement put_index() method.
    }

    /**
     * @throws GC2Exception
     */
    public function validate(): void
    {
        // Only validate application/json
        // POST also accepts application/x-www-form-urlencoded
        if (Input::getContentType() == 'application/json') {
            $body = Input::getBody();
            $collection = self::getAssert(json_decode($body)->grant_type);
            $this->validateRequest($collection, $body, Input::getMethod());
        }
    }

    static public function getAssert($type = null): Assert\Collection
    {
        $collection = new Assert\Collection([]);
        $collection->fields['grant_type'] = new Assert\Optional([
            new Assert\NotBlank(),
            new Assert\Choice(choices: ['password', 'authorization_code', 'refresh_token', 'device_code', GrantType::DEVICE_CODE_URN, GrantType::TOKEN_EXCHANGE->value]),
        ]);
        $collection->fields['client_id'] = new Assert\Required([
            new Assert\NotBlank()
        ]);
        $collection->fields['client_secret'] = new Assert\Optional([
            new Assert\NotBlank()
        ]);
        $collection->fields['database'] = new Assert\Optional([
            new Assert\NotBlank()
        ]);
        if ($type == 'password') {
            $collection->fields['username'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
            $collection->fields['password'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
            $collection->fields['database'] = new Assert\Required([
                new Assert\NotBlank()
            ]);

        } elseif ($type == 'authorization_code') {
            $collection->fields['client_id'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
            $collection->fields['code'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
            $collection->fields['redirect_uri'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
            $collection->fields['code_verifier'] = new Assert\Required([
                new Assert\NotBlank()
            ]);

        } elseif ($type == 'refresh_token') {
            $collection->fields['client_id'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
            $collection->fields['refresh_token'] = new Assert\Required([
                new Assert\NotBlank()
            ]);

        } elseif ($type == 'device_code' || $type == GrantType::DEVICE_CODE_URN) {
            $collection->fields['client_id'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
            $collection->fields['device_code'] = new Assert\Required([
                new Assert\NotBlank()
            ]);
        } elseif ($type == GrantType::TOKEN_EXCHANGE->value) {
            $collection->fields['subject_token'] = new Assert\Required([
                new Assert\NotBlank(),
                new Assert\Type('string'),
            ]);
            $collection->fields['subject_token_type'] = new Assert\Required([
                new Assert\NotBlank(),
                new Assert\Choice(choices: self::SUBJECT_TOKEN_TYPES),
            ]);
            $collection->fields['superuser'] = new Assert\Optional([
                new Assert\Type('bool'),
            ]);
        }
        return $collection;
    }
}
