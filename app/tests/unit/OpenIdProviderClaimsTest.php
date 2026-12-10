<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\exceptions\GC2Exception;
use app\inc\openid\ProviderClaims;
use Codeception\Test\Unit;

class OpenIdProviderClaimsTest extends Unit
{
    private function c(array $claims): ProviderClaims
    {
        return new ProviderClaims(json_decode(json_encode((object)$claims)));
    }

    public function testLoginRefusesAStringThatIsNotADatabaseName(): void
    {
        $this->assertTrue(\app\inc\openid\ProviderLogin::isDatabaseName('kc_owner-1'));
        foreach (['kc.db', 'kc/db', 'kc db', "kc\n", ''] as $database) {
            $this->assertFalse(\app\inc\openid\ProviderLogin::isDatabaseName($database));
            try {
                \app\inc\openid\ProviderLogin::login($this->c(['database' => '*', 'preferred_username' => 'u']), $database, false);
                $this->fail('Expected DATABASE_NOT_ALLOWED');
            } catch (GC2Exception $e) {
                $this->assertSame('DATABASE_NOT_ALLOWED', $e->getErrorCode());
                $this->assertSame(400, $e->getCode());
            }
        }
    }

    public function testDatabaseListWithoutOwner(): void
    {
        $p = $this->c(['database' => 'a, b', 'preferred_username' => 'u']);
        $this->assertTrue($p->allows('b', false));
        $this->assertFalse($p->allows('c', false));
        $this->assertFalse($p->allows('a', true));
        $this->assertSame([['database' => 'a', 'owner' => false], ['database' => 'b', 'owner' => false]], $p->choices());
    }

    public function testOwnerOnOneOfTheDatabases(): void
    {
        $p = $this->c(['database' => 'a,b', 'superuser' => 'b']);
        $this->assertTrue($p->allows('b', true));
        $this->assertFalse($p->allows('a', true));
        $this->assertSame([['database' => 'a', 'owner' => false], ['database' => 'b', 'owner' => false], ['database' => 'b', 'owner' => true]], $p->choices());
    }

    public function testSuperuserNeverWidensTheDatabaseClaim(): void
    {
        $this->assertFalse($this->c(['database' => 'a', 'superuser' => 'z'])->allows('z', true));
        $this->assertFalse($this->c(['database' => 'a', 'superuser' => '*'])->allows('z', true));
        $this->assertTrue($this->c(['database' => 'a', 'superuser' => '*'])->allows('a', true));
    }

    public function testAnyDatabase(): void
    {
        $p = $this->c(['database' => '*', 'superuser' => 'a']);
        $this->assertNull($p->choices());
        $this->assertTrue($p->allows('whatever', false));
        $this->assertTrue($p->ownerAllowedFor('a'));
        $this->assertFalse($p->ownerAllowedFor('b'));
    }

    public function testUnusableDatabaseClaimAllowsNothing(): void
    {
        foreach ([[], ['database' => ''], ['database' => null], ['database' => ['a']], ['database' => 5]] as $claims) {
            $p = $this->c($claims);
            $this->assertFalse($p->allows('a', false));
            $this->assertSame([], $p->choices());
        }
    }

    public function testPropertiesOnlyAsObject(): void
    {
        $this->assertEquals((object)['org' => 'acme'], $this->c(['gc2_properties' => ['org' => 'acme']])->properties());
        foreach (['text', ['a', 'b'], 7, null, true] as $v) {
            $this->assertNull($this->c(['gc2_properties' => $v])->properties());
        }
        $this->assertNull($this->c([])->properties());
    }

    public function testUsernameAndEmail(): void
    {
        $this->assertSame('u', $this->c(['preferred_username' => 'u', 'email' => 'u@x.dk'])->username());
        $this->assertNull($this->c(['preferred_username' => 'u'])->email());
    }

    public function testMissingUsernameThrows(): void
    {
        $this->expectException(GC2Exception::class);
        $this->c(['email' => 'u@x.dk'])->username();
    }
}
