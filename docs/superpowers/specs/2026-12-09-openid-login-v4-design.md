# OpenID provider login for v4 — design

Date: 2026-12-09
Status: implemented on `feat/openid-login-v4` (see "Deviations"). User
documentation: `docs/pages/advanced/openid.rst`.

## Intent

Vidi, the GC2 App and gc2-cli are token based on v4 and no longer start
sessions. Login through an external OpenID provider (Keycloak) only exists as
`POST /api/v2/session/token`, which answers with a session. v4 has no
counterpart, so installations that sign in through Keycloak cannot use the v4
clients.

This design gives v4 two ways in:

1. **Brokering** (main path). GC2's own sign-in page offers "Continue with
   <provider>". GC2 sends the browser to the provider, receives the answer,
   maps the user and continues its ordinary code flow or device flow. Clients
   do not change: they keep running GC2's flow against `/auth` and
   `/api/v4/oauth` and get ordinary GC2 tokens.
2. **Token exchange** (supplement). A client that already holds a token from
   the provider (Vidi embedded in a portal with single sign-on, a backend
   acting for a user) trades it for GC2 tokens at `POST /api/v4/oauth`. This is
   the v4 version of `/api/v2/session/token`.

The v4 API itself never accepts provider tokens. Every route keeps validating
GC2's own token, to which uid, database, superUser, the rate limit, key/value
ownership and privileges are bound.

## Decisions made by the owner

- Sub-users are created at the first login.
- GC2's ACL is part of the design: a sub-user created at first login gets its
  access from the token's claims through `claim_acl.json`.
- The `superuser` claim keeps its v2 meaning: the caller is signed in **as the
  database owner account** (uid = database name, `superUser` true).
- When a claim matches, the claims govern, as in v2: the sub-user's layer
  privileges and user group are reset and set from the claims at every login.
- When **no** claim matches, the sub-user is left unchanged, as in v2. Rights
  can therefore still be set directly in GC2 for such users. In short: a
  `claim_acl.json` match replaces rights set by hand in GC2; no match leaves
  the sub-user as it is.
- Sub-users are matched as in the v2 login: an e-mail-shaped
  `preferred_username` is matched against the e-mail of the database's
  sub-users, otherwise against the user name. `email_verified` is not checked.
  The provider realm must therefore control user names and e-mails (no free
  self-registration, user names and e-mails not editable by the users);
  otherwise a provider user could be matched to an existing GC2 sub-user with
  the same name or e-mail. The user documentation states this as a requirement
  for the administrator. (Decided 2026-12-10.)
- Matching on the provider's `sub`, stored on the user row, is to be built
  later (decided 2026-12-10); see "Follow-ups".
- Geofence rules from claims (`__rules`) are not part of this.
- `properties` come from a provider claim named `gc2_properties`.
- A GC2 refresh token is not re-checked against the provider or the users
  table. Access that was removed at the provider can live on until the tokens
  expire (see "Lifetimes").
- Sign out in GC2 also signs out at the provider.
- `claim_acl.json` stays a file on the server for now.
- `/api/v2/session/token` is not changed by this work, including how it
  validates the provider's token.
- Token exchange accepts tokens issued to a **configured list** of provider
  clients (`openIdConfig.trustedClientIds`).
- "As owner" is offered on the choice page only when the token's `superuser`
  claim covers the database.
- `gc2_properties` is stored on an owner login too.
- When the provider login is configured, its button **replaces** GC2's own
  password form on the sign-in page.
- The password grant of `/api/v4/oauth` stays, also on such servers.

Everything under "Design" that is not in this list is the author's call and is
marked *(call)*.

## Goals

- `openid.html` in Vidi, the GC2 App and gc2-cli sign in through the provider
  with their existing code/device flow, unchanged.
- The GC2 token carries `uid`, `database`, `superUser`, `userGroup`, `email`
  and `properties` as today.
- A documented exchange call for clients that hold a provider token.
- One implementation of "provider claims → GC2 user and access", shared by
  brokering and exchange.

## Non-goals

- Accepting provider tokens on v4 routes.
- Changing or removing `/api/v2/session/token`, `/api/v2/session/nonce` or
  `/api/v2/database/search`.
- More than one OpenID provider per installation. `openIdConfig` is a single
  block today and stays so.
- Managing `claim_acl.json` through the API.
- Geofence rules from claims.
- Re-validation on refresh, back-channel logout, provider-initiated logout.

## What exists

- `app/models/Session.php` `startWithToken()` — the v2 path. Finds the sub-user
  by `preferred_username` + database, creates it if missing, runs the ACL sync,
  starts a session.
- `app/inc/ClaimAcl.php` — evaluates `app/conf/claim_acl.json` (keyed by
  database) against a token's claims: table grants (`__read`, `__write`),
  memberships (`__membership`), rules (`__rules`). Unit tested
  (`ClaimAclTest`).
- `app/auth/api/controllers/AbstractSocialLogin.php` with `Google`, `Github`,
  `Gitlab` — the brokering pattern: `/<provider>/start` stores the `/auth`
  query and a CSRF state in the session and redirects; `/<provider>/callback`
  checks state, finds or creates the user by verified e-mail, sets the session
  and returns to `/auth` (code flow) or `/device` (device flow).
- `app/auth/api/controllers/Auth.php` — with a session, mints the code or token
  through `Session::createOAuthResponse()`.
- `app/api/v4/controllers/Oauth.php` — grants `password`, `authorization_code`,
  `refresh_token`, `device_code`. The body is validated against a fixed list of
  grant types.
- `app/auth/api/controllers/Signout.php` — destroys the session and redirects
  to a registered `redirect_uri`.
- `app/api/v4/controllers/Options.php` — exposes the public part of
  `openIdConfig` (`client_id`, `auth_uri`, `token_uri`, `logout_uri`,
  `metadata_uri`, `scope`, `redirect_uris`).

## Design

### Shared: validating a provider token

New `app/inc/openid/ProviderTokenValidator` *(call)*, used by both paths.

- Reads the provider metadata from `openIdConfig.metaDataUri` and the JWKS from
  its `jwks_uri`. Both are cached (key on the metadata URI, one hour) and
  fetched again once when a token names an unknown `kid` *(call)*. The HTTP
  client is injected so the unit tests can serve a JWKS.
- Verifies signature and `exp`, and that `iss` equals the metadata's `issuer`.
- Audience: the token must be for a client GC2 trusts. Brokering: GC2's own
  client, `openIdConfig.clientId`. Exchange: `openIdConfig.clientId` or one of
  `openIdConfig.trustedClientIds`. When the token has `azp`, it must be one of
  these clients; only a token without `azp` is matched on `aud` (string or
  list) *(call: Keycloak access tokens often carry `aud: account` and name the
  client in `azp`; see Deviations)*.
- Brokering also verifies `nonce` against the value GC2 put in the session.
- Returns the claims as an object, the form `ClaimAcl` takes.

### Shared: claims → GC2 identity and access

New `app/inc/openid/ProviderLogin` *(call)* with one entry point: validated
claims + wanted database + wanted role in, a users row out. The logic is moved
out of `Session::startWithToken()`; v2 keeps calling its own copy so it does
not change.

| GC2 | Claim | Rule |
|---|---|---|
| database | `database` | Comma separated list or `*`. The wanted database must be in it. |
| owner login | `superuser` | Comma separated list or `*`. Only when the caller asks for the owner role and the database is in it. |
| uid (sub-user) | `preferred_username` | Looked up as e-mail when it is one, otherwise as screenname, with `parentdb` = database. As v2. |
| uid (owner) | — | The owner account: screenname = database, `parentdb` null. |
| email | `email` | Used when the sub-user is created. |
| groups, privileges | any, through `claim_acl.json` | See below. |
| properties | `gc2_properties` | See below. |

**Creation.** A sub-user that does not exist is created with a random password
and the token's e-mail, as v2 does.

**ACL sync** (sub-users only, at every login, both paths):

- No `claim_acl.json` entry for the database, or no claim matches: nothing is
  changed.
- Grants match: all the sub-user's layer privileges are set to `none`, then the
  matched relations are set to `read` or `write`. Rights set by hand in GC2 on
  such a user are overwritten at the next login. This must be stated in the
  user documentation.
- Memberships match: `usergroup` is cleared and set to the matched groups.
- `__rules` is ignored.
- Grants and memberships are evaluated independently (`allTablePermissions`
  and `allMembershipKeys`), as today.

**Properties.** When the token has `gc2_properties` and it is a JSON object, it
is stored in `users.properties` of the sub-user at login, so the session, the
token and later reads agree *(call)*. When the claim is absent the row is left
as it is *(call)*. An owner login stores the claim on the owner account's row
in the same way. The owner account is shared, so its properties are those of
whoever signed in as owner last; a token already issued keeps the properties
it was minted with.

**Result.** The users row, from which the session variables are set exactly as
`Session::setSessionVars()` does, including the expanded group inheritance
(`User::getFullInheritance`). The existing social login sets the raw
`usergroup` instead; the provider login must not copy that *(call)*.

### Path 1: brokering

New controller `app/auth/api/controllers/OpenId.php` on `/openid/start` and
`/openid/callback` *(call)*, scope PUBLIC, following `AbstractSocialLogin`.
`openid` is added to the path list in `public/index.php` that routes to the
auth controllers.

GC2 is a confidential client of the provider here, so `openIdConfig` gets two
new server-only keys: `clientSecret` and `label` (the button text). `Options`
already exposes named keys only, so the secret stays on the server. The
callback URL `<host>/openid/callback` must be registered at the provider.

Flow:

1. The client opens `/auth?response_type=code&client_id=…[&parentdb=…]` as
   today. When `openIdConfig` has a `clientSecret`, `signin.html.twig` shows
   "Continue with <label>" **instead of** the password form and the social
   buttons. The device sign-in page does the same. An installation that has
   `openIdConfig` without a `clientSecret` (set up for v2 only) keeps the
   password form, since brokering cannot work there *(call)*. The password
   grant of `/api/v4/oauth` is not affected. GC2's e-mail one-time code
   (`two_factor` on the client) belongs to the password form and is therefore
   not used on such a server; a second factor is the provider's business.
2. `/openid/start` checks the `redirect_uri` as the social start does, stores
   the return query, the wanted database, a state and a nonce in the session,
   and redirects to the provider's authorization endpoint with
   `scope` = `openIdConfig.scope`, `state`, `nonce` and PKCE *(call)*.
3. `/openid/callback` checks the state, exchanges the code at the provider's
   token endpoint and validates the ID token (with nonce).
4. Database and role:
   - `parentdb` was given: it must be allowed by the `database` claim.
   - Not given and the claims allow exactly one choice: that one.
   - Otherwise a page lists the choices; with `*` the user types the database.
   - A database that the `superuser` claim covers is offered twice: as the
     user, and as owner. Without that claim "as owner" is never shown, and a
     request for it is refused.
5. `ProviderLogin` returns the row; the session is set; the ID token is kept
   in the session for sign out.
6. The browser returns to `/auth` or `/device` with the original query, and
   the existing code mints the code or token.

A GC2 token is always for one database: it is signed with that database's key.

### Path 2: token exchange

`POST /api/v4/oauth`, RFC 8693:

```json
{
  "grant_type": "urn:ietf:params:oauth:grant-type:token-exchange",
  "subject_token": "<provider token>",
  "subject_token_type": "urn:ietf:params:oauth:token-type:id_token",
  "client_id": "<GC2 client>",
  "database": "mydb",
  "superuser": false
}
```

- `subject_token_type` may be `…:id_token` or `…:access_token`; both are JWTs
  validated the same way *(call)*.
- `database` is a GC2 extension. It may be left out when the `database` claim
  names exactly one database. `superuser` is a GC2 extension, default false.
- `client_id` is looked up in that database; a confidential client also sends
  `client_secret`. As for the other grants.
- Answer: the ordinary token response (`access_token`, `refresh_token`,
  `token_type`, `expires_in`, `scope`) plus
  `"issued_token_type": "urn:ietf:params:oauth:token-type:access_token"`.
- Errors in the endpoint's existing OAuth form: `invalid_grant` (400) for a
  token that does not validate or a database/role the claims do not allow,
  `invalid_client` (401), `unsupported_grant_type` when `openIdConfig` is not
  set *(call)*.
- No session is started.

`GrantType` gets the new case, `getAssert()` the new fields, and the OpenAPI
enum and request schema are extended. Older servers reject the new grant type
(400 for a JSON body, 401 `unsupported_grant_type` for a form-encoded one); a
client must be ready to fall back.

### Sign out

`/signout` today: validate `redirect_uri`, destroy the session, redirect.

New: when the session was started through the provider and the metadata has an
`end_session_endpoint` (else `openIdConfig.logoutUri`), `/signout` destroys the
GC2 session and redirects to that endpoint with `id_token_hint` and
`post_logout_redirect_uri` = `<host>/signout/done` *(call)*. The validated
`redirect_uri` is kept in a fresh session and used by `/signout/done` to send
the browser on. One post-logout URI per installation is registered at the
provider, not one per client.

A client that signed in by token exchange never had a GC2 session. It signs out
at the provider itself (`open_id.logout_uri` from `/api/v4/options`) and
discards its GC2 tokens.

### Lifetimes

Access tokens live one hour, refresh tokens 24 hours, and a refresh does not
issue a new refresh token. The refresh grant re-mints from the refresh token's
own claims. A user disabled at the provider, or whose groups changed, keeps the
access from the last login for up to about 25 hours. Accepted by the owner.

### Found while reading, fixed separately

Three grants in `/api/v4/oauth` dropped user claims that Vidi's editor reads:
the password grant left out `email`, the code grant built its refresh token
without `email` and `properties` (so a refreshed access token lost both), and
the device grant issued both tokens without them. Fixed on branch
`fix/oauth-grant-properties-email` and guarded by `OauthGrantClaimsApiCest`;
the provider login builds on that.

## Configuration

`docker/conf/gc2/App.php`, block `openIdConfig`:

| Key | Status | Use |
|---|---|---|
| `clientId`, `metaDataUri`, `scope`, `authUri`, `tokenUri`, `logoutUri`, `host`, `redirectUris` | existing | as today; still exposed by `/api/v4/options` |
| `clientSecret` | new, server only | brokering; its presence turns the button on |
| `label` | new | button text, default "OpenID" |
| `brokerClientId` | new, optional | a separate confidential provider client for GC2's own sign-in page; `clientSecret` is its secret; defaults to `clientId` |
| `trustedClientIds` | new, optional | list of further provider clients whose tokens the exchange accepts; without it only `clientId` and `brokerClientId` |

`app/conf/claim_acl.json` is unchanged in place and shape.

## Testing

- Unit: `ProviderTokenValidator` with a locally generated RSA key and an
  injected JWKS (good token, wrong issuer, wrong audience, expired, wrong
  nonce, unknown `kid` refetch).
- Unit: `ProviderLogin` claim mapping (database list and `*`, owner role,
  `gc2_properties` present/absent/not an object).
- Unit or api with a real database: ACL sync — first login creates the
  sub-user with the claimed access; a later login with other claims replaces
  it; a login with no matching claim leaves it.
- Api Cests for the exchange grant, the brokering round trip and sign out run
  against a stub issuer: a router script served by `php -S 127.0.0.1:8099`
  that the Cest starts inside the dev container, with a key pair generated per
  run. They need this block in the local `app/conf/App.php` and skip
  themselves when `/api/v4/options` does not report it:
  `"openIdConfig" => ["clientId" => "gc2-test", "clientSecret" => "test",
  "metaDataUri" => "http://127.0.0.1:8099/metadata", "scope" => "openid",
  "label" => "Test IdP", "trustedClientIds" => ["portal"]]`.
- Applying grants and memberships to the database (the part moved from v2) is
  not reached by the Cests, because `claim_acl.json` is keyed by database name
  and the test databases are created per run. The decision logic is unit
  tested; the application is a manual check.
- Brokering against a real Keycloak is a manual check.

## Downstream

- Vidi: `openid.html` keeps its code flow; the exchange call and the sign-out
  behaviour go into `MIGRATION_V4.md`.
- SDK and MCP generators: new `grant_type` value and request fields in OpenAPI.
- GC2 App and gc2-cli: no change; the button appears on GC2's pages.
- User documentation (`docs/pages`): the claims, `claim_acl.json`, and that
  claims overwrite hand-set rights when they match.

## Open questions

None. The four questions of the first draft (audience on exchange, owner role
in brokering, `gc2_properties` on an owner login, button next to or instead of
the password form) are answered under "Decisions made by the owner".

## Deviations

Made during implementation, each with its reason.

- **JWKS refetch is throttled.** For an unknown key id the key set is fetched
  again at most once per 60 seconds per metadata address; within that window a
  token with an unknown key id is refused without a fetch. Reason: tokens with
  random key ids must not make every request hit the provider. Cost: after a
  key rotation, tokens signed with the new key can be refused for up to 60 s.
  The key id is read from the token header before the key set is consulted.
- **Client check: `azp` first.** When `azp` is present it must be a listed
  client; `aud` is used only when `azp` is absent. A non-string `azp` or `aud`
  entry is refused (`INVALID_PROVIDER_TOKEN`). Reason: the exchange accepts
  tokens of the clients listed; a token issued to another client is not one of
  them even when its `aud` happens to name a listed client.
- **60 s clock tolerance.** `exp`, `nbf` and `iat` are checked with a 60 s
  leeway, set around the decode only and restored afterwards (the library's
  setting is shared with GC2's own token decoding). Reason: a provider clock
  slightly ahead would refuse a freshly minted ID token.
- **Key-set handling.** Only the JWKS entry whose `kid` is the token's is
  parsed, so an entry the library cannot read does not break validation. A key
  set without usable `keys` is not cached and answers `502 PROVIDER_UNAVAILABLE`.
  The token header must carry a `kid`.
- **Database name checked on every path.** The exchange grant refuses a
  `database` that is not `^[A-Za-z0-9_\-]+$` with `400 invalid_request`;
  `ProviderLogin::login` refuses it too (`DATABASE_NOT_ALLOWED`), as
  AGENTS.md §3 asks for every id segment. An unexpected error while finding
  the user, storing properties or applying the ACL is logged and answered
  `500 server_error` with a fixed description; a user that cannot be created
  is answered `400 invalid_grant`.
- **Choice page and session id.** The choice page carries a random token kept
  with the pending claims; a choice without the matching token is refused and
  abandons the pending login. The session id is renewed when the provider
  sign-in completes.
- **A provider token without `exp` is refused.** Reason: the JWT library only
  checks `exp` when present, so such a token would never expire.
- **Stub issuer keys are reused in the tests.** The stub's key pair and key id
  are generated once under `app/tmp/openid-stub/` and reused by every run and
  Cest, not generated per run as "Testing" says. Reason: the 60 s refetch
  cooldown would refuse the new key id of a second run within a minute. Key
  rotation is covered by the unit tests.
- **Group memberships are computed exactly as in v2.** A matching key without
  `__membership` clears the groups; the groups are the merged `__membership`
  lists of all matching keys. The plan's first unit test expected otherwise;
  the spec's "as in v2" won.
- **Sub-user lookup order.** When `preferred_username` is e-mail-shaped, the
  sub-user is looked up by e-mail first and, if not found, by the screen name
  that `User::createUser()` derives from the name; otherwise by that screen
  name only (both with `parentdb` = database). v2 looks up either by e-mail or
  by the raw name. Reason: a sub-user that a first login created from an
  e-mail-shaped or rewritten name must be found again at the next login.
- **Exchange when the provider is unreachable.** The grant answers `502` with
  `"error": "temporarily_unavailable"` when the provider's metadata or key set
  cannot be fetched (the spec listed only `invalid_grant`, `invalid_client`
  and `unsupported_grant_type`). `unsupported_grant_type` (no `openIdConfig`)
  is answered with 400. `invalid_grant` also covers errors from finding or
  creating the user.
- **`Auth.php` and `Device.php` were not changed.** Only `Signin.php` renders
  the sign-in template; it computes the provider label on the server and
  passes it last, so a posted value cannot replace it. The device flow shows
  the same page through `Signin`.
- **The OpenID endpoints empty the session only when this browser started a
  provider login.** `/openid/callback` without a stored state and
  `/openid/choose` without pending claims answer with a message and leave the
  session alone. Reason: a request that is not part of a login must not sign
  the browser out.
- **Sign-out route** is `signout/(done)` (action form), not `signout/[action]`,
  so `/signout` dispatches to `get_index` and `/signout/done` to `get_done` in
  one controller.
- **Sign-out when the metadata cannot be fetched**: the user is signed out of
  GC2 only. `logoutUri` is used when the metadata has no
  `end_session_endpoint`, not on an outage.
- Along the way the user model's and database model's queries on the
  user-creation path were changed to bound parameters and quoted identifiers.

- **Separate broker client (owner decision 2026-12-10).** The browser-side
  v2 login needs `clientId` to be a public client at the provider, while
  brokering needs a confidential one. `brokerClientId` names the client the
  sign-in page uses (authorization request, code exchange, ID token audience);
  `clientId` is left to the browser-side login and `/api/v4/options`. Found in
  the first run against a real Keycloak.

## Follow-ups

- Match sub-users on the provider's `sub`, stored on the user row, instead of
  (or before) `preferred_username` / e-mail (decided 2026-12-10, to be built
  later). Sub-users created by the v2 login must still be found.

## Not verified

- No automated round trip against a real Keycloak; all Cests run against the
  stub issuer. The owner signed in through the broker against a local Keycloak
  on 2026-12-10 (start, callback and code issue worked); token exchange and
  sign-out were not tried there.
- Behaviour without `openIdConfig` was not run (the local test block cannot be
  switched off); only the unchanged template branch and code reading.
- The metadata-outage and `logoutUri` paths of sign-out were read, not run.
- `aclFor → apply` with a real `claim_acl.json` entry was not run end to end
  over HTTP; the decision logic (`plan`) and `apply` are unit tested.

## Known limitations

- Pending choice-page claims do not expire before the session does.
- `/openid/start` ends an existing GC2 session in that browser.
- The session id is renewed only for the provider sign-in; the other GC2
  sign-ins keep theirs.
