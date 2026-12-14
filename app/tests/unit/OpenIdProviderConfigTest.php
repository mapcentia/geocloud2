<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\openid\ProviderConfig;
use Codeception\Test\Unit;

class OpenIdProviderConfigTest extends Unit
{
    public function testMissingOrIncompleteConfigGivesNull(): void
    {
        $this->assertNull(ProviderConfig::fromApp([]));
        $this->assertNull(ProviderConfig::fromApp(['openIdConfig' => ['clientId' => 'gc2']]));
    }

    public function testDefaults(): void
    {
        $c = ProviderConfig::fromApp(['openIdConfig' => ['clientId' => 'gc2', 'metaDataUri' => 'https://idp/.well-known/openid-configuration']]);
        $this->assertSame('openid email profile', $c->scope);
        $this->assertSame('OpenID', $c->label);
        $this->assertFalse($c->canBroker());
        $this->assertSame(['gc2'], $c->exchangeClients());
    }

    public function testSecretEnablesBrokerAndTrustedClientsJoinExchange(): void
    {
        $c = ProviderConfig::fromApp(['openIdConfig' => ['clientId' => 'gc2', 'metaDataUri' => 'x', 'clientSecret' => 's', 'trustedClientIds' => ['portal']]]);
        $this->assertTrue($c->canBroker());
        $this->assertSame(['gc2', 'portal'], $c->exchangeClients());
    }

    public function testBrokerClientDefaultsToTheClientId(): void
    {
        $c = ProviderConfig::fromApp(['openIdConfig' => ['clientId' => 'gc2', 'metaDataUri' => 'x', 'clientSecret' => 's']]);
        $this->assertSame('gc2', $c->brokerClientId);
        $this->assertSame(['gc2'], $c->exchangeClients());
    }

    public function testASeparateBrokerClientLeavesTheClientIdAlone(): void
    {
        $c = ProviderConfig::fromApp(['openIdConfig' => [
            'clientId' => 'gc2', 'brokerClientId' => 'gc2-broker', 'metaDataUri' => 'x', 'clientSecret' => 's', 'trustedClientIds' => ['vidi', 'gc2'],
        ]]);
        $this->assertSame('gc2', $c->clientId);
        $this->assertSame('gc2-broker', $c->brokerClientId);
        $this->assertTrue($c->canBroker());
        $this->assertSame(['gc2', 'gc2-broker', 'vidi'], $c->exchangeClients());
    }
}
