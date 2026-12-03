<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\opensearch\AliasSwitch;

/**
 * The names and the alias actions of a search job's "build beside, then switch"
 * (docs/superpowers/specs/2026-12-03-search-index-jobs-design.md, section 4).
 */
class AliasSwitchTest extends \Codeception\Test\Unit
{
    public function testSearchName(): void
    {
        $this->assertSame('db_s_t', AliasSwitch::searchName('db', 's', 't'));
    }

    public function testBuildIndexName(): void
    {
        $this->assertSame('db_s_t__b100', AliasSwitch::buildIndexName('db_s_t', 100, fn() => false));
    }

    /** A job queued again in the same second as a failed one must not reuse a leftover index. */
    public function testBuildIndexNameAvoidsExistingIndex(): void
    {
        $taken = ['db_s_t__b100', 'db_s_t__b101'];
        $this->assertSame('db_s_t__b102',
            AliasSwitch::buildIndexName('db_s_t', 100, fn($n) => in_array($n, $taken, true)));
    }

    public function testActionsForFirstBuild(): void
    {
        $this->assertSame(
            [['add' => ['index' => 'db_s_t__b2', 'alias' => 'db_s_t']]],
            AliasSwitch::actions('db_s_t', 'db_s_t__b2', [], false));
    }

    /** An index built by PUT or by v2 carries the search name itself: it goes in the same step. */
    public function testActionsTakeOverConcreteIndex(): void
    {
        $this->assertSame([
            ['remove_index' => ['index' => 'db_s_t']],
            ['add' => ['index' => 'db_s_t__b2', 'alias' => 'db_s_t']],
        ], AliasSwitch::actions('db_s_t', 'db_s_t__b2', [], true));
    }

    public function testActionsReplacePreviousBuild(): void
    {
        $this->assertSame([
            ['remove' => ['index' => 'db_s_t__b1', 'alias' => 'db_s_t']],
            ['add' => ['index' => 'db_s_t__b2', 'alias' => 'db_s_t']],
        ], AliasSwitch::actions('db_s_t', 'db_s_t__b2', ['db_s_t__b1'], false));
    }
}
