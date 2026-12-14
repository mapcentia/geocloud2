# OpenID provider login for v4 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let v4 clients sign in through an external OpenID provider (Keycloak), by GC2 brokering the provider in its own code/device flow and by a token-exchange grant on `/api/v4/oauth`.

**Architecture:** Three small classes under `app/inc/openid/` hold everything provider-specific: config, token validation, and "claims → GC2 user and access". A new auth controller (`/openid/…`) and a new grant in `Oauth.php` are thin callers of them. `/api/v2/session/token` and `Session::startWithToken()` are not touched.

**Tech Stack:** PHP 8.4, `firebase/php-jwt` ^7 (`JWT`, `JWK`), Guzzle 7, Twig 3, Codeception (unit + api), Postgres.

**Spec:** `docs/superpowers/specs/2026-12-09-openid-login-v4-design.md` — read it first; it is the authority.

## Global Constraints

- Branch `feat/openid-login-v4` in the main checkout (the dev container serves it). Commit per task; never push; never commit `app/conf/App.php`.
- v2 is unchanged: no edit to `Session::startWithToken()`, `/api/v2/session/*`, `/api/v2/database/search`.
- The password grant of `/api/v4/oauth` stays as it is.
- Claims: `database` and `superuser` are comma separated lists or `*`; sub-user name from `preferred_username`; properties from `gc2_properties`; `__rules` is ignored.
- ACL at every login: a match resets and sets (grants and memberships independently); no match changes nothing.
- A GC2 token is for exactly one database.
- New settings go in the template `docker/conf/gc2/App.php` with a comment and are read with a default. `clientSecret` never leaves the server.
- Worker-safe rules of `AGENTS.md` §4: thread `Connection`, no request state in statics, headers on the `Response`.
- Errors: `GC2Exception($message, $http, null, 'CODE')`; in `Oauth.php` use its existing `self::error(...)` OAuth form.
- Tests run in the dev container: `docker exec -w /var/www/geocloud2/app docker-dev-1 php vendor/bin/codecept run <suite> <Name>` (check `docker ps` for the container's current name).

## Review Focus

1. The provider is unreachable or slow during a login: the user gets a clear error (`502 PROVIDER_UNAVAILABLE`), not a stack trace or a hang beyond 5 s. → Task 1.
2. A token whose `database` claim is missing, empty or not a string: refused, no PHP warning, no login. → Task 2.
3. `gc2_properties` that is a string, a list or a number: ignored, the user's stored properties stay. → Task 2.
4. The same person logs in twice with a `preferred_username` that GC2 rewrites (upper case, an e-mail address): one sub-user, found again, not a second one or an error. → Task 3.
5. A replayed or stale browser step: `/openid/callback` with a used `state`, or `/openid/choose` with no login in progress, starts no session. → Task 4.

Not reachable by the tests, check by hand before merge: applying grants and memberships to a real database through `claim_acl.json` (Task 3, step 7), and a full round trip against a real Keycloak (Task 4, step 7).

## File Structure

| File | Responsibility |
|---|---|
| `app/inc/openid/ProviderConfig.php` (new) | Typed view of `App::$param['openIdConfig']`. |
| `app/inc/openid/ProviderTokenValidator.php` (new) | Metadata + JWKS (cached), signature, `exp`, `iss`, client, nonce. |
| `app/inc/openid/ProviderClaims.php` (new) | Pure reading of the claims: databases, owner, choices, name, e-mail, properties. |
| `app/inc/openid/ClaimAclSync.php` (new) | What `claim_acl.json` says for a set of claims (pure `plan`) and writing it (`apply`). |
| `app/inc/openid/ProviderLogin.php` (new) | Find or create the user, store properties, run the sync, return the users row. |
| `app/auth/api/controllers/OpenId.php` (new) | `/openid/start`, `/openid/callback`, `/openid/choose`. |
| `app/auth/api/templates/choose.html.twig` (new) | Database / role choice page. |
| `app/auth/api/templates/signin.html.twig`, `Auth.php`, `Device.php`, `Signin.php` | Provider button instead of the password form. |
| `app/auth/api/controllers/Signout.php` | Sign out at the provider, `/signout/done`. |
| `app/api/v4/controllers/Oauth.php`, `app/auth/types/GrantType.php` | Token-exchange grant. |
| `app/models/Session.php` | `setSessionVars` becomes public (no other change). |
| `app/tests/_support/openid_stub.php`, `app/tests/_support/Helper/OpenIdStub.php` (new) | Stub issuer for the api Cests. |

---

### Task 1: Provider config and token validation

**Files:**
- Create: `app/inc/openid/ProviderConfig.php`, `app/inc/openid/ProviderTokenValidator.php`
- Modify: `docker/conf/gc2/App.php` (add a commented `openIdConfig` block with every key of the spec's Configuration table)
- Test: `app/tests/unit/OpenIdProviderConfigTest.php`, `app/tests/unit/OpenIdProviderTokenValidatorTest.php`

**Interfaces:**
- Produces:
  - `final readonly class ProviderConfig` with public `string $clientId`, `?string $clientSecret`, `string $metaDataUri`, `string $scope` (default `'openid email profile'`), `string $label` (default `'OpenID'`), `array $trustedClientIds` (list of strings, default `[]`), `?string $logoutUri`.
  - `ProviderConfig::fromApp(?array $param = null): ?self` — `$param` defaults to `App::$param`; null when `openIdConfig` is missing or lacks `clientId` or `metaDataUri`.
  - `ProviderConfig::canBroker(): bool` — `clientSecret` is a non-empty string.
  - `ProviderConfig::exchangeClients(): array` — `[clientId, ...trustedClientIds]`.
  - `ProviderTokenValidator::__construct(ProviderConfig $config, \GuzzleHttp\ClientInterface $http)`
  - `ProviderTokenValidator::metadata(): array` — the provider's metadata document.
  - `ProviderTokenValidator::validate(string $jwt, array $allowedClients, ?string $nonce = null): \stdClass` — the claims.
  - Failures: `GC2Exception(…, 400, null, 'INVALID_PROVIDER_TOKEN')`; provider not reachable or answering non-JSON: `GC2Exception(…, 502, null, 'PROVIDER_UNAVAILABLE')`.

- [ ] **Step 1: Write the failing config test** — `OpenIdProviderConfigTest`:

```php
$this->assertNull(ProviderConfig::fromApp([]));
$this->assertNull(ProviderConfig::fromApp(['openIdConfig' => ['clientId' => 'gc2']]));
$c = ProviderConfig::fromApp(['openIdConfig' => ['clientId' => 'gc2', 'metaDataUri' => 'https://idp/.well-known/openid-configuration']]);
$this->assertSame('openid email profile', $c->scope);
$this->assertSame('OpenID', $c->label);
$this->assertFalse($c->canBroker());
$this->assertSame(['gc2'], $c->exchangeClients());
$c = ProviderConfig::fromApp(['openIdConfig' => ['clientId' => 'gc2', 'metaDataUri' => 'x', 'clientSecret' => 's', 'trustedClientIds' => ['portal']]]);
$this->assertTrue($c->canBroker());
$this->assertSame(['gc2', 'portal'], $c->exchangeClients());
```

- [ ] **Step 2: Write the failing validator test** — `OpenIdProviderTokenValidatorTest`. Helper in the test: generate an RSA key with `openssl_pkey_new`, build the JWK (`kty`, `kid`, `alg: RS256`, `use: sig`, `n`, `e` base64url from `openssl_pkey_get_details`), sign tokens with `JWT::encode($claims, $privateKey, 'RS256', $kid)`, serve metadata `{"issuer": "https://idp", "jwks_uri": "https://idp/jwks"}` and the JWKS through a Guzzle `MockHandler`. Use a metadata URI unique per test (the cache is keyed on it). Tests:

| Test | Token / setup | Expect |
|---|---|---|
| `testAcceptsTokenForTrustedClientByAud` | `iss: https://idp`, `aud: gc2`, `exp` +60 | claims returned, `->aud === 'gc2'` |
| `testAcceptsAudList` | `aud: ['account', 'gc2']` | accepted |
| `testAcceptsClientNamedInAzp` | `aud: account`, `azp: portal`, allowed `['gc2','portal']` | accepted |
| `testRejectsOtherClient` | `aud: account`, `azp: other` | `INVALID_PROVIDER_TOKEN` |
| `testRejectsWrongIssuer` | `iss: https://evil` | `INVALID_PROVIDER_TOKEN` |
| `testRejectsExpired` | `exp` −60 | `INVALID_PROVIDER_TOKEN` |
| `testRejectsWrongSignature` | signed with a second key, same `kid` | `INVALID_PROVIDER_TOKEN` |
| `testNonceMustMatchWhenGiven` | `nonce: a`, validate with `b`; and token without nonce, validate with `b` | both `INVALID_PROVIDER_TOKEN` |
| `testNonceIgnoredWhenNotGiven` | `nonce: a`, validate with null | accepted |
| `testRefetchesJwksOnceForUnknownKid` | first JWKS has key 1, token signed by key 2; handler queue: metadata, jwks(1), jwks(1+2) | accepted, queue empty |
| `testUnknownKidAfterRefetchIsRejected` | handler queue: metadata, jwks(1), jwks(1) | `INVALID_PROVIDER_TOKEN` |
| `testCachesMetadataAndJwks` | validate two good tokens; queue holds metadata and jwks once | both accepted |
| `testProviderDownIs502` | queue: `ConnectException` | code 502, `PROVIDER_UNAVAILABLE` |
| `testProviderAnswersGarbageIs502` | queue: `200 "<html>"` | `PROVIDER_UNAVAILABLE` |

- [ ] **Step 3: Run both, verify they fail** (class not found).

- [ ] **Step 4: Implement `ProviderConfig`.**

- [ ] **Step 5: Implement `ProviderTokenValidator`.** Cache through `app\inc\Cache` with keys `'openid_meta_' . md5($metaDataUri)` and `'openid_jwks_' . md5($metaDataUri)`, one hour. Keys with `JWK::parseKeySet($jwks, 'RS256')`. On an unknown `kid` drop the JWKS cache item, fetch once, retry once. The caller passes the Guzzle client; production callers construct it with `['timeout' => 5]`.

- [ ] **Step 6: Run both, verify they pass.**

- [ ] **Step 7: Commit** — `feat(openid): provider config and token validation`.

---

### Task 2: Reading the claims

**Files:**
- Create: `app/inc/openid/ProviderClaims.php`
- Test: `app/tests/unit/OpenIdProviderClaimsTest.php`

**Interfaces:**
- Consumes: the `stdClass` from `ProviderTokenValidator::validate()`.
- Produces `final readonly class ProviderClaims`:
  - `__construct(public \stdClass $claims)`
  - `allows(string $database, bool $asOwner): bool`
  - `choices(): ?array` — list of `['database' => string, 'owner' => bool]`, user entry before owner entry per database, in claim order; `null` when the `database` claim is `*` (the database must be typed).
  - `ownerAllowedFor(string $database): bool` — for the typed case.
  - `username(): string` — `preferred_username`; missing or empty throws `GC2Exception(…, 400, null, 'INVALID_PROVIDER_TOKEN')`.
  - `email(): ?string`
  - `properties(): ?\stdClass` — `gc2_properties` when it is a JSON object, else null.

- [ ] **Step 1: Write the failing test.** `c(array $claims)` builds `new ProviderClaims(json_decode(json_encode($claims)))`:

```php
// database list, no owner
$p = $this->c(['database' => 'a, b', 'preferred_username' => 'u']);
$this->assertTrue($p->allows('b', false));
$this->assertFalse($p->allows('c', false));
$this->assertFalse($p->allows('a', true));
$this->assertSame([['database' => 'a', 'owner' => false], ['database' => 'b', 'owner' => false]], $p->choices());

// owner on one of them
$p = $this->c(['database' => 'a,b', 'superuser' => 'b']);
$this->assertTrue($p->allows('b', true));
$this->assertFalse($p->allows('a', true));
$this->assertSame([['database' => 'a', 'owner' => false], ['database' => 'b', 'owner' => false], ['database' => 'b', 'owner' => true]], $p->choices());

// superuser never widens the database claim
$this->assertFalse($this->c(['database' => 'a', 'superuser' => 'z'])->allows('z', true));
$this->assertFalse($this->c(['database' => 'a', 'superuser' => '*'])->allows('z', true));
$this->assertTrue($this->c(['database' => 'a', 'superuser' => '*'])->allows('a', true));

// any database
$p = $this->c(['database' => '*', 'superuser' => 'a']);
$this->assertNull($p->choices());
$this->assertTrue($p->allows('whatever', false));
$this->assertTrue($p->ownerAllowedFor('a'));
$this->assertFalse($p->ownerAllowedFor('b'));

// Review Focus 2: unusable database claim allows nothing, without a warning
foreach ([[], ['database' => ''], ['database' => null], ['database' => ['a']], ['database' => 5]] as $claims) {
    $p = $this->c($claims);
    $this->assertFalse($p->allows('a', false));
    $this->assertSame([], $p->choices());
}

// Review Focus 3: properties only as an object
$this->assertEquals((object)['org' => 'acme'], $this->c(['gc2_properties' => ['org' => 'acme']])->properties());
foreach (['text', ['a', 'b'], 7, null, true] as $v) {
    $this->assertNull($this->c(['gc2_properties' => $v])->properties());
}
$this->assertNull($this->c([])->properties());

// name and e-mail
$this->assertSame('u', $this->c(['preferred_username' => 'u', 'email' => 'u@x.dk'])->username());
$this->assertNull($this->c(['preferred_username' => 'u'])->email());
$this->expectException(GC2Exception::class);
$this->c(['email' => 'u@x.dk'])->username();
```

- [ ] **Step 2: Run, verify it fails.**
- [ ] **Step 3: Implement `ProviderClaims`.** List items are trimmed; empty items dropped.
- [ ] **Step 4: Run, verify it passes.**
- [ ] **Step 5: Commit** — `feat(openid): read database, role and properties from provider claims`.

---

### Task 3: Provider login and the token-exchange grant

**Files:**
- Create: `app/inc/openid/ClaimAclSync.php`, `app/inc/openid/ProviderLogin.php`, `app/tests/_support/openid_stub.php`, `app/tests/_support/Helper/OpenIdStub.php`
- Modify: `app/auth/types/GrantType.php`, `app/api/v4/controllers/Oauth.php` (`post_index`, `getAssert`, the `OA\*` attributes for the grant enum and request body), `app/tests/api.suite.yml` (enable `\Helper\OpenIdStub`)
- Test: `app/tests/unit/OpenIdClaimAclSyncTest.php`, `app/tests/api/OpenIdTokenExchangeApiCest.php`

**Interfaces:**
- Consumes: `ProviderConfig`, `ProviderTokenValidator::validate()`, `ProviderClaims` (Tasks 1–2); existing `ClaimAcl`, `User::createUser/updateUser/getFullInheritance/toGroupArray`, `Layer::setPrivilegesOnAll/updatePrivileges`, `Session::createOAuthResponse`.
- Produces:
  - `ClaimAclSync::plan(?array $aclForDatabase, \stdClass $claims): array` → `['grants' => ?array, 'memberships' => ?array]`. `grants`: relation => `'read'|'write'` (empty grants dropped), null when no claim matches or there is no ACL. `memberships`: list of group names (may be empty), null when no membership key matches.
  - `ClaimAclSync::apply(string $database, string $subUser, array $plan): void` — non-null `grants`: all privileges to `none`, then set; non-null `memberships`: `usergroup` cleared, then set. Null parts untouched. A relation that does not exist is logged and skipped.
  - `ClaimAclSync::aclFor(string $database): ?array` — entry of `app/conf/claim_acl.json`; null when the file or the entry is missing.
  - `ProviderLogin::login(ProviderClaims $claims, string $database, bool $asOwner): array` — the users row (`SELECT * FROM users …`), after create / properties / sync. Throws `GC2Exception` 400 `DATABASE_NOT_ALLOWED`, 400 `OWNER_NOT_ALLOWED`, 404 `USER_NOT_FOUND` (owner account missing).
  - `GrantType::TOKEN_EXCHANGE = 'urn:ietf:params:oauth:grant-type:token-exchange'`
  - `Helper\OpenIdStub` (Codeception module): `startOpenIdStub(): void`, `stopOpenIdStub(): void`, `openIdToken(array $claims): string` (adds `iss`, `exp` +300 and `iat` when absent, signs with the run's key), `setStubIdToken(string $jwt): void` (what the stub's token endpoint will answer), `haveOpenIdStubConfigured(): bool` (true when `GET /api/v4/options` reports `open_id.metadata_uri === 'http://127.0.0.1:8099/metadata'`).

- [ ] **Step 1: Write the stub issuer.** `openid_stub.php` is a router for `php -S 127.0.0.1:8099`; it reads its state from the directory in env `OPENID_STUB_DIR`:
  - `GET /metadata` → `{"issuer":"http://127.0.0.1:8099","jwks_uri":"http://127.0.0.1:8099/jwks","authorization_endpoint":"http://127.0.0.1:8099/authorize","token_endpoint":"http://127.0.0.1:8099/token","end_session_endpoint":"http://127.0.0.1:8099/logout"}`
  - `GET /jwks` → contents of `jwks.json`
  - `POST /token` → `{"access_token":"stub","token_type":"Bearer","id_token":<contents of id_token.txt>}`
  
  `OpenIdStub::startOpenIdStub()` creates a temp dir under `app/tmp/`, generates an RSA key with a `kid` unique per run, writes `jwks.json`, starts the server with `proc_open` and waits until `/metadata` answers; `stopOpenIdStub()` terminates it and removes the dir.

- [ ] **Step 2: Write the failing unit test** — `OpenIdClaimAclSyncTest::testPlan…`, with `$acl = ['groups->editors' => ['__write' => ['public.roads'], '__read' => ['public.lakes'], '__membership' => ['editors_grp']], 'groups->viewers' => ['__read' => ['public.roads']]]` (confirm the key syntax against `ClaimAclTest` before writing; use the form that test uses):

```php
$none = ['grants' => null, 'memberships' => null];
$this->assertSame($none, ClaimAclSync::plan(null, $claims(['groups' => ['editors']])));
$this->assertSame($none, ClaimAclSync::plan($acl, $claims(['groups' => ['nobody']])));
$plan = ClaimAclSync::plan($acl, $claims(['groups' => ['editors']]));
$this->assertSame(['public.roads' => 'write', 'public.lakes' => 'read'], $plan['grants']);
$this->assertSame(['editors_grp'], $plan['memberships']);
$plan = ClaimAclSync::plan($acl, $claims(['groups' => ['viewers']]));
$this->assertSame(['public.roads' => 'read'], $plan['grants']);
$this->assertNull($plan['memberships']);   // no membership key matched: usergroup untouched
```

- [ ] **Step 3: Write the failing api Cest** — `OpenIdTokenExchangeApiCest`. Every test begins with `if (!$I->haveOpenIdStubConfigured()) { $scenario->skip('openIdConfig test block not in app/conf/App.php'); }` (the block is in the spec's Testing section). Setup test: start the stub, create an owner through `POST /api/v2/user` (database = its screenname, kept as `$this->db`). `exchange(array $claims, array $extra = [])` posts the grant with `subject_token = $I->openIdToken($claims)`, `subject_token_type = 'urn:ietf:params:oauth:token-type:id_token'`, `client_id = 'gc2-cli'`. Decode token payloads as `OauthGrantClaimsApiCest::claims()` does.

| Test | Request | Expect |
|---|---|---|
| `shouldCreateSubUserAtFirstLogin` | claims `aud: gc2-test, database: <db>, preferred_username: kc_user, email: kc@example.com, gc2_properties: {org: acme}`; body `database: <db>` | 201; `issued_token_type` = `urn:ietf:params:oauth:token-type:access_token`; access token claims `uid: kc_user`, `database: <db>`, `superUser: false`, `email: kc@example.com`, `properties: {org: acme}`; `refresh_token` present; `GET /api/v4/users/kc_user` with the owner's token → 200 |
| `shouldFindTheSameSubUserAgain` | same claims again | 201, same `uid`; owner's `GET /api/v4/users` lists `kc_user` once |
| `shouldKeepOneUserForARewrittenName` (Review Focus 4) | `preferred_username: Some.User@Example.com`, `email` the same, twice | both 201 with the same `uid`; listed once |
| `shouldLeavePropertiesWhenClaimIsAbsent` | `kc_user` without `gc2_properties` | token `properties` still `{org: acme}` |
| `shouldReplacePropertiesWhenClaimChanges` | `gc2_properties: {org: other}` | token `properties: {org: other}` |
| `shouldTakeTheOnlyDatabaseFromTheClaim` | no `database` in the body, claim names one | 201 |
| `shouldRequireDatabaseWhenClaimNamesSeveral` | claim `database: <db>,other`, none in body | 400 `invalid_request` |
| `shouldRefuseDatabaseNotInClaim` | claim `database: other`, body `<db>` | 400 `invalid_grant` |
| `shouldSignInAsOwner` | claim `superuser: <db>`, `gc2_properties: {role: admin}`, body `superuser: true` | 201; `uid: <db>`, `superUser: true`, `properties: {role: admin}` |
| `shouldRefuseOwnerWithoutClaim` | no `superuser` claim, body `superuser: true` | 400 `invalid_grant` |
| `shouldAcceptTokenOfATrustedClient` | `aud: account, azp: portal` | 201 |
| `shouldRefuseTokenOfAnotherClient` | `aud: account, azp: other` | 400 `invalid_grant` |
| `shouldRefuseExpiredAndForeignTokens` | `exp` −60; and a token signed with a throwaway key | 400 `invalid_grant` each |
| `shouldRefreshKeepingClaims` | refresh the token of the first test | access token still has `email` and `properties` |
| `shouldNotStartASession` | any good exchange | no `Set-Cookie: PHPSESSID` |
| `shouldCleanUp` | — | stop the stub |

- [ ] **Step 4: Run both, verify they fail** (unit: class not found; Cest: 400 unknown grant type, or skipped when the block is missing — then add the block to the local `app/conf/App.php` first; ask the owner, do not commit it).

- [ ] **Step 5: Implement `ClaimAclSync`.** `plan` uses `ClaimAcl::allTablePermissions`, `allMembershipKeys` and the ACL's `__membership` lists exactly as `Session::startWithToken()` does today; `apply` is that method's "Set grants" and "Set group" blocks moved, with an explicit `Connection(database: $database)` for `Layer`/`Table`. Rules are not planned or applied.

- [ ] **Step 6: Implement `ProviderLogin::login`.** Order: `allows()` check → owner: load the row with `screenname = database AND parentdb IS NULL`; sub-user: look up by e-mail when `username()` is one, else by `screenname = Model::toAscii(username)`, with `parentdb = database`, and create with a random password and `email()` when missing → store `properties()` when not null (both roles) → sub-user only: `ClaimAclSync::apply($database, $row['screenname'], ClaimAclSync::plan(ClaimAclSync::aclFor($database), $claims->claims))` → reload and return the row.

- [ ] **Step 7: Manual check of `apply`** (not covered by the Cests): add an entry for a local database to `app/conf/claim_acl.json`, exchange a token whose claims match it, and confirm in `settings.geometry_columns_join` / the users row that the privileges and `usergroup` are set; exchange one with other matching claims and confirm they are replaced; exchange one with no match and confirm nothing changed. Record the result in the task's report.

- [ ] **Step 8: Add the grant to `Oauth.php`.** `GrantType::TOKEN_EXCHANGE`; `getAssert`: `subject_token` (required string), `subject_token_type` (required, one of `urn:ietf:params:oauth:token-type:id_token`, `urn:ietf:params:oauth:token-type:access_token`), `client_id` (required), `client_secret`, `database`, `superuser` (boolean) optional. In `post_index`: no `ProviderConfig` → `unsupported_grant_type` (400); validate with `exchangeClients()`, no nonce; database = body or the single entry of `choices()`, else `invalid_request` (400); client lookup and secret check as the other grants; `ProviderLogin::login`; tokens from `Session::createOAuthResponse(db, uid, isSuperUser, false, userGroup, properties:, email:)` where `userGroup` is `User::getFullInheritance(User::toGroupArray($row['usergroup']), $db)` for a sub-user and null for the owner; add `issued_token_type`. Any `GC2Exception` from validation or login → `invalid_grant` (400), `PROVIDER_UNAVAILABLE` → 502. Extend the `OA\*` grant enum and request schema.

- [ ] **Step 9: Run** `unit OpenIdClaimAclSyncTest`, `api OpenIdTokenExchangeApiCest`, `api OauthGrantClaimsApiCest`, `api OAuthManagementCest`; all pass.

- [ ] **Step 10: Commit** — `feat(oauth): token-exchange grant for an external OpenID provider`.

---

### Task 4: Brokering on the sign-in page

**Files:**
- Create: `app/auth/api/controllers/OpenId.php`, `app/auth/api/templates/choose.html.twig`
- Modify: `app/auth/api/templates/signin.html.twig`, `app/auth/api/controllers/Auth.php`, `Device.php`, `Signin.php` (pass the provider label to the template), `app/models/Session.php` (`setSessionVars` → `public static`), `public/index.php` (add `'openid'` to the auth path list at the top of the handler)
- Test: `app/tests/api/OpenIdBrokerApiCest.php`; adapt `DeviceFlowApiCest` and any Cest asserting the password form or the social links so they assert the provider button instead when `haveOpenIdStubConfigured()`.

**Interfaces:**
- Consumes: Tasks 1–3; `RedirectUri::check`, `AbstractSocialLogin::returnLocation` (make a copy of the three-line rule or call it statically).
- Produces:
  - Route `#[Controller(route: 'openid/(start)|(callback)|(choose)', scope: Scope::PUBLIC)]`, methods `get_start`, `get_callback`, `post_choose`.
  - Template variable `openid_label` (string, empty when the provider cannot broker) in every render of `signin.html.twig`.
  - Session keys: `openid_state`, `openid_nonce`, `openid_verifier`, `openid_return_query`, `openid_parent_db`, `openid_redirect_uri`, `openid_action`, `openid_claims` (the claims as JSON while a choice is pending), `openid_id_token` (kept after login, for Task 5).

- [ ] **Step 1: Write the failing Cest** — `OpenIdBrokerApiCest`, skipping as in Task 3, redirects not followed. Setup: start the stub, create an owner (`$this->db`).

| Test | Steps | Expect |
|---|---|---|
| `shouldShowProviderButtonInsteadOfPasswordForm` | `POST /signin` as the device page does | contains `/openid/start` and `Continue with Test IdP`; contains neither `type="password"` nor `/github/start` |
| `shouldSendTheBrowserToTheProvider` | `GET /openid/start?client_id=gc2-cli&response_type=code&action=signin&parentdb=<db>` | 302 to `http://127.0.0.1:8099/authorize?…` with `client_id=gc2-test`, `response_type=code`, `scope=openid`, non-empty `state`, `nonce`, `code_challenge`, `code_challenge_method=S256`, `redirect_uri=<host>/openid/callback` |
| `shouldRefuseUnregisteredRedirectUri` | start with `redirect_uri=https://evil.example/` and no `action` | 200 with "redirect_uri is not allowed"; no `Location` |
| `shouldSignInAndReturnToAuth` | start (keep the cookie; read `state` and `nonce` from `Location`); `setStubIdToken(openIdToken([aud: gc2-test, nonce, database: <db>, preferred_username: broker_user, email]))`; `GET /openid/callback?code=x&state=<state>` | 302 to `/auth?…` with the original query; then `GET /auth?…` with the cookie → an answer carrying `code=`; exchanging it at `/api/v4/oauth` gives a token with `uid: broker_user`, `database: <db>` |
| `shouldRefuseWrongNonce` | as above, token with another nonce | 200 with an error text; `GET /auth?…` with the cookie still shows the sign-in page |
| `shouldRefuseReplayedState` (Review Focus 5) | repeat the callback of the happy path with the same `state` | "Invalid OAuth state"; no new session |
| `shouldOfferChoiceForSeveralDatabases` | start without `parentdb`; token `database: <db>,other`, `superuser: <db>` | 200 page listing `<db>`, `<db>` as owner, `other`; not signed in yet |
| `shouldSignInWithTheChosenDatabase` | then `POST /openid/choose` `database=<db>&owner=0` | 302 to `/auth?…`; resulting token `uid: broker_user` |
| `shouldSignInAsOwnerWhenChosen` | choice again, `owner=1` | resulting token `uid: <db>`, `superUser: true` |
| `shouldRefuseChoiceTheClaimsDoNotAllow` | `POST /openid/choose` `database=other2` | error text, not signed in |
| `shouldRefuseChoiceWithoutPendingLogin` (Review Focus 5) | fresh cookie jar, `POST /openid/choose` | error text, not signed in |
| `shouldAskForDatabaseWhenClaimIsAny` | token `database: *`, no `parentdb` | page with a text field for the database; choosing `<db>` signs in |
| `shouldRefuseParentDbNotInClaim` | start with `parentdb=<db>`, token `database: other` | error text, not signed in |
| `shouldCleanUp` | — | stop the stub |

- [ ] **Step 2: Run, verify it fails** (404 on `/openid/start`).

- [ ] **Step 3: Sign-in page.** `Auth.php`, `Device.php` and every `signin.html.twig` render in `Signin.php` pass `openid_label` = `ProviderConfig::fromApp()?->canBroker() ? $config->label : ''`. In the template, `{% if openid_label %}` renders only the link `Continue with {{ openid_label }}` to `/openid/start` with the same query the social links carry (`client_id`, `parentdb`, `response_type`, `redirect_uri`, `state`, `code_challenge`, `code_challenge_method`, `action`); `{% else %}` keeps today's form and social block unchanged.

- [ ] **Step 4: Implement `OpenId::get_start`.** As `AbstractSocialLogin::get_start` (redirect check, keep the return parameters in the session under the `openid_` keys), plus `nonce` and a PKCE verifier; redirect to the metadata's `authorization_endpoint`. Not configured for brokering → a plain message, no redirect.

- [ ] **Step 5: Implement `OpenId::get_callback` and `post_choose`.** Callback: check and unset the state; exchange the code at the metadata's `token_endpoint` (`client_id`, `client_secret`, `code`, `redirect_uri`, `code_verifier`); `validate($idToken, [$config->clientId], $nonce)`; then decide: `openid_parent_db` set → must be allowed, sub-user role; exactly one entry in `choices()` → that one; otherwise keep the claims and the ID token in the session and render `choose.html.twig` (list of choices, or a text field plus an "as owner" checkbox when `choices()` is null). `post_choose` reads the pending claims, checks `allows(database, owner)` — for the typed case also `ownerAllowedFor` — and finishes. Finishing = `ProviderLogin::login` → `Session::setSessionVars($row, 'public')` → `$_SESSION['openid_id_token']` → unset the pending keys → redirect to the return location. Any failure prints an escaped message and leaves no `$_SESSION['auth']`.

- [ ] **Step 6: Run** `api OpenIdBrokerApiCest`, `api DeviceFlowApiCest`, `api OAuthManagementCest`, `unit SocialLoginReturnTest`; all pass, with and without the test block in `App.php` (the Cests of this plan skip without it; the others must pass in both states).

- [ ] **Step 7: Manual check against a real Keycloak** when one is available: sign in from Vidi's `openid.html` and from `gc2 login --flow device`. If none is available, say so in the task's report; do not claim it.

- [ ] **Step 8: Commit** — `feat(auth): sign in through an OpenID provider on GC2's sign-in page`.

---

### Task 5: Sign out at the provider

**Files:**
- Modify: `app/auth/api/controllers/Signout.php`, `public/index.php` only if the route form needs it
- Test: `app/tests/api/OpenIdSignoutApiCest.php`

**Interfaces:**
- Consumes: `$_SESSION['openid_id_token']` (Task 4), `ProviderTokenValidator::metadata()`, `ProviderConfig::$logoutUri`.
- Produces: route `signout/[action]` with `get_index` (as today, plus the provider step) and `get_done`; session keys `signout_return`, `signout_state` in a fresh session.

- [ ] **Step 1: Write the failing Cest** (skips as in Task 3; signs in through the broker as Task 4's happy path, with a client that has a registered redirect URI):

| Test | Steps | Expect |
|---|---|---|
| `shouldSignOutAtTheProvider` | `GET /signout?redirect_uri=<registered>` with the provider session | 302 to `http://127.0.0.1:8099/logout?…` with `id_token_hint=<the id token>`, `post_logout_redirect_uri=<host>/signout/done`, non-empty `state`; `GET /auth?…` with the old cookie shows the sign-in page |
| `shouldReturnToTheClientAfterwards` | `GET /signout/done?state=<state>` with the new cookie | 302 to `<registered>` |
| `shouldFallBackToRootOnWrongState` | `GET /signout/done?state=nope` | 302 to `/` |
| `shouldFallBackToRootForUnregisteredRedirect` | sign out with `redirect_uri=https://evil.example/`, then done | 302 to `/` |
| `shouldSignOutLocallyForAPasswordSession` | session from `/api/v2/session/start`, `GET /signout?redirect_uri=<registered>` | 302 straight to `<registered>`, as today |

- [ ] **Step 2: Run, verify it fails.**
- [ ] **Step 3: Implement.** In `get_index`, after validating `redirect_uri` and before stopping the session, read `openid_id_token`. Without it: today's behaviour. With it: stop the session, start a fresh one holding `signout_return` (the validated address) and a random `signout_state`, redirect to the metadata's `end_session_endpoint`, or `logoutUri` when the metadata has none; neither → today's behaviour. `get_done`: state matches → redirect to `signout_return`, else `/`; clear both keys.
- [ ] **Step 4: Run** `api OpenIdSignoutApiCest` and the Cests that use `/signout` (`grep -l signout app/tests/api`); all pass.
- [ ] **Step 5: Commit** — `feat(auth): sign out at the OpenID provider`.

---

### Task 6: Documentation and hand-over

**Files:**
- Modify: `docs/pages` (the page that documents `openIdConfig` / login; find it with `grep -rl openIdConfig docs/pages`, or add `docs/pages/…/openid.rst` next to the other configuration pages and link it from the index), `docs/superpowers/specs/2026-12-09-openid-login-v4-design.md` (Status, Deviations)

- [ ] **Step 1: Write the user documentation**, covering: the `openIdConfig` keys; the claims `database`, `superuser`, `preferred_username`, `email`, `gc2_properties`; that the provider button replaces the password form and GC2's e-mail one-time code when `clientSecret` is set, while the password grant keeps working; `claim_acl.json` and the rule "a match replaces hand-set rights, no match leaves them"; the two addresses to register at the provider (`<host>/openid/callback`, `<host>/signout/done`); the exchange call with a request and an answer; the up-to-25-hour window after access is removed at the provider.
- [ ] **Step 2: Build the docs** with the project's Sphinx command and fix warnings in the new page.
- [ ] **Step 3: Update the spec**: Status → implemented on `feat/openid-login-v4`; list every deviation made during Tasks 1–5.
- [ ] **Step 4: Run the full suites once, foreground**: `codecept run unit`, then `codecept run api`. Report failures with their output; known unrelated ones (`SeedRealBinaryTest`, the three Search Cests without OpenSearch) are named as such, not hidden.
- [ ] **Step 5: Commit** — `docs(openid): provider login, claims and token exchange`.
- [ ] **Step 6: Tell the downstream projects** what changed (Vidi session, SDK/MCP generators): the new grant type and its fields, `issued_token_type`, the sign-out redirect, the two provider addresses. Do not merge or push; present the options to the owner.
