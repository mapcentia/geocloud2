<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2025 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\models;

use app\conf\App;
use app\inc\Cache;
use app\inc\Connection;
use app\inc\Globals;
use app\inc\Model;
use app\inc\Session;
use app\inc\Util;
use Exception;
use PDO;
use PDOException;
use Postmark\PostmarkClient;
use app\exceptions\GC2Exception;
use Psr\Cache\InvalidArgumentException;
use Throwable;

/**
 * Class User
 * @package app\models
 */
class User extends Model
{
    /**
     * @var string|null
     */
    public ?string $userId;

    /**
     * @var string|null
     */
    public ?string $parentDb;

    function __construct(?string $userId = null, ?string $parentDb = null, ?Connection $connection = null)
    {
        // Users live in the central user database. The Connection handed in is the caller's
        // (typically the request connection), so derive one for the user database from it.
        if (!$connection) {
            $connection = new Connection(database: Globals::$userDatabase);
        } else {
            $connection = $connection->withDatabase(Globals::$userDatabase);
        }
        parent::__construct(connection: $connection);
        $this->userId = $userId;
        $this->parentDb = $parentDb;
    }

    /**
     *
     * @throws InvalidArgumentException
     */
    private function clearCacheOnSchemaChanges(): void
    {
        $patterns = [
            $this->parentDb . '_settings_*',
            $this->parentDb . '_default_user',
        ];
        Cache::deleteByPatterns($patterns);
    }

    /**
     * @return array<bool|array>
     * @throws Exception
     */
    public function getAll(): array
    {
        $query = "SELECT * FROM users WHERE email<>''";
        $res = $this->execQuery($query);
        $rows = $this->fetchAll($res);
        $response['success'] = true;
        $response['data'] = $rows;
        return $response;
    }

    public function getByProperty(string $path, bool $private = true): array
    {
        $field = $private ? 'private_properties' : 'properties';
        $query = "SELECT * FROM users WHERE $field->>$path";
        $res = $this->execQuery($query);
        $rows = $this->fetchAll($res);
        $response['success'] = true;
        $response['data'] = $rows;
        return $response;
    }

    /**
     * @return true
     * @throws GC2Exception
     */
    public function doesUserExist(): true
    {
        $query = "SELECT * FROM users WHERE screenname=:userId";
        $res = $this->prepare($query);
        $this->execute($res, [":userId" => $this->userId]);
        if ($res->rowCount() == 0) {
            throw new GC2Exception("User identifier {$this->userId} does not exists", 404, null, 'USER_DOES_NOT_EXISTS');
        }
        return true;
    }

    /**
     * @param string $userIdentifier
     * @return array<string, array<int, array>>
     * @throws Exception
     */
    public function getDatabasesForUser(string $userIdentifier): array
    {
        $data = [];
        if ($userIdentifier == "*") {
            $query = "SELECT screenname, email, parentdb FROM users WHERE parentdb IS NULL";
            $res = $this->prepare($query);
            $this->execute($res);
        } elseif (strrpos($userIdentifier, '@') === false) {
            $userName = Model::toAscii($userIdentifier, NULL, "_");
            $query = "SELECT screenname, email, parentdb FROM users WHERE screenname = :sUserID";
            $res = $this->prepare($query);
            $this->execute($res, [":sUserID" => $userName]);

        } else {
            $query = "SELECT screenname, email, parentdb FROM users WHERE email = :sUserEmail";
            $res = $this->prepare($query);
            $this->execute($res, [":sUserEmail" => $userIdentifier]);

        }
        while ($row = $this->fetchRow($res)) {
            $data[] = $row;
        }
        if (empty($data)) {
            throw new GC2Exception('User does not exists', 404, null, 'USER_DOES_NOT_EXISTS');
        }
        return [
            'databases' => $data,
        ];
    }

    /**
     * @return array
     * @throws GC2Exception
     */
    public function getData(): array
    {
        $query = "SELECT email, parentdb, usergroup, screenname as userid, properties, private_properties, zone, default_user FROM users WHERE (screenname = :sUserID OR email = :sUserID) AND (parentdb = :parentDb OR parentdb IS NULL)";
        $res = $this->prepare($query);
        $this->execute($res, array(":sUserID" => $this->userId, ":parentDb" => $this->parentDb));
        $row = $this->fetchRow($res);
        if (empty($row['userid'])) {
            throw new GC2Exception("User identifier $this->userId was not found (parent database: " . ($this->parentDb ?: 'null') . ")", 404, null, 'USER_NOT_FOUND');
        }
        if (!empty($row['properties'])) {
            $row['properties'] = json_decode($row['properties']);
        }
        if (!empty($row['private_properties'])) {
            $row['private_properties'] = json_decode($row['private_properties']);
        }
        // usergroup is JSONB; present it as a decoded list (or null), not a raw JSON string
        $row['usergroup'] = self::toGroupArray($row['usergroup']);
        $response['success'] = true;
        $response['data'] = $row;
        return $response;
    }

    /**
     * @param array<string|bool> $data
     * @return array
     * @throws GC2Exception
     * @throws InvalidArgumentException
     * @throws PDOException
     */
    public function createUser(array $data): array
    {
//        $this->clearCacheOnSchemaChanges();

        $mandatoryParameters = ['name', 'email', 'password'];
        foreach ($mandatoryParameters as $item) {
            if (empty($data[$item])) {
                throw new GC2Exception("$item has to be provided", 400, null, "MISSING_PARAMETER");
            }
        }

        $name = Util::format($data['name']);
        $email = Util::format($data['email']);
        $password = Util::format($data['password']);
        $groupArr = self::toGroupArray($data['usergroup'] ?? null);
        $group = $groupArr === null ? null : json_encode($groupArr, JSON_UNESCAPED_UNICODE);
        $zone = (empty($data['zone']) ? null : Util::format($data['zone']));
        $parentDb = (empty($data['parentdb']) ? null : Util::format($data['parentdb']));
        $properties = (empty($data['properties']) ? null : $data['properties']);
        $default = (isset($data["default_user"]) && $data['default_user'] === false) ? 'f' : ((isset($data["default_user"]) && $data['default_user'] === true) ? 't' : 'f');
        if ($parentDb) {
            $sql = "SELECT 1 from pg_database WHERE datname=:sDatabase";
            $res = $this->prepare($sql);
            $this->execute($res, [":sDatabase" => $parentDb]);
            $row = $this->fetchRow($res);
            if (!$row) {
                throw new GC2Exception("Database '$parentDb' doesn't exist", 400, null, "PARENT_DATABASE_NOT_FOUND");
            }
        }
        if ($properties) {
            $properties = json_encode($properties);
        }

        // Generate user identifier from the name
        $userId = Model::toAscii(str:$name, replace: NULL, delimiter: "_", skipEmail: !empty($data['subuser']));

        // Check if such user identifier already exists
        $res = $this->prepare("SELECT COUNT(*) AS count FROM users WHERE screenname = :userId");
        $this->execute($res, [":userId" => $userId]);
        $result = $this->fetchRow($res);
        if ($result['count'] > 0) {
            if (!empty($data['subuser'])) {
                $res = $this->prepare("SELECT COUNT(*) AS count FROM users WHERE screenname = :userId AND parentdb = :parentDb");
                $this->execute($res, [":userId" => $userId, ":parentDb" => $parentDb ?? ""]);
                $result = $this->fetchRow($res);
                if ($result['count'] > 0) {
                    throw new GC2Exception("User identifier $userId already exists for parent database " . $parentDb, 400, null, 'SUB_USER_ALREADY_EXISTS');
                }
                $res = $this->prepare("SELECT COUNT(*) AS count FROM users WHERE screenname = :userId AND parentdb ISNULL");
                $this->execute($res, [":userId" => $userId]);
                $result = $this->fetchRow($res);
                if ($result['count'] > 0) {
                    throw new GC2Exception("User identifier $userId already exists as database", 400, null, 'PARENT_USER_EXISTS_WITH_NAME');
                }

            } else {
                throw new GC2Exception("User identifier $userId already exists", 400, null, 'USER_ALREADY_EXISTS');
            }
        }

        // Check if such email already exists in the database - there cannot be two super-user with the same email,
        // but there can be tow sub-users with the same email in different databases
        if (empty($parentDb)) {
            $res = $this->prepare("SELECT COUNT(*) AS count FROM users WHERE email = :email");
            $this->execute($res, [":email" => $email]);
        } else {
            $res = $this->prepare("SELECT COUNT(*) AS count FROM users WHERE (email = :email AND parentdb = :parentDb) OR (email = :email AND parentdb ISNULL)");
            $this->execute($res, [":email" => $email, ":parentDb" => $parentDb]);
        }
        $result = $this->fetchRow($res);
        if ($result['count'] > 0) {
            throw new GC2Exception("Email $email already exists", 400, null, 'EMAIL_ALREADY_EXISTS');
        }

        // Check if the password is strong enough
        $passwordCheckResults = Setting::checkPasswordStrength($password);
        if (sizeof($passwordCheckResults) > 0) {
            throw new GC2Exception('Password does not meet following requirements: ' . implode(', ', $passwordCheckResults), 400, null, 'WEAK_PASSWORD');
        }
        $encryptedPassword = Setting::encryptPwSecure($password);

        $db = new Database(connection: $this->connection);
        // Check for superuser context
        if (isset($data['subuser']) && $data['subuser'] === false) {
            // Create a new database
            $db->postgisdb = $this->postgisdb;
            $db->createUser($userId, null, true);
            $db->createdb($userId, App::$param['databaseTemplate']);
            (new Setting(connection: new Connection(user: $this->connection->user, database: $userId)))->updateApiKeyForUser($userId, true);
        } else {
            try {
                $db->createUser($userId, $parentDb);
                (new Setting(connection: new Connection(database: $parentDb)))->updateApiKeyForUser($userId, false);
            } catch (PDOException $e) {
                throw new GC2Exception($e->getMessage(), 400, null, 'USER_CREATION_FAILED');
            }
        }

        $sQuery = "INSERT INTO users (screenname, pw, email, parentdb, usergroup, zone, properties, default_user) VALUES(:sUserID, :sPassword, :sEmail, :sParentDb, :sUsergroup, :sZone, :sProperties, :sDefault) RETURNING screenname, parentdb, email, usergroup, zone, properties";
        $res = $this->prepare($sQuery);
        $this->execute($res, array(
            ":sUserID" => $userId,
            ":sPassword" => $encryptedPassword,
            ":sEmail" => $email,
            ":sParentDb" => (isset($data['subuser']) && $data['subuser'] === false) ? null : ($parentDb ?: $this->userId),
            ":sUsergroup" => $group,
            ":sZone" => $zone,
            ":sProperties" => $properties,
            ":sDefault" => $default,
        ));
        $row = $this->fetchRow($res);

        // Start email notification
        if (!empty(App::$param["signupNotification"])) {
            $client = new PostmarkClient(App::$param["signupNotification"]["key"]);
            $messages = [];
            // For the new user
            $messages[] = [
                'To' => $email,
                'From' => App::$param["signupNotification"]["user"]["from"],
                'TrackOpens' => false,
                'Subject' => App::$param["signupNotification"]["user"]["subject"],
                'HtmlBody' => App::$param["signupNotification"]["user"]["htmlBody"],
            ];
            // Notification of others
            if (!empty(App::$param["signupNotification"]["others"])) {
                $messages[] = [
                    'Bcc' => implode(",", App::$param["signupNotification"]["others"]["bcc"]),
                    'From' => App::$param["signupNotification"]["others"]["from"],
                    'TrackOpens' => false,
                    'Subject' => App::$param["signupNotification"]["others"]["subject"],
                    'HtmlBody' => "<p>
                                        Navn: $userId<br>
                                        E-mail: {$email}
                                   </p>",
                ];
            }

            $client->sendEmailBatch($messages);
        }
        $row["properties"] = !empty($row["properties"]) ? json_decode($row["properties"]) : null;
        $row['usergroup'] = self::toGroupArray($row['usergroup'] ?? null);
        $response['success'] = true;
        $response['message'] = 'User was created';
        $response['data'] = $row;
        $response['session'] = Session::get();
        $subusers = Session::getByKey("subusers") ?? [];
        $subuserEmails = Session::getByKey("subuserEmails") ?? [];
        $userGroups = Session::getByKey("usergroups") ?? [];
        $userGroups[$userId] = $group ?? null;
        $subusers[] = $row["screenname"];
        $subuserEmails[$userId] = $row["email"];
        Session::set("subusers", $subusers);
        Session::set("subuserEmails", $subuserEmails);
        Session::set("usergroups", $userGroups);
        return $response;
    }

    /**
     * @param array<string> $data
     * @return array<bool|string|int|string[]>
     * @throws Exception
     * @throws InvalidArgumentException
     */
    public function updateUser(array $data): array
    {
        $this->clearCacheOnSchemaChanges();
        $user = isset($data["user"]) ? Model::toAscii($data["user"], NULL, "_") : null;
        // Check if such an email already exists
        $email = null;
        if (isset($data["email"])) {
            $res = $this->prepare("SELECT COUNT(*) AS count FROM users WHERE email = :email AND screenname <> :user");
            $this->execute($res, [":email" => $data["email"], ":user" => $user ?? ""]);
            $result = $this->fetchRow($res);
            if ($result['count'] > 0) {
                throw new Exception("Email " . $data["email"] . " already exists");
            }
            $email = $data["email"];
        }
        // Check if the password is strong enough
        $password = null;
        if (isset($data["password"])) {
            $passwordCheckResults = Setting::checkPasswordStrength(Util::format($data["password"]));
            if (sizeof($passwordCheckResults) > 0) {
                throw new Exception("Password does not meet following requirements: " . implode(", ", $passwordCheckResults));

            }
            $password = Setting::encryptPwSecure(Util::format($data["password"]));
        }
        $hasProperties = array_key_exists("properties", $data);
        $properties = $hasProperties && $data["properties"] !== null ? json_encode($data["properties"]) : null;

        $hasPrivateProperties = array_key_exists("private_properties", $data);
        $privateProperties = $hasPrivateProperties && $data["private_properties"] !== null ? json_encode($data["private_properties"]) : null;

        $default = (isset($data["default_user"]) && $data['default_user'] === false) ? 'f' : ((isset($data["default_user"]) && $data['default_user'] === true) ? 't' : 'f');
        $sQuery = "UPDATE users SET screenname=screenname";
        if ($password) $sQuery .= ", pw=:sPassword";
        if ($email) $sQuery .= ", email=:sEmail";
        if ($hasProperties) $sQuery .= ", properties=:sProperties";
        if ($hasPrivateProperties) $sQuery .= ", private_properties=:sPrivateProperties";
        $sQuery .= ", default_user=:sDefault";
        if (array_key_exists('usergroup', $data)) {
            // Accept a JSON array, a JSON-array string (back-compat) or null; store as JSONB.
            $groupArr = self::toGroupArray($data["usergroup"]);
            $userGroup = $groupArr === null ? null : json_encode($groupArr, JSON_UNESCAPED_UNICODE);
            $userGroups = Session::getByKey("usergroups") ?? [];
            $userGroups[$user] = $userGroup; // JSON string or null (session cache, legacy shape)
            $sQuery .= ", usergroup=:sUsergroup";
            Session::set("usergroups", $userGroups);
        }
        if (!empty($data["parentdb"])) {
            $sQuery .= " WHERE screenname=:sUserID AND parentdb=:sParentDb RETURNING screenname,email,usergroup,properties";
        } else {
            $sQuery .= " WHERE screenname=:sUserID RETURNING screenname,email,usergroup,properties";
        }
        $res = $this->prepare($sQuery);
        if ($password) {
            $res->bindParam(":sPassword", $password);
        }
        if ($email) {
            $res->bindParam(":sEmail", $email);
        }
        if (array_key_exists('usergroup', $data)) {
            $res->bindParam(":sUsergroup", $userGroup);
        }
        if ($hasProperties) {
            $res->bindParam(":sProperties", $properties);
        }
        if ($hasPrivateProperties) {
            $res->bindParam(":sPrivateProperties", $privateProperties);
        }
        if ($default) {
            $res->bindParam(":sDefault", $default);
        }
        $res->bindParam(":sUserID", $user);
        if (!empty($data["parentdb"])) {
            $res->bindParam(":sParentDb", $data["parentdb"]);
        }
        $this->execute($res);
        $row = $this->fetchRow($res);
        $row["properties"] = !empty($row["properties"]) ? json_decode($row["properties"]) : null;
        $row['usergroup'] = self::toGroupArray($row['usergroup'] ?? null);
        $response['success'] = true;
        $response['message'] = "User was updated";
        $response['data'] = $row;
        return $response;
    }

    /**
     * @param string $userName
     * @return array<bool|string|int>
     * @throws GC2Exception
     * @throws InvalidArgumentException
     */
    public function deleteUser(string $userName): array
    {
        $this->clearCacheOnSchemaChanges();

        $user = $userName ? Model::toAscii($userName, NULL, "_") : null;
        $sQuery = "DELETE FROM users WHERE screenname=:sUserID AND parentdb=:parentDb";
        $res = $this->prepare($sQuery);
        $this->execute($res, [":sUserID" => $user, ":parentDb" => $this->userId]);
        if ($res->rowCount() == 0) {
            throw new GC2Exception("User doesn't exists", 404, null, "USER_DOES_NOT_EXISTS");
        }
        $subusers = Session::getByKey("subusers");
        $subuserEmails = Session::getByKey("subuserEmails");
        if (!empty($subusers) && !empty($subuserEmails)) {
            $subusers = array_diff($subusers, [$user]);
            $subuserEmails = array_diff($subuserEmails, [$user]);
            Session::set("subusers", $subusers);
            Session::set("subuserEmails", $subuserEmails);
        }
        try {
            // Important: use the postgres database connection here.
            // If error, the rollback will not occur in the model connection.
            (new Database(connection: new Connection(database: 'postgres')))->dropUser($userName);
        } catch (PDOException $e) {
            error_log("Could not drop user: " . $e->getMessage());
        }
        $response['success'] = true;
        $response['message'] = "User was deleted";
        $response['data'] = $res->rowCount();
        return $response;
    }

    /**
     * @param string $userId
     * @return array
     */
    public function getSubusers(string $userId): array
    {
        $sQuery = "SELECT email, parentdb, usergroup, screenname as \"screenName\", properties, zone, default_user FROM users WHERE parentdb = :sUserID";
        $res = $this->prepare($sQuery);
        $this->execute($res, [":sUserID" => $userId]);
        $subusers = $res->fetchAll(PDO::FETCH_ASSOC);
        // usergroup is JSONB; present it as a decoded list (or null), not a raw JSON string
        foreach ($subusers as &$subuser) {
            $subuser['usergroup'] = self::toGroupArray($subuser['usergroup']);
        }
        unset($subuser);
        $response = [];
        $response['success'] = true;
        $response['data'] = $subusers;
        return $response;
    }

    /**
     * @param string $userId
     * @param string $checkedPassword
     * @return bool
     */
    public function hasPassword(string $userId, string $checkedPassword): bool
    {
        $sQuery = "SELECT pw FROM users WHERE screenname = :sUserID";
        $res = $this->prepare($sQuery);
        $this->execute($res, [":sUserID" => $userId]);
        $row = $this->fetchRow($res);
        $pwd = Util::format($checkedPassword);
        $hasPassword = false;
        if (md5($pwd) === $row['pw']) {
            $hasPassword = true;
        } else if (password_verify($pwd, $row['pw'])) {
            $hasPassword = true;
        }
        return $hasPassword;
    }

    /**
     * Validates and marks the provided code as used if it exists and hasn't been used.
     *
     * @param string $code The code to check and mark as used.
     * @param string $email
     * @return void
     * @throws GC2Exception If the code does not exist or has already been used.
     */
    public function checkCode(string $code, string $email): void
    {
        $sql = "SELECT * FROM codes WHERE code=:code AND email=:email AND used is null";
        $res = $this->prepare($sql);
        $this->execute($res, [":code" => $code, ":email" => $email]);
        if (count($this->fetchAll($res, 'assoc')) == 0) {
            $this->rollback();
            throw new GC2Exception("Invalid activation code", 404, null, "CODE_DOES_NOT_EXISTS");
        }
        $sql = "UPDATE codes set used=now() where code=:code";
        $res = $this->prepare($sql);
        $this->execute($res, [":code" => $code]);
    }

    public function cacheCode(string $key, mixed $value, int $ttl = 3600): void
    {
        $CachedString = Cache::getItem($key);
        $CachedString->set($value)->expiresAfter($ttl);
        Cache::save($CachedString);
    }

    public function getCode(string $key): mixed
    {
        $CachedString = Cache::getItem($key);
        if ($CachedString != null && $CachedString->isHit()) {
            return $CachedString->get();
        } else {
            throw new GC2Exception("Key doesn't exits", 500, null, "KEY_DOES_NOT_EXISTS");
        }
    }


    /**
     * Retrieves the default user screen name for the current parent database.
     * If the default user is cached, it is returned from the cache.
     * Otherwise, it retrieves the default user from the database, caches the result, and returns it.
     *
     * @return string The screen name of the default user.
     * @throws GC2Exception If no default user is found for the specified parent database.
     */
    public function getDefaultUser(): array
    {
        $cacheType = 'default_user';
        $cacheId = $this->parentDb . "_" . $cacheType;

        $CachedString = Cache::getItem($cacheId);

        if ($CachedString != null && $CachedString->isHit()) {
            return $CachedString->get();
        } else {
            $query = "SELECT screenname, usergroup FROM users WHERE parentdb=:parentdb AND default_user='t'";
            $res = $this->prepare($query);
            $this->execute($res, [':parentdb' => $this->parentDb]);
            $defaultUser = $this->fetchRow($res);
            if (!$defaultUser) {
                throw new GC2Exception("No default user found", 404, null, "NO_DEFAULT_USER_FOUND");
            }
            $defaultUser['usergroup'] = $defaultUser['usergroup'] ? json_decode($defaultUser['usergroup'], true) : [];
            $CachedString->set($defaultUser)->expiresAfter(Globals::$cacheTtl);
            Cache::save($CachedString);
            return $defaultUser;
        }
    }

    /**
     * Returns the full inheritance closure for a set of users.
     *
     * Users and groups are the same entity (like PostgreSQL roles): a user's
     * `usergroup` column is a JSONB array holding the screen names of the
     * groups/users it belongs to. Given a list of starting users, this walks
     * the membership graph upward and returns a flat, de-duplicated list
     * containing the starting users together with every group/user reachable
     * through `usergroup`, and so on downwards. The graph may be a DAG (a user
     * can belong to several groups, and groups can share parents); cycles are
     * handled safely so traversal always terminates.
     *
     * @param array $users Starting users — screen name strings or user rows (with a "screenname"/"userid" key).
     * @return array<int, string> Flat, de-duplicated list of screen names in breadth-first order.
     * @throws Throwable
     * @TODO Cacheing
     */
    /**
     * Normalizes a user_group value to a list of non-empty group-name strings, or null.
     * Accepts an array, a JSON-array string (back-compat), or a plain string (treated as a
     * single group name); null / empty / whitespace collapses to null (clears membership).
     *
     * @return array<int, string>|null
     */
    public static function toGroupArray(mixed $value): ?array
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            $decoded = json_decode($trimmed, true);
            $value = is_array($decoded) ? $decoded : [$trimmed];
        }
        if (!is_array($value)) {
            return null;
        }
        $groups = array_values(array_filter(
            array_map(fn($g) => is_string($g) ? trim($g) : null, $value),
            fn($g) => $g !== null && $g !== ''
        ));
        return $groups === [] ? null : $groups;
    }

    public function getFullInheritance(?array $users, string $parentDb): array
    {
        if ($users === null) {
            return [];
        }
        $queue = [];
        foreach ($users as $user) {
            $name = $this->resolveScreenName($user);
            if ($name !== null) {
                $queue[] = $name;
            }
        }

        $result = [];
        $seen = [];
        while ($queue) {
            $name = array_shift($queue);
            if (isset($seen[$name])) {
                // Already expanded — skip to avoid looping on cycles/diamonds.
                continue;
            }
            $seen[$name] = true;
            $result[] = $name;
            foreach ($this->getUserGroups($name, $parentDb) as $group) {
                if (!isset($seen[$group])) {
                    $queue[] = $group;
                }
            }
        }
        return $result;
    }

    /**
     * Extracts a screen name from either a plain string or a user row.
     */
    private function resolveScreenName(mixed $user): ?string
    {
        if (is_array($user)) {
            $name = $user['screenname'] ?? $user['userid'] ?? null;
        } else {
            $name = $user;
        }
        if (!is_string($name)) {
            return null;
        }
        $name = trim($name);
        return $name === '' ? null : $name;
    }

    /**
     * Returns the groups/users a single user directly belongs to,
     * i.e. the decoded `usergroup` JSONB array. Returns an empty array when the
     * user has no groups or does not exist as a row.
     *
     * @return array<int, string>
     * @throws Throwable
     */
    protected function getUserGroups(string $screenName, string $parentDb): array
    {
        // Scope by parentdb: screen names are only unique within a database, so the same
        // name can exist in several parent databases. Without this scope fetchRow() may
        // return a same-named user from another database and the inheritance chain breaks.
        $query = "SELECT usergroup FROM users WHERE screenname = :screenName AND parentdb = :parentDb";
        $res = $this->prepare($query);
        $this->execute($res, [":screenName" => $screenName, ":parentDb" => $parentDb]);
        $row = $this->fetchRow($res);
        if (empty($row['usergroup'])) {
            return [];
        }
        // usergroup is JSONB; PDO returns it as a string, but tolerate a pre-decoded array too.
        $groups = is_array($row['usergroup']) ? $row['usergroup'] : json_decode($row['usergroup'], true);
        if (!is_array($groups)) {
            return [];
        }
        return array_values(array_filter(
            array_map(fn($g) => is_string($g) ? trim($g) : null, $groups),
            fn($g) => $g !== null && $g !== ''
        ));
    }
}