<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\inc\Cache;
use app\inc\Connection;
use app\inc\Model;
use app\inc\openid\ClaimAclSync;
use app\models\User;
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

    public function testPlanClearsUserGroupWhenAMatchingKeyHasNoMembership(): void
    {
        $plan = ClaimAclSync::plan(self::ACL, self::claims(['groups' => ['viewers']]));
        $this->assertSame(['public.roads' => 'read'], $plan['grants']);
        // As v2: a matching key governs the user group even without __membership.
        // An empty list means "clear usergroup", unlike null, which leaves it untouched.
        $this->assertSame([], $plan['memberships']);
    }

    public function testPlanLeavesUserGroupWhenNoKeyMatches(): void
    {
        $plan = ClaimAclSync::plan(self::ACL, self::claims(['groups' => ['nobody'], 'roles' => ['editors']]));
        $this->assertNull($plan['memberships']);
    }

    /**
     * Against Postgres: creates its own database (left in place, as the api Cests do). A relation that does
     * not exist is skipped without a warning (Codeception turns warnings into errors), and the other
     * grants of the plan are still set.
     */
    public function testApplySkipsAMissingRelationAndSetsTheOthers(): void
    {
        Cache::setInstance();
        $id = 'oidcacl' . bin2hex(random_bytes(4));
        try {
            new Model(new Connection())->execQuery('SELECT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('Postgres not reachable: ' . $e->getMessage());
        }
        // User::createUser() records the new user in the session array; there is no session in a unit test.
        $_SESSION ??= [];
        $database = new User()->createUser(['name' => $id, 'email' => "$id@example.com", 'password' => 'A1abcabcabc', 'subuser' => false])['data']['screenname'];
        $model = new Model(new Connection(database: $database));
        foreach (['roads', 'lakes'] as $table) {
            $model->execQuery("CREATE TABLE public.$table (gid serial PRIMARY KEY, the_geom geometry(Point, 4326))");
            $model->execQuery("INSERT INTO settings.geometry_columns_join (_key_) VALUES ('public.$table.the_geom')");
        }
        $subUser = new User(parentDb: $database)->createUser(['name' => 'aclsub', 'email' => "aclsub-$id@example.com", 'password' => 'A1abcabcabc', 'parentdb' => $database, 'subuser' => true])['data']['screenname'];

        ClaimAclSync::apply($database, $subUser, ['grants' => ['public.lakes' => 'read', 'public.missing' => 'read', 'public.roads' => 'write'], 'memberships' => null]);

        $res = $model->prepare("SELECT _key_, privileges->>:subuser AS privilege FROM settings.geometry_columns_join WHERE _key_ LIKE 'public.%.the_geom' ORDER BY _key_");
        $model->execute($res, ['subuser' => $subUser]);
        $this->assertSame(
            [['_key_' => 'public.lakes.the_geom', 'privilege' => 'read'], ['_key_' => 'public.roads.the_geom', 'privilege' => 'write']],
            $model->fetchAll($res, 'assoc'),
        );
    }

    public function testAclForUnknownDatabaseIsNull(): void
    {
        $this->assertNull(ClaimAclSync::aclFor('no_such_database_' . uniqid()));
    }
}
