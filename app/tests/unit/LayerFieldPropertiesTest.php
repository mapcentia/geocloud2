<?php

use app\models\Layer;
use Codeception\Test\Unit;

/**
 * Layer::decodeFieldProperties(): a column's stored "properties" in the forms the old GUI
 * leaves behind.
 */
class LayerFieldPropertiesTest extends Unit
{
    public function testAllValuesIsKeptAsItIs(): void
    {
        $this->assertSame('*', Layer::decodeFieldProperties('*'));
        $this->assertSame('*', Layer::decodeFieldProperties(' * '));
    }

    public function testJsonIsDecoded(): void
    {
        $this->assertSame(['a', 'b'], Layer::decodeFieldProperties('["a","b"]'));
        $this->assertSame(['Label' => 'v'], Layer::decodeFieldProperties('{"Label":"v"}'));
        $this->assertSame([], Layer::decodeFieldProperties('[]'));
    }

    public function testJsonWithSingleQuotesIsDecoded(): void
    {
        $this->assertSame(['_rel' => 'public.kinds', '_value' => 'id'], Layer::decodeFieldProperties("{'_rel':'public.kinds','_value':'id'}"));
    }

    public function testAnythingElseIsNull(): void
    {
        foreach ([null, '', '  ', 'null', 'abc', '5', '"text"', 5] as $stored) {
            $this->assertNull(Layer::decodeFieldProperties($stored), var_export($stored, true));
        }
    }
}
