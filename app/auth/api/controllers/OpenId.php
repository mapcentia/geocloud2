<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\auth\api\controllers;

use app\api\v4\AbstractApi;
use app\api\v4\Controller;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\conf\App;
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\openid\ProviderClaims;
use app\inc\openid\ProviderConfig;
use app\inc\openid\ProviderLogin;
use app\inc\openid\ProviderTokenValidator;
use app\inc\RedirectUri;
use app\inc\Route2;
use app\inc\Session as HttpSession;
use app\models\Session as SessionModel;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use stdClass;
use Throwable;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Sign-in through the external OpenID provider (openIdConfig) from GC2's own sign-in page.
 *
 * /openid/start sends the browser to the provider (state, nonce, PKCE), /openid/callback takes the
 * answer, validates the ID token and signs the user in, or shows a choice of database and role that
 * /openid/choose completes. The browser then returns to /auth or /device, where the ordinary code or
 * device flow mints GC2's tokens. The ID token is kept in the session (openid_id_token) for sign-out.
 */
#[Controller(route: 'openid/(start)|(callback)|(choose)', scope: Scope::PUBLIC)]
class OpenId extends AbstractApi
{
    /** Session keys that live only from start until the user is signed in. */
    private const PENDING_KEYS = [
        'openid_state', 'openid_nonce', 'openid_verifier', 'openid_return_query', 'openid_parent_db',
        'openid_redirect_uri', 'openid_action', 'openid_claims', 'openid_choose_token',
    ];

    /** Error codes whose messages are GC2's own and may be shown (escaped) to the user. */
    private const SHOWN_ERRORS = [
        'INVALID_PROVIDER_TOKEN', 'DATABASE_NOT_ALLOWED', 'OWNER_NOT_ALLOWED', 'USER_NOT_FOUND', 'PROVIDER_UNAVAILABLE',
    ];

    public function __construct(private readonly Route2 $route, Connection $connection, private $twig = new Environment(new FilesystemLoader(__DIR__ . '/../templates')))
    {
        parent::__construct($connection);
        HttpSession::start();
    }

    /**
     * Keeps where to return to in the session and sends the browser to the provider's authorization endpoint.
     */
    public function get_start(): Response
    {
        // Checked as for the social logins: the browser is sent to this address after sign-in.
        $redirectUri = self::query('redirect_uri');
        $action = self::query('action');
        if (!empty($redirectUri) && !in_array($action, ['signin', 'device'], true)
            && !RedirectUri::check($redirectUri, self::query('parentdb'), self::query('client_id'))) {
            return $this->message('redirect_uri is not allowed');
        }
        $config = self::brokerConfig();
        if ($config === null) {
            return $this->message('OpenID sign-in is not configured on the server');
        }
        // A new provider sign-in ends whatever sign-in this browser session held before.
        $_SESSION = [];
        try {
            $endpoint = $this->validator($config)->metadata()['authorization_endpoint'] ?? null;
        } catch (Throwable $e) {
            return $this->fail($e);
        }
        if (!is_string($endpoint) || $endpoint === '') {
            return $this->message('The OpenID provider has no authorization endpoint');
        }

        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = self::base64Url(random_bytes(32));
        $_SESSION['openid_state'] = $state;
        $_SESSION['openid_nonce'] = $nonce;
        $_SESSION['openid_verifier'] = $verifier;
        $_SESSION['openid_return_query'] = (string)($_SERVER['QUERY_STRING'] ?? '');
        $_SESSION['openid_parent_db'] = self::query('parentdb');
        $_SESSION['openid_redirect_uri'] = $redirectUri;
        $_SESSION['openid_action'] = $action;

        $params = http_build_query([
            'response_type' => 'code',
            'client_id' => $config->brokerClientId,
            'redirect_uri' => self::callbackUrl(),
            'scope' => $config->scope,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
        return $this->redirectResponse($endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $params);
    }

    /**
     * The provider's answer: checks the state, exchanges the code, validates the ID token, then signs in
     * or asks the user to choose a database and role.
     */
    public function get_callback(): Response
    {
        // Only a sign-in this browser started may be ended here; anything else leaves the session alone.
        $attempt = array_key_exists('openid_state', $_SESSION);
        $expectedState = $_SESSION['openid_state'] ?? null;
        $nonce = $_SESSION['openid_nonce'] ?? null;
        $verifier = $_SESSION['openid_verifier'] ?? null;
        // Single use, whatever the outcome.
        unset($_SESSION['openid_state'], $_SESSION['openid_nonce'], $_SESSION['openid_verifier']);

        $config = self::brokerConfig();
        if ($config === null) {
            return $this->message('OpenID sign-in is not configured on the server');
        }
        if (!$attempt) {
            return $this->message('Invalid OAuth state');
        }
        $state = self::query('state');
        if (!is_string($expectedState) || $state === null || !hash_equals($expectedState, $state)
            || !is_string($nonce) || $nonce === '' || !is_string($verifier) || $verifier === '') {
            return $this->abandon('Invalid OAuth state');
        }
        if (self::query('error') !== null) {
            return $this->abandon('The OpenID provider did not sign you in: ' . self::query('error'));
        }
        $code = self::query('code');
        if ($code === null || $code === '') {
            return $this->abandon('Missing authorization code');
        }

        try {
            $http = new Client(['timeout' => 5, 'headers' => ['Accept' => 'application/json']]);
            $validator = $this->validator($config, $http);
            $tokenEndpoint = $validator->metadata()['token_endpoint'] ?? null;
            if (!is_string($tokenEndpoint) || $tokenEndpoint === '') {
                return $this->abandon('The OpenID provider has no token endpoint');
            }
            try {
                $res = $http->request('POST', $tokenEndpoint, ['form_params' => [
                    'grant_type' => 'authorization_code',
                    'client_id' => $config->brokerClientId,
                    'client_secret' => $config->clientSecret,
                    'code' => $code,
                    'redirect_uri' => self::callbackUrl(),
                    'code_verifier' => $verifier,
                ]]);
            } catch (GuzzleException $e) {
                error_log('OpenID sign-in: token request failed: ' . $e->getMessage());
                return $this->abandon('The OpenID provider did not accept the authorization code');
            }
            $idToken = json_decode((string)$res->getBody(), true)['id_token'] ?? null;
            if (!is_string($idToken) || $idToken === '') {
                return $this->abandon('The OpenID provider answered without an ID token');
            }
            $claims = new ProviderClaims($validator->validate($idToken, [$config->brokerClientId], $nonce));
        } catch (Throwable $e) {
            return $this->fail($e);
        }

        $parentDb = $_SESSION['openid_parent_db'] ?? null;
        if (is_string($parentDb) && $parentDb !== '') {
            return $this->finish($claims, $idToken, $parentDb, false);
        }
        $choices = $claims->choices();
        if ($choices === []) {
            return $this->abandon('The provider token does not allow any database');
        }
        if ($choices !== null && count($choices) === 1) {
            return $this->finish($claims, $idToken, $choices[0]['database'], $choices[0]['owner']);
        }

        // The user chooses; only these validated claims decide what may be chosen.
        $_SESSION['openid_claims'] = json_encode($claims->claims);
        $_SESSION['openid_id_token'] = $idToken;
        // The choice form must come from this page: a post without this value is refused.
        $chooseToken = bin2hex(random_bytes(32));
        $_SESSION['openid_choose_token'] = $chooseToken;
        $superuser = $claims->claims->superuser ?? null;
        echo $this->twig->render('header.html.twig');
        echo "<main class='form-signin w-100 m-auto flex-grow-1'>";
        echo $this->twig->render('choose.html.twig', [
            'choices' => $choices,
            'owner_possible' => is_string($superuser) && trim($superuser) !== '',
            'choose_token' => $chooseToken,
        ]);
        echo "</main>";
        echo $this->twig->render('footer.html.twig', []);
        return $this->emptyResponse();
    }

    /**
     * Completes a sign-in that waits for a choice of database and role.
     */
    public function post_choose(): Response
    {
        if (self::brokerConfig() === null) {
            return $this->message('OpenID sign-in is not configured on the server');
        }
        // Only a sign-in this browser left waiting may be ended here; anything else leaves the session alone.
        if (!array_key_exists('openid_claims', $_SESSION)) {
            return $this->message('No sign-in is waiting for a choice. Please sign in again');
        }
        $pending = $_SESSION['openid_claims'];
        $idToken = $_SESSION['openid_id_token'] ?? null;
        $expectedToken = $_SESSION['openid_choose_token'] ?? null;
        unset($_SESSION['openid_claims'], $_SESSION['openid_choose_token']);

        $postedToken = $_POST['choose_token'] ?? null;
        if (!is_string($expectedToken) || $expectedToken === '' || !is_string($postedToken)
            || !hash_equals($expectedToken, $postedToken)) {
            return $this->abandon('The choice did not come from the sign-in page. Please sign in again');
        }
        $claims = is_string($pending) ? json_decode($pending) : null;
        if (!$claims instanceof stdClass || !is_string($idToken) || $idToken === '') {
            return $this->abandon('No sign-in is waiting for a choice. Please sign in again');
        }
        $claims = new ProviderClaims($claims);
        $database = $_POST['database'] ?? null;
        if (!is_string($database) || $database === '') {
            return $this->abandon('Choose a database');
        }
        $owner = filter_var($_POST['owner'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$claims->allows($database, $owner)) {
            return $this->abandon('The provider token does not allow signing in to ' . $database . ($owner ? ' as owner' : ''));
        }
        return $this->finish($claims, $idToken, $database, $owner);
    }

    /**
     * Maps the claims to the GC2 user, sets the session and returns the browser to /auth or /device.
     */
    private function finish(ProviderClaims $claims, string $idToken, string $database, bool $asOwner): Response
    {
        if (!ProviderLogin::isDatabaseName($database)) {
            return $this->abandon($database . ' is not a valid database name');
        }
        try {
            $row = ProviderLogin::login($claims, $database, $asOwner);
            $location = AbstractSocialLogin::returnLocation(
                self::sessionString('openid_action'),
                self::sessionString('openid_return_query') ?? '',
                self::sessionString('openid_redirect_uri'),
            );
            foreach (self::PENDING_KEYS as $key) {
                unset($_SESSION[$key]);
            }
            // A new session id for the signed-in session; the old one is discarded with its data.
            if (!session_regenerate_id(true)) {
                throw new \RuntimeException('The session id could not be renewed');
            }
            SessionModel::setSessionVars($row, 'public');
            $_SESSION['openid_id_token'] = $idToken;
        } catch (Throwable $e) {
            return $this->fail($e);
        }
        return $this->redirectResponse($location);
    }

    /** Ends the sign-in attempt: nothing of it, and nobody signed in, is left in the session. */
    private function abandon(string $message): Response
    {
        $_SESSION = [];
        return $this->message($message);
    }

    /** As abandon(); shows GC2's own messages, logs anything else and shows a fixed text. */
    private function fail(Throwable $e): Response
    {
        if ($e instanceof GC2Exception && in_array($e->getErrorCode(), self::SHOWN_ERRORS, true)) {
            return $this->abandon($e->getMessage());
        }
        error_log('OpenID sign-in failed: ' . $e::class . ': ' . $e->getMessage());
        return $this->abandon('The sign-in could not be completed');
    }

    private function message(string $message): Response
    {
        echo htmlspecialchars($message, ENT_QUOTES);
        return $this->emptyResponse();
    }

    private function validator(ProviderConfig $config, ?Client $http = null): ProviderTokenValidator
    {
        return new ProviderTokenValidator($config, $http ?? new Client(['timeout' => 5]));
    }

    private static function brokerConfig(): ?ProviderConfig
    {
        $config = ProviderConfig::fromApp();
        return $config?->canBroker() ? $config : null;
    }

    private static function callbackUrl(): string
    {
        return rtrim(App::$param['host'], '/') . '/openid/callback';
    }

    private static function query(string $key): ?string
    {
        $value = $_GET[$key] ?? null;
        return is_string($value) ? $value : null;
    }

    private static function sessionString(string $key): ?string
    {
        $value = $_SESSION[$key] ?? null;
        return is_string($value) ? $value : null;
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    // --- Unused REST verbs for these routes -------------------------------

    public function get_index(): Response
    {
        return $this->emptyResponse();
    }

    public function post_index(): Response
    {
        return $this->emptyResponse();
    }

    public function put_index(): Response
    {
        return $this->emptyResponse();
    }

    public function delete_index(): Response
    {
        return $this->emptyResponse();
    }

    public function patch_index(): Response
    {
        return $this->emptyResponse();
    }

    public function validate(): void
    { /* no-op */
    }
}
