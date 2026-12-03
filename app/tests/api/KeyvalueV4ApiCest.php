<?php

use Codeception\Util\HttpCode;

/**
 * Exercises the v4 Keyvalue API (app/api/v4/controllers/Keyvalue.php) and its
 * owner/public access model on settings.key_value:
 *   - a sub-user may READ its own keys and any public key, and MODIFY only its own,
 *   - a super-user has full CRUD over every key,
 *   - a legacy key created without owner/public (e.g. via the v2 API) is treated as
 *     owned by the super-user and public (readable by everyone, writable only by super).
 *
 * The owner stored on write is always taken from the JWT (never trusted from the body).
 */
class KeyvalueV4ApiCest
{
    private $date;
    private $password;
    private $userId;        // super-user screen name (== database)
    private $token;         // super-user access token
    private $subUserId;     // sub-user screen name
    private $subToken;      // sub-user access token

    private $superPrivate;
    private $superPublic;
    private $subPrivate;
    private $subPublic;
    private $legacyKey;
    private $projKey;

    public function __construct()
    {
        $this->date = new DateTime();
        $ts = $this->date->getTimestamp();
        $this->password = 'A1abcabcabc';
        $this->superPrivate = 'super_private_' . $ts;
        $this->superPublic = 'super_public_' . $ts;
        $this->subPrivate = 'sub_private_' . $ts;
        $this->subPublic = 'sub_public_' . $ts;
        $this->legacyKey = 'legacy_' . $ts;
        $this->projKey = 'proj_' . $ts;
    }

    private function asSuper(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
    }

    private function asSub(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->subToken);
    }

    public function shouldPrepareUsersAndTokens(ApiTester $I)
    {
        $ts = $this->date->getTimestamp();

        // Super user
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'kv super ' . $ts,
            'email' => 'kvsuper' . $ts . '@example.com',
            'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        // Sub user (created through the super user's session)
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/session/start', json_encode([
            'user' => $this->userId, 'password' => $this->password, 'schema' => 'public',
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $sessionCookie = $I->capturePHPSESSID();

        $I->haveHttpHeader('Cookie', 'PHPSESSID=' . $sessionCookie);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'kv sub ' . $ts,
            'email' => 'kvsub' . $ts . '@example.com',
            'password' => $this->password,
            'subuser' => true,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->subUserId = json_decode($I->grabResponse())->data->screenname;
        $I->deleteHeader('Cookie');

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->subUserId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->subToken = json_decode($I->grabResponse())->access_token;
    }

    // ---- create ----------------------------------------------------------

    public function superCanCreatePrivateAndPublicKeys(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendPOST('/api/v4/keyvalue/' . $this->superPrivate, json_encode(['value' => ['a' => 1], 'public' => false]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->assertStringContainsString('/api/v4/keyvalue/' . $this->superPrivate, $I->grabHttpHeader('Location'));

        $I->sendPOST('/api/v4/keyvalue/' . $this->superPublic, json_encode(['value' => ['a' => 2], 'public' => true]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    public function subCanCreateOwnPrivateAndPublicKeys(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendPOST('/api/v4/keyvalue/' . $this->subPrivate, json_encode(['value' => ['b' => 1], 'public' => false]));
        $I->seeResponseCodeIs(HttpCode::CREATED);

        $I->sendPOST('/api/v4/keyvalue/' . $this->subPublic, json_encode(['value' => ['b' => 2], 'public' => true]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    // ---- read ------------------------------------------------------------

    public function subCanReadOwnKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->subPrivate);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['key' => $this->subPrivate, 'value' => ['b' => 1], 'public' => false]);
    }

    public function subCanReadSuperPublicKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->superPublic);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['key' => $this->superPublic, 'public' => true]);
    }

    public function subCannotReadSuperPrivateKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->superPrivate);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function subListSeesOwnAndPublicButNotOthersPrivate(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendGET('/api/v4/keyvalue');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains($this->subPrivate);
        $I->seeResponseContains($this->subPublic);
        $I->seeResponseContains($this->superPublic);
        $I->dontSeeResponseContains($this->superPrivate);
    }

    public function superListSeesEverything(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/keyvalue');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains($this->subPrivate);
        $I->seeResponseContains($this->subPublic);
        $I->seeResponseContains($this->superPrivate);
        $I->seeResponseContains($this->superPublic);
    }

    // ---- update ----------------------------------------------------------

    // ---- prefix --------------------------------------------------------

    // ?prefix= narrows the list to keys that start with it. "_" and "%" are the characters
    // themselves, not LIKE wildcards: "sub_p" must not match a key such as "subXp...".
    public function listCanBeNarrowedToAPrefix(ApiTester $I)
    {
        $keys = function (string $prefix) use ($I): array {
            $I->sendGET('/api/v4/keyvalue?prefix=' . urlencode($prefix));
            $I->seeResponseCodeIs(HttpCode::OK);
            $keys = array_column(json_decode($I->grabResponse(), true), 'key');
            sort($keys);
            return $keys;
        };
        $this->asSub($I);
        $I->assertSame([$this->subPrivate, $this->subPublic], $keys('sub_'));
        $I->assertSame([$this->superPublic], $keys('super_'), "a sub-user's prefix list holds public keys of others, not private ones");
        $I->assertSame([], $keys('sub%'));
        $I->assertSame([], $keys('su__p'));
        $I->assertSame([], $keys('no_such_prefix_'));
        $this->asSuper($I);
        $I->assertSame([$this->superPrivate, $this->superPublic], $keys('super_'));
    }

    // ---- without a token -------------------------------------------------

    // A public key can be read by anyone who knows it, in the shape of the token route.
    public function aPublicKeyIsReadableWithoutAToken(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendGET('/api/v4/keyvalue/database/' . $this->userId . '/' . $this->superPublic);
        $I->seeResponseCodeIs(HttpCode::OK);
        $row = json_decode($I->grabResponse(), true);
        $I->assertSame(['id', 'key', 'value', 'owner', 'public'], array_keys($row));
        $I->assertSame($this->superPublic, $row['key']);
        $I->assertSame(['a' => 2], $row['value']);
        $I->assertTrue($row['public']);

        $I->sendGET('/api/v4/keyvalue/database/' . $this->userId . '/' . $this->subPublic . '?paths=b');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertArrayHasKey('b', json_decode($I->grabResponse(), true)['value']);
    }

    // A private key answers exactly as a key that does not exist.
    public function aPrivateKeyIsNotThereWithoutAToken(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Accept', 'application/json');
        foreach ([$this->superPrivate, $this->subPrivate, 'no_such_key_' . $this->date->getTimestamp()] as $key) {
            $I->sendGET('/api/v4/keyvalue/database/' . $this->userId . '/' . $key);
            $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
            $I->seeResponseContainsJson(['errorCode' => 'KEY_NOT_FOUND']);
        }
    }

    // A key written through v2 has no owner; v4 treats it as public, also without a token.
    public function aKeyWithoutOwnerIsReadableWithoutAToken(ApiTester $I)
    {
        $key = 'ownerless_' . $this->date->getTimestamp();
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/keyvalue/' . $this->userId . '/' . $key, json_encode(['legacy' => 1]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/v4/keyvalue/database/' . $this->userId . '/' . $key);
        $I->seeResponseCodeIs(HttpCode::OK);
        $row = json_decode($I->grabResponse(), true);
        $I->assertSame(['legacy' => 1], $row['value']);
        $I->assertNull($row['owner']);
    }

    // Only single keys are read without a token: no list, no writing.
    public function theTokenLessRouteNeitherListsNorWrites(ApiTester $I)
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        // Without a key the public route does not match; what is left is the token route
        $I->sendGET('/api/v4/keyvalue/database/' . $this->userId);
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->sendPOST('/api/v4/keyvalue/database/' . $this->userId . '/anonymous_' . $this->date->getTimestamp(), json_encode(['value' => ['a' => 1], 'public' => true]));
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
        $I->sendDELETE('/api/v4/keyvalue/database/' . $this->userId . '/' . $this->superPublic);
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
        $I->sendGET('/api/v4/keyvalue/database/no_such_database_' . $this->date->getTimestamp() . '/x');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'DATABASE_NOT_FOUND']);
    }

    // ---- update --------------------------------------------------------

    public function subCanUpdateOwnKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/keyvalue/' . $this->subPrivate, json_encode(['value' => ['b' => 99]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();

        $I->sendGET('/api/v4/keyvalue/' . $this->subPrivate);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['value' => ['b' => 99]]);
    }

    public function subCanPublishOwnKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/keyvalue/' . $this->subPrivate, json_encode(['public' => true]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();

        $I->sendGET('/api/v4/keyvalue/' . $this->subPrivate);
        $I->seeResponseContainsJson(['public' => true]);
    }

    public function subCannotUpdateSuperKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendPATCH('/api/v4/keyvalue/' . $this->superPublic, json_encode(['value' => ['hacked' => true]]));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function subCannotDeleteSuperKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendDELETE('/api/v4/keyvalue/' . $this->superPrivate);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function superCanUpdateSubKey(ApiTester $I)
    {
        $this->asSuper($I);
        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/keyvalue/' . $this->subPublic, json_encode(['value' => ['owned_by_super' => true]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();

        $I->sendGET('/api/v4/keyvalue/' . $this->subPublic);
        $I->seeResponseContainsJson(['value' => ['owned_by_super' => true]]);
    }

    public function superCanDeleteAnyKey(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendDELETE('/api/v4/keyvalue/' . $this->subPublic);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);

        $this->asSub($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->subPublic);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    // ---- legacy rows (no owner/public) -----------------------------------

    public function legacyKeyIsReadableByEveryoneButOwnedBySuper(ApiTester $I)
    {
        // Create a legacy row through the v2 API: it stores key+value only, so
        // owner ends up NULL — which the model must treat as super-owned & public.
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/keyvalue/' . $this->userId . '/' . $this->legacyKey, json_encode(['legacy' => 1]));
        $I->seeResponseCodeIs(HttpCode::OK);

        // Sub-user can READ it (treated as public)...
        $this->asSub($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->legacyKey);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContains($this->legacyKey);

        // ...but cannot MODIFY it (treated as super-owned).
        $I->sendPATCH('/api/v4/keyvalue/' . $this->legacyKey, json_encode(['value' => ['legacy' => 2]]));
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);

        // Super-user has full control over the legacy row.
        $this->asSuper($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->legacyKey);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendDELETE('/api/v4/keyvalue/' . $this->legacyKey);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
    }

    // ---- paths (JSON projection) -----------------------------------------

    public function shouldCreateProjectionKey(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendPOST('/api/v4/keyvalue/' . $this->projKey, json_encode([
            'value' => ['user' => ['name' => 'Alice', 'age' => 30], 'active' => true],
            'public' => true,
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    // A single ?paths projects one JSON sub-tree, keyed by the path string.
    public function shouldProjectSinglePath(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->projKey . '?paths=user.name');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['key' => $this->projKey, 'value' => ['user.name' => 'Alice']]);
    }

    // Multiple paths (semicolon-separated) each project their own sub-tree.
    public function shouldProjectMultiplePaths(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->projKey . '?paths=user.name,active');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['value' => ['user.name' => 'Alice', 'active' => true]]);
    }

    // A path may point at a whole object, not just a leaf.
    public function shouldProjectWholeObjectPath(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->projKey . '?paths=user');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['value' => ['user' => ['name' => 'Alice', 'age' => 30]]]);
    }

    // A public projected key is reachable by a sub-user too.
    public function shouldProjectPathForSubUserOnPublicKey(ApiTester $I)
    {
        $this->asSub($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->projKey . '?paths=active');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['value' => ['active' => true]]);
    }

    // Injection safety: a quote in a path segment must be bound, not interpolated.
    // It simply matches no JSON key (null) instead of producing a SQL error.
    public function shouldHandleQuoteInPathSafely(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->projKey . '?paths=na%27me');
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    // An empty path or empty segment is rejected rather than silently ignored.
    public function shouldRejectEmptyPathSegment(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendGET('/api/v4/keyvalue/' . $this->projKey . '?paths=user..name');
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INVALID_PATHS']);
    }

    // ---- empty objects ---------------------------------------------------

    // An empty JSON object is not an empty list. A client that stores state under names
    // in an object must get the object back, also when it was empty and also when nested.
    private const string EMPTIES = '{"snapshot":{"modules":{},"meta":{},"layers":[]},"settings":{}}';

    private function assertEmptiesKept(ApiTester $I, string $json, string $where): void
    {
        foreach (['"modules":{}', '"meta":{}', '"settings":{}', '"layers":[]'] as $part) {
            $I->assertStringContainsString($part, $json, "$where keeps $part");
        }
    }

    public function emptyObjectsSurviveAPostAndEveryRead(ApiTester $I)
    {
        $key = 'empties_' . $this->date->getTimestamp();
        $this->asSuper($I);
        $I->sendPOST('/api/v4/keyvalue/' . $key, '{"value":' . self::EMPTIES . ',"public":true}');
        $I->seeResponseCodeIs(HttpCode::CREATED);

        $I->sendGET('/api/v4/keyvalue/' . $key);
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->assertEmptiesKept($I, $I->grabResponse(), 'a read with a token');

        $I->sendGET('/api/v4/keyvalue?prefix=' . $key);
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->assertEmptiesKept($I, $I->grabResponse(), 'a list');

        $I->sendGET('/api/v4/keyvalue/' . $key . '?paths=snapshot.modules,settings');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertStringContainsString('"snapshot.modules":{}', $I->grabResponse());
        $I->assertStringContainsString('"settings":{}', $I->grabResponse());

        $I->deleteHeader('Authorization');
        $I->sendGET('/api/v4/keyvalue/database/' . $this->userId . '/' . $key);
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->assertEmptiesKept($I, $I->grabResponse(), 'a read without a token');
    }

    public function emptyObjectsSurviveAPatch(ApiTester $I)
    {
        $key = 'empties_patched_' . $this->date->getTimestamp();
        $this->asSuper($I);
        $I->sendPOST('/api/v4/keyvalue/' . $key, '{"value":{"a":1}}');
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/keyvalue/' . $key, '{"value":' . self::EMPTIES . '}');
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->sendGET('/api/v4/keyvalue/' . $key);
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->assertEmptiesKept($I, $I->grabResponse(), 'a patched value');
    }

    public function aValueThatIsAnEmptyObjectStaysOne(ApiTester $I)
    {
        $key = 'empty_value_' . $this->date->getTimestamp();
        $this->asSuper($I);
        $I->sendPOST('/api/v4/keyvalue/' . $key, '{"value":{}}');
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendGET('/api/v4/keyvalue/' . $key);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertStringContainsString('"value":{}', $I->grabResponse());
    }

    // A key written through v2 is stored as sent; v4 must not change its shape on the way out.
    public function emptyObjectsWrittenThroughV2AreReadAsObjects(ApiTester $I)
    {
        $key = 'empties_v2_' . $this->date->getTimestamp();
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/keyvalue/' . $this->userId . '/' . $key, self::EMPTIES);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/v4/keyvalue/database/' . $this->userId . '/' . $key);
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->assertEmptiesKept($I, $I->grabResponse(), 'a v2 key read through v4');
    }

    // The v2 list of Vidi snapshots drops each value's "snapshot" and re-encodes the rest;
    // an empty object in the rest must stay an object there too.
    public function v2SnapshotListKeepsEmptyObjects(ApiTester $I)
    {
        $key = 'state_snapshot_' . $this->date->getTimestamp();
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/keyvalue/' . $this->userId . '/' . $key, '{"title":"t","extra":{},"tags":[],"snapshot":{"modules":{}}}');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/v2/keyvalue/' . $this->userId . '?like=state_snapshot_%25');
        $I->seeResponseCodeIs(HttpCode::OK);
        $rows = json_decode($I->grabResponse(), true)['data'];
        $value = array_values(array_filter($rows, fn($r) => ($r['key'] ?? null) === $key))[0]['value'];
        $I->assertStringContainsString('"extra":{}', $value);
        $I->assertStringContainsString('"tags":[]', $value);
        $I->assertStringNotContainsString('snapshot', $value);
    }

    // ---- validation ------------------------------------------------------

    public function shouldRejectPostWithoutValue(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendPOST('/api/v4/keyvalue/no_value_key_' . $this->date->getTimestamp(), json_encode(['public' => true]));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson(['errorCode' => 'INPUT_VALIDATION_ERROR']);
    }
}
