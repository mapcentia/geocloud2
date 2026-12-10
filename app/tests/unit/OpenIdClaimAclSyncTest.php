<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\openid\ClaimAclSync;
use Codeception\Test\Unit;

class OpenIdClaimAclSyncTest extends Unit
{
    private const ACL = [
        'groups->editors' => ['__write' => ['public.roads'], '__read' => ['public.lakes'], '__membership' => ['editors_grp']],
        'groups->viewers' => ['__read' => ['public.roads']],
    ];

    private static function claims(array $claims): stdClass
    {
        return json_decode(json_encode($claims));
    }

    public function testPlanIsEmptyWithoutAclOrMatch(): void
    {
        $none = ['grants' => null, 'memberships' => null];
        $this->assertSame($none, ClaimAclSync::plan(null, self::claims(['groups' => ['editors']])));
        $this->assertSame($none, ClaimAclSync::plan(self::ACL, self::claims(['groups' => ['nobody']])));
    }

    public function testPlanGrantsAndMemberships(): void
    {
        $plan = ClaimAclSync::plan(self::ACL, self::claims(['groups' => ['editors']]));
        // Sorted by relation, as ClaimAcl::allTablePermissions() returns them.
        $this->assertSame(['public.lakes' => 'read', 'public.roads' => 'write'], $plan['grants']);
        $this->assertSame(['editors_grp'], $plan['memberships']);
    }

    public function testPlanLeavesUserGroupWhenNoMembershipKeyMatches(): void
    {
        $plan = ClaimAclSync::plan(self::ACL, self::claims(['groups' => ['viewers']]));
        $this->assertSame(['public.roads' => 'read'], $plan['grants']);
        $this->assertNull($plan['memberships']);
    }

    public function testAclForUnknownDatabaseIsNull(): void
    {
        $this->assertNull(ClaimAclSync::aclFor('no_such_database_' . uniqid()));
    }
}
