<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\models\Classification;
use Codeception\Test\Unit;

/**
 * The one class a freshly imported layer gets, so that it draws at all
 * (Classification::defaultClass).
 */
class ClassificationDefaultClassTest extends Unit
{
    private const string HEX = '/^#[0-9A-F]{6}$/';

    public function testPointIsACircleOfSizeTenInAColour(): void
    {
        foreach (['POINT', 'MULTIPOINT', 'point'] as $type) {
            $class = Classification::defaultClass($type, 'Trees');
            $this->assertSame('Trees', $class['name']);
            $this->assertCount(1, $class['styles']);
            $style = $class['styles'][0];
            $this->assertSame('circle', $style['symbol'], $type);
            $this->assertSame(10, $style['size'], $type);
            $this->assertMatchesRegularExpression(self::HEX, $style['color'], $type);
            $this->assertArrayNotHasKey('outlinecolor', $style);
        }
    }

    public function testPolygonHasAFillAndAnOutlineColour(): void
    {
        foreach (['POLYGON', 'MULTIPOLYGON'] as $type) {
            $style = Classification::defaultClass($type, 'Lots')['styles'][0];
            $this->assertMatchesRegularExpression(self::HEX, $style['color'], $type);
            $this->assertMatchesRegularExpression(self::HEX, $style['outlinecolor'], $type);
            $this->assertArrayNotHasKey('symbol', $style);
        }
    }

    public function testPolygonColoursAreDrawnIndependently(): void
    {
        $differs = false;
        for ($i = 0; $i < 20 && !$differs; $i++) {
            $style = Classification::defaultClass('POLYGON', 'Lots')['styles'][0];
            $differs = $style['color'] !== $style['outlinecolor'];
        }
        $this->assertTrue($differs, 'fill and outline are two colours, not one used twice');
    }

    public function testLineIsOneWideInAColour(): void
    {
        foreach (['LINESTRING', 'MULTILINESTRING', 'LINE'] as $type) {
            $style = Classification::defaultClass($type, 'Roads')['styles'][0];
            $this->assertSame(1, $style['width'], $type);
            $this->assertMatchesRegularExpression(self::HEX, $style['color'], $type);
            $this->assertArrayNotHasKey('symbol', $style);
            $this->assertArrayNotHasKey('outlinecolor', $style);
        }
    }

    public function testColoursAreRandom(): void
    {
        $colours = [];
        for ($i = 0; $i < 10; $i++) {
            $colours[] = Classification::defaultClass('POINT', 'Trees')['styles'][0]['color'];
        }
        $this->assertGreaterThan(1, count(array_unique($colours)));
    }

    /** A layer of mixed or unknown geometry has no one way to be drawn; it gets no class. */
    public function testOtherGeometryGetsNoClass(): void
    {
        foreach (['GEOMETRY', 'GEOMETRYCOLLECTION', 'RASTER', ''] as $type) {
            $this->assertNull(Classification::defaultClass($type, 'Mixed'), $type);
        }
    }
}
