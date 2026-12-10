<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\inc\openid;

use app\conf\App;

/**
 * The external OpenID provider (e.g. Keycloak) as configured in App::$param['openIdConfig'].
 */
final readonly class ProviderConfig
{
    /**
     * @param string $clientId the client the browser-side v2 login uses (public at the provider)
     * @param string|null $clientSecret secret of the broker client
     * @param string[] $trustedClientIds further provider clients whose tokens the token-exchange grant accepts
     * @param string $brokerClientId the client GC2's own sign-in page uses; the same as $clientId unless configured
     */
    public function __construct(
        public string  $clientId,
        public ?string $clientSecret,
        public string  $metaDataUri,
        public string  $scope = 'openid email profile',
        public string  $label = 'OpenID',
        public array   $trustedClientIds = [],
        public ?string $logoutUri = null,
        string         $brokerClientId = '',
    )
    {
        $this->brokerClientId = $brokerClientId !== '' ? $brokerClientId : $clientId;
    }

    public string $brokerClientId;

    /**
     * @param array|null $param defaults to App::$param
     */
    public static function fromApp(?array $param = null): ?self
    {
        $param ??= App::$param;
        $c = $param['openIdConfig'] ?? null;
        if (!is_array($c) || empty($c['clientId']) || empty($c['metaDataUri'])) {
            return null;
        }
        return new self(
            clientId: (string)$c['clientId'],
            clientSecret: isset($c['clientSecret']) ? (string)$c['clientSecret'] : null,
            metaDataUri: (string)$c['metaDataUri'],
            scope: !empty($c['scope']) ? (string)$c['scope'] : 'openid email profile',
            label: !empty($c['label']) ? (string)$c['label'] : 'OpenID',
            trustedClientIds: array_values(array_map('strval', (array)($c['trustedClientIds'] ?? []))),
            logoutUri: !empty($c['logoutUri']) ? (string)$c['logoutUri'] : null,
            brokerClientId: !empty($c['brokerClientId']) ? (string)$c['brokerClientId'] : '',
        );
    }

    /** True when the server holds a client secret and can run the code flow itself. */
    public function canBroker(): bool
    {
        return $this->clientSecret !== null && $this->clientSecret !== '';
    }

    /** @return string[] provider clients whose tokens may be exchanged */
    public function exchangeClients(): array
    {
        return array_values(array_unique([$this->clientId, $this->brokerClientId, ...$this->trustedClientIds]));
    }
}
