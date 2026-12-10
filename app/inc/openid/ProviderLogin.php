<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\inc\openid;

use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Model;
use app\models\User;

/**
 * Turns the validated claims of a provider token into a GC2 user: the database owner account, or a
 * sub-user of the database that is created at its first login. Stores `gc2_properties` on the row and,
 * for a sub-user, sets privileges and user group from claim_acl.json.
 *
 * Shared by the token-exchange grant and the browser sign-in. Starts no session.
 */
final class ProviderLogin
{
    /** A database name as GC2 makes them; anything else is refused before it reaches a connection. */
    private const DATABASE_NAME = '/^[A-Za-z0-9_\-]+\z/';

    public static function isDatabaseName(string $database): bool
    {
        return preg_match(self::DATABASE_NAME, $database) === 1;
    }

    /**
     * @return array the users row (SELECT * FROM users) after creation, properties and ACL sync
     * @throws GC2Exception DATABASE_NOT_ALLOWED (400, also for a name that is not a database name),
     *   OWNER_NOT_ALLOWED (400), USER_NOT_FOUND (404), INVALID_PROVIDER_TOKEN (400) when a new sub-user
     *   cannot be created from the claims
     */
    public static function login(ProviderClaims $claims, string $database, bool $asOwner): array
    {
        if (!self::isDatabaseName($database)) {
            throw new GC2Exception('The database name is not valid', 400, null, 'DATABASE_NOT_ALLOWED');
        }
        if (!$claims->allows($database, false)) {
            throw new GC2Exception("The provider token does not allow the database $database", 400, null, 'DATABASE_NOT_ALLOWED');
        }
        if ($asOwner && !$claims->allows($database, true)) {
            throw new GC2Exception("The provider token does not allow signing in as owner of $database", 400, null, 'OWNER_NOT_ALLOWED');
        }
        $user = new User(parentDb: $database, connection: new Connection(database: $database));

        if ($asOwner) {
            $row = self::findOwner($user, $database);
            if ($row === null) {
                throw new GC2Exception("The owner account of $database was not found", 404, null, 'USER_NOT_FOUND');
            }
        } else {
            $name = trim($claims->username());
            $row = self::findSubUser($user, $name, $database) ?? self::createSubUser($user, $claims, $name, $database);
        }

        $properties = $claims->properties();
        if ($properties !== null) {
            $user->updateUser([
                'user' => $row['screenname'],
                'parentdb' => $asOwner ? null : $database,
                'properties' => $properties,
                'default_user' => filter_var($row['default_user'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]);
        }

        if (!$asOwner) {
            ClaimAclSync::apply($database, $row['screenname'], ClaimAclSync::plan(ClaimAclSync::aclFor($database), $claims->claims));
        }

        $row = $asOwner ? self::findOwner($user, $database) : self::findByScreenName($user, $row['screenname'], $database);
        if ($row === null) {
            throw new GC2Exception('The user was not found after sign-in', 404, null, 'USER_NOT_FOUND');
        }
        return $row;
    }

    private static function findOwner(User $user, string $database): ?array
    {
        $res = $user->prepare('SELECT * FROM users WHERE screenname = :screenname AND parentdb IS NULL');
        $user->execute($res, [':screenname' => $database]);
        return $user->fetchRow($res);
    }

    /**
     * By e-mail when the name is one (as v2), then by the screen name User::createUser() derives from
     * the name, so the user a first login created is found again.
     */
    private static function findSubUser(User $user, string $name, string $database): ?array
    {
        if (filter_var($name, FILTER_VALIDATE_EMAIL) !== false) {
            $res = $user->prepare('SELECT * FROM users WHERE email = :email AND parentdb = :parentdb');
            $user->execute($res, [':email' => $name, ':parentdb' => $database]);
            $row = $user->fetchRow($res);
            if ($row !== null) {
                return $row;
            }
        }
        return self::findByScreenName($user, self::screenName($name), $database);
    }

    private static function findByScreenName(User $user, string $screenName, string $database): ?array
    {
        $res = $user->prepare('SELECT * FROM users WHERE screenname = :screenname AND parentdb = :parentdb');
        $user->execute($res, [':screenname' => $screenName, ':parentdb' => $database]);
        return $user->fetchRow($res);
    }

    /** The derivation User::createUser() uses for a sub-user. */
    private static function screenName(string $name): string
    {
        return Model::toAscii(str: $name, replace: null, delimiter: '_', skipEmail: true);
    }

    private static function createSubUser(User $user, ProviderClaims $claims, string $name, string $database): array
    {
        $email = $claims->email();
        if ($email === null) {
            throw new GC2Exception('The provider token has no email, which is needed to create the user', 400, null, 'INVALID_PROVIDER_TOKEN');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new GC2Exception('The email claim of the provider token is not a valid e-mail address', 400, null, 'INVALID_PROVIDER_TOKEN');
        }
        try {
            $user->createUser([
                'name' => $name,
                'email' => $email,
                'password' => 'Aa1' . bin2hex(random_bytes(24)),
                'parentdb' => $database,
                'subuser' => true,
            ]);
        } catch (\Throwable $e) {
            // A concurrent first login may have created it in the meantime (the INSERT then fails), and a
            // failure after the INSERT (e.g. the sign-up mail) leaves the user in place: look it up again.
            // The message may carry database detail: log it, answer with a code only.
            error_log('Provider login could not create the user: ' . $e::class . ': ' . $e->getMessage());
            $row = self::findSubUser($user, $name, $database);
            if ($row !== null) {
                return $row;
            }
            $code = $e instanceof GC2Exception ? $e->getErrorCode() : 'USER_CREATION_FAILED';
            throw new GC2Exception('The user could not be created (' . $code . ')', 400, null, 'INVALID_PROVIDER_TOKEN');
        }
        $row = self::findSubUser($user, $name, $database);
        if ($row === null) {
            throw new GC2Exception('The user was not found after creation', 404, null, 'USER_NOT_FOUND');
        }
        return $row;
    }
}
