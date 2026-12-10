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
use app\models\Layer;
use app\models\User;
use Codeception\Test\Unit;

class OpenIdClaimAclSyncTest extends Unit
{
    private const TEST_DATABASE = 'oidcacl_test';
    private const TEST_SUB_USER = 'oidcacl_sub';

    private bool $hadSession = false;
    private mixed $previousSession = null;

    protected function _before(): void
    {
        // User::createUser() records the new user in the session array; there is no session in a unit test.
        $this->hadSession = isset($_SESSION);
        $this->previousSession = $_SESSION ?? null;
        $_SESSION ??= [];
    }

    protected function _after(): void
    {
        if ($this->hadSession) {
            $_SESSION = $this->previousSession;
        } else {
            unset($_SESSION);
        }
    }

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
     * Against Postgres, on one fixed test database (oidcacl_test) with a sub-user, created when missing and
     * reused by later runs; nothing is dropped. A relation that does not exist is skipped without a warning
     * (Codeception turns warnings into errors), and the other grants of the plan are still set.
     */
    public function testApplySkipsAMissingRelationAndSetsTheOthers(): void
    {
        Cache::setInstance();
        try {
            new Model(new Connection())->execQuery('SELECT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('Postgres not reachable: ' . $e->getMessage());
        }
        $database = self::TEST_DATABASE;
        $subUser = self::TEST_SUB_USER;
        $users = new User(parentDb: $database);

        if (!self::rowExists($users, 'SELECT 1 FROM users WHERE screenname = :db AND parentdb IS NULL', [':db' => $database])) {
            $users->createUser(['name' => $database, 'email' => "$database@example.com", 'password' => 'A1abcabcabc', 'subuser' => false]);
        }
        $model = new Model(new Connection(database: $database));
        foreach (['roads', 'lakes'] as $table) {
            $model->execQuery("CREATE TABLE IF NOT EXISTS public.$table (gid serial PRIMARY KEY, the_geom geometry(Point, 4326))");
            $key = "public.$table.the_geom";
            if (!self::rowExists($model, 'SELECT 1 FROM settings.geometry_columns_join WHERE _key_ = :key', [':key' => $key])) {
                $res = $model->prepare('INSERT INTO settings.geometry_columns_join (_key_) VALUES (:key)');
                $model->execute($res, [':key' => $key]);
            }
        }
        if (!self::rowExists($users, 'SELECT 1 FROM users WHERE screenname = :user AND parentdb = :db', [':user' => $subUser, ':db' => $database])) {
            $users->createUser(['name' => $subUser, 'email' => "$subUser-$database@example.com", 'password' => 'A1abcabcabc', 'parentdb' => $database, 'subuser' => true]);
        }
        // Known starting state on every run: write on everything, so the assertions see apply's changes.
        new Layer(connection: new Connection(database: $database))->setPrivilegesOnAll($subUser, 'write');

        ClaimAclSync::apply($database, $subUser, ['grants' => ['public.lakes' => 'read', 'public.missing' => 'read', 'public.roads' => 'write'], 'memberships' => null]);

        $res = $model->prepare("SELECT _key_, privileges->>:subuser AS privilege FROM settings.geometry_columns_join WHERE _key_ IN ('public.lakes.the_geom', 'public.roads.the_geom') ORDER BY _key_");
        $model->execute($res, ['subuser' => $subUser]);
        $this->assertSame(
            [['_key_' => 'public.lakes.the_geom', 'privilege' => 'read'], ['_key_' => 'public.roads.the_geom', 'privilege' => 'write']],
            $model->fetchAll($res, 'assoc'),
        );
    }

    private static function rowExists(Model $model, string $sql, array $params): bool
    {
        $res = $model->prepare($sql);
        $model->execute($res, $params);
        return $model->fetchRow($res) !== null;
    }

    public function testAclForUnknownDatabaseIsNull(): void
    {
        $this->assertNull(ClaimAclSync::aclFor('no_such_database_' . uniqid()));
    }
}
