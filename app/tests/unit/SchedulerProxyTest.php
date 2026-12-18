<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\SchedulerProxy;
use Codeception\Test\Unit;

/**
 * SchedulerProxy — which scheduler source hosts are fetched through the
 * configured forward proxy (gc2scheduler.proxy), and which stay direct.
 */
class SchedulerProxyTest extends Unit
{
    protected UnitTester $tester;

    private const PROXY = 'http://user:secret@proxy.example.dk:3128';

    public function testNoConfigMeansDirect(): void
    {
        $this->assertNull(SchedulerProxy::fromConfig(null)->forUrl('https://wfs.example.dk/ows'));
        $this->assertNull(SchedulerProxy::fromConfig([])->forUrl('https://wfs.example.dk/ows'));
        $this->assertNull(SchedulerProxy::fromConfig('nonsense')->forUrl('https://wfs.example.dk/ows'));
    }

    public function testUrlWithoutHostsOrHostsWithoutUrlMeansDirect(): void
    {
        $this->assertNull(SchedulerProxy::fromConfig(['url' => self::PROXY])->forUrl('https://wfs.example.dk/'));
        $this->assertNull(SchedulerProxy::fromConfig(['hosts' => ['wfs.example.dk']])->forUrl('https://wfs.example.dk/'));
        $this->assertNull(SchedulerProxy::fromConfig(['url' => '  ', 'hosts' => ['*']])->forUrl('https://wfs.example.dk/'));
    }

    public function testExactHostMatchesOnlyThatHost(): void
    {
        $p = SchedulerProxy::fromConfig(['url' => self::PROXY, 'hosts' => ['wfs.example.dk']]);
        $this->assertSame(self::PROXY, $p->forUrl('https://wfs.example.dk/ows?service=WFS'));
        $this->assertSame(self::PROXY, $p->forUrl('http://WFS.Example.DK:8080/ows'));
        $this->assertNull($p->forUrl('https://example.dk/ows'));
        $this->assertNull($p->forUrl('https://a.wfs.example.dk/ows'));
        $this->assertNull($p->forUrl('https://wfs.example.dk.evil.com/ows'));
        $this->assertNull($p->forUrl('https://evil.com/?u=wfs.example.dk'));
    }

    public function testWildcardMatchesSubdomainsNotTheApex(): void
    {
        $p = SchedulerProxy::fromConfig(['url' => self::PROXY, 'hosts' => ['*.Kommune.dk']]);
        $this->assertSame(self::PROXY, $p->forUrl('https://gis.kommune.dk/x.zip'));
        $this->assertSame(self::PROXY, $p->forUrl('https://a.b.kommune.dk/x.zip'));
        $this->assertNull($p->forUrl('https://kommune.dk/x.zip'));
        $this->assertNull($p->forUrl('https://notkommune.dk/x.zip'));
    }

    public function testStarMatchesEveryHost(): void
    {
        $p = SchedulerProxy::fromConfig(['url' => self::PROXY, 'hosts' => ['*']]);
        $this->assertSame(self::PROXY, $p->forUrl('https://anything.example.org/data.geojson'));
    }

    public function testUrlWithoutAHostIsDirect(): void
    {
        $p = SchedulerProxy::fromConfig(['url' => self::PROXY, 'hosts' => ['*']]);
        $this->assertNull($p->forUrl('/local/file.shp'));
        $this->assertNull($p->forUrl(''));
    }

    public function testNonStringHostEntriesAreIgnored(): void
    {
        $p = SchedulerProxy::fromConfig(['url' => self::PROXY, 'hosts' => [null, 5, '', ' wfs.example.dk ']]);
        $this->assertSame(self::PROXY, $p->forUrl('https://wfs.example.dk/'));
        $this->assertNull($p->forUrl('https://other.example.dk/'));
    }

    public function testRedactStripsCredentials(): void
    {
        $this->assertSame('http://proxy.example.dk:3128', SchedulerProxy::redact(self::PROXY));
        $this->assertSame('http://proxy.example.dk:3128', SchedulerProxy::redact('http://proxy.example.dk:3128'));
        $this->assertSame('proxy.example.dk:3128', SchedulerProxy::redact('user:secret@proxy.example.dk:3128'));
    }
}
