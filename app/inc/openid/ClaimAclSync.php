<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\inc\openid;

use app\conf\App;
use app\exceptions\GC2Exception;
use app\inc\ClaimAcl;
use app\inc\Connection;
use app\models\Layer;
use app\models\Table;
use app\models\User;
use stdClass;

/**
 * Sets a sub-user's layer privileges and user group from the provider's claims through
 * app/conf/claim_acl.json (keyed by database). Grants and memberships are decided independently;
 * a part that no claim matches is left untouched. Geofence rules (__rules) are not handled.
 */
final class ClaimAclSync
{
    /**
     * @param array|null $aclForDatabase the database's entry of claim_acl.json
     * @return array{grants: array<string, 'read'|'write'>|null, memberships: string[]|null}
     *   grants: null when there is no ACL or no claim matches; otherwise relation => read|write.
     *   memberships: null when no claim matches any key; otherwise the merged __membership lists of the
     *   matching keys (an empty list clears usergroup).
     */
    public static function plan(?array $aclForDatabase, stdClass $claims): array
    {
        if (empty($aclForDatabase)) {
            return ['grants' => null, 'memberships' => null];
        }
        $claimAcl = new ClaimAcl($aclForDatabase);

        $grants = null;
        $permissions = $claimAcl->allTablePermissions($claims);
        if (is_array($permissions)) {
            $grants = [];
            foreach ($permissions as $relation => $permission) {
                $privilege = !empty($permission['write']) ? 'write' : (!empty($permission['read']) ? 'read' : null);
                if ($privilege !== null) {
                    $grants[$relation] = $privilege;
                }
            }
        }

        // As Session::startWithToken(): any matching key governs the user group; the groups are the
        // merged __membership lists of the matching keys, and an empty list clears usergroup.
        $memberships = null;
        $membershipKeys = $claimAcl->allMembershipKeys($claims);
        if ($membershipKeys) {
            $memberships = [];
            foreach ($membershipKeys as $key) {
                if (!empty($aclForDatabase[$key]['__membership'])) {
                    $memberships = array_merge($memberships, $aclForDatabase[$key]['__membership']);
                }
            }
        }

        return ['grants' => $grants, 'memberships' => $memberships];
    }

    /**
     * Applies a plan to a sub-user. Non-null grants: every privilege of the sub-user is set to
     * `none`, then the planned ones are set. Non-null memberships: usergroup is replaced.
     *
     * @param array{grants: array<string, string>|null, memberships: string[]|null} $plan
     * @throws GC2Exception
     */
    public static function apply(string $database, string $subUser, array $plan): void
    {
        $connection = new Connection(database: $database);

        if (is_array($plan['grants'] ?? null)) {
            $layer = new Layer(connection: $connection);
            $table = new Table(table: 'settings.geometry_columns_join', connection: $connection);
            $table->withTransaction(function () use ($layer, $table, $subUser, $plan, $database): void {
                $layer->setPrivilegesOnAll($subUser, 'none');
                foreach ($plan['grants'] as $relation => $privilege) {
                    $grant = new stdClass();
                    $grant->_key_ = $relation;
                    $grant->privileges = $privilege;
                    $grant->subuser = $subUser;
                    try {
                        $layer->updatePrivileges($grant, $table);
                    } catch (GC2Exception $e) {
                        // The relation does not exist (or has no geometry column): skip it.
                        error_log("claim_acl.json: could not grant $privilege on $relation in $database: " . $e->getMessage());
                    }
                }
            });
        }

        if (is_array($plan['memberships'] ?? null)) {
            $user = new User(userId: $subUser, parentDb: $database, connection: $connection);
            $defaultUser = self::isDefaultUser($user, $subUser, $database);
            $user->updateUser([
                'user' => $subUser,
                'parentdb' => $database,
                'usergroup' => $plan['memberships'] ?: null,
                'default_user' => $defaultUser,
            ]);
        }
    }

    /**
     * The database's entry of app/conf/claim_acl.json; null when the file or the entry is missing.
     */
    public static function aclFor(string $database): ?array
    {
        $file = App::$param['path'] . '/app/conf/claim_acl.json';
        if (!is_file($file)) {
            return null;
        }
        $json = @file_get_contents($file);
        if ($json === false) {
            error_log('claim_acl.json could not be read');
            return null;
        }
        $acl = json_decode($json, true);
        if (!is_array($acl)) {
            error_log('claim_acl.json is not a JSON object: ' . json_last_error_msg());
            return null;
        }
        $entry = $acl[$database] ?? null;
        return is_array($entry) && $entry !== [] ? $entry : null;
    }

    /** updateUser() always writes default_user, so pass the current value along to keep it. */
    private static function isDefaultUser(User $user, string $screenName, ?string $parentDb): bool
    {
        $sql = $parentDb === null
            ? 'SELECT default_user FROM users WHERE screenname = :screenname AND parentdb IS NULL'
            : 'SELECT default_user FROM users WHERE screenname = :screenname AND parentdb = :parentdb';
        $params = [':screenname' => $screenName];
        if ($parentDb !== null) {
            $params[':parentdb'] = $parentDb;
        }
        $res = $user->prepare($sql);
        $user->execute($res, $params);
        $row = $user->fetchRow($res);
        return filter_var($row['default_user'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
