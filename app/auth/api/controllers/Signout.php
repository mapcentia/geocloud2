<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2025 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\auth\api\controllers;

use app\api\v4\AbstractApi;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\RedirectResponse;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\conf\App;
use app\inc\Connection;
use app\inc\Input;
use app\inc\openid\ProviderConfig;
use app\inc\openid\ProviderTokenValidator;
use app\inc\RedirectUri;
use app\inc\Route2;
use app\inc\Session;
use GuzzleHttp\Client;
use Throwable;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;


/**
 * /signout ends the GC2 session and sends the browser to a validated redirect_uri. A session signed in
 * through the OpenID provider (openid_id_token) is also ended at the provider (RP-initiated logout):
 * the browser goes to the provider's end_session_endpoint, which returns it to /signout/done, which
 * sends it on to the redirect_uri kept in a fresh session.
 */
#[AcceptableMethods(['GET', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'signout/(done)', scope: Scope::PUBLIC)]
class Signout extends AbstractApi
{
    public function __construct(private readonly Route2 $route, Connection $connection, private $twig = new Environment(new FilesystemLoader(__DIR__ . '/../templates')))
    {
        parent::__construct($connection);
    }

    public function get_index(): Response
    {
        $encoded = Input::get('redirect_uri');
        // Default to the app root so a sign-out without redirect_uri still redirects
        // cleanly instead of passing null to redirectResponse().
        $r = $encoded ? urldecode($encoded) : '/';
        // Sign-out has no client in its request, so any redirect URI registered on
        // a client in the signed-in user's database counts. Looked up before the
        // session is destroyed; an unknown address falls back to the app root.
        Session::start();
        if ($r !== '/' && !RedirectUri::check($r, $_SESSION['parentdb'] ?? null, null)) {
            $r = '/';
        }
        $idToken = $_SESSION['openid_id_token'] ?? null;
        (new \app\models\Session())->stop();
        if (is_string($idToken) && $idToken !== '') {
            $endpoint = self::providerLogoutEndpoint();
            if ($endpoint !== null) {
                // A fresh session (new id) that only remembers where to go after the provider.
                $state = bin2hex(random_bytes(16));
                session_id(session_create_id());
                Session::start();
                $_SESSION['signout_return'] = $r;
                $_SESSION['signout_state'] = $state;
                $params = http_build_query([
                    'id_token_hint' => $idToken,
                    'post_logout_redirect_uri' => rtrim(App::$param['host'], '/') . '/signout/done',
                    'state' => $state,
                ]);
                return $this->redirectResponse($endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $params);
            }
        }
        return $this->redirectResponse(location: $r);
    }

    /**
     * The provider returns the browser here after its own sign-out. Sends it on to the address /signout
     * kept, when the state matches; else to the app root. Touches nothing in the session but its own keys.
     */
    public function get_done(): Response
    {
        Session::start();
        $expected = $_SESSION['signout_state'] ?? null;
        $return = $_SESSION['signout_return'] ?? null;
        unset($_SESSION['signout_state'], $_SESSION['signout_return']);
        $state = $_GET['state'] ?? null;
        if (is_string($expected) && $expected !== '' && is_string($state) && hash_equals($expected, $state)
            && is_string($return) && $return !== '') {
            return $this->redirectResponse(location: $return);
        }
        return $this->redirectResponse(location: '/');
    }

    /**
     * The provider's end_session_endpoint, else openIdConfig.logoutUri; null when there is neither, or
     * the provider cannot be reached (the user is then signed out locally only).
     */
    private static function providerLogoutEndpoint(): ?string
    {
        $config = ProviderConfig::fromApp();
        if ($config === null) {
            return null;
        }
        try {
            $endpoint = (new ProviderTokenValidator($config, new Client(['timeout' => 5])))->metadata()['end_session_endpoint'] ?? null;
        } catch (Throwable $e) {
            error_log('OpenID sign-out: provider metadata unavailable: ' . $e->getMessage());
            return null;
        }
        if (is_string($endpoint) && $endpoint !== '') {
            return $endpoint;
        }
        return $config->logoutUri;
    }

    public function post_index(): Response
    {
        // TODO: Implement get_index() method.
    }

    public function put_index(): Response
    {
        // TODO: Implement put_index() method.
    }

    public function delete_index(): Response
    {
        // TODO: Implement delete_index() method.
    }

    public function validate(): void
    {
        // TODO: Implement validate() method.
    }

    public function patch_index(): Response
    {
        // TODO: Implement patch_index() method.
    }
}