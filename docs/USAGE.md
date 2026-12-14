# Usage

> **S1 core.** The token store, the issuer, revoker, query and authenticator services and the two console commands
> work today (`enabled: true`). The firewall authenticator (S2), the pages (S3), the bridges (S4) and the HTTP API (S5)
> follow; each section says from which slice it works (contract 221-A §3–§6).

## Table of contents

- [In a standard Symfony application](#in-a-standard-symfony-application)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)
- [Issuing, checking and revoking tokens (S1)](#issuing-checking-and-revoking-tokens-s1)
- [Console commands (S1)](#console-commands-s1)
- [Events (S1)](#events-s1)
- [Protecting your own API](#protecting-your-own-api)
- [Account and operator pages (S3)](#account-and-operator-pages-s3)
- [FrankenPHP worker mode](#frankenphp-worker-mode)
- [Translations](#translations)

## In a standard Symfony application

Zero configuration beyond `enabled: true` and your user class (S1+):

```yaml
nowo_api_token:
    enabled: true
    owner: { class: App\Entity\User }   # identifier field `id` by default (owner.id_field)
    # The owner status uses your firewalls' user checkers automatically (owner.user_checker: null).
    modules:
        reports: { levels: [read, write], label: 'Reports' }
```

- **Owner:** the default `DoctrineOwnerResolver` maps your user entity (`owner.class`, identifier `owner.id_field`) to
  an `OwnerRef('user', '<id>')` and re-reads the user from the database on every call (a deactivation by another
  process is seen on the next request; a user it loaded itself is detached again, so your identity map does not grow
  and the principal's `user` may be a detached snapshot).
- **Owner status:** the default status runs the user checker of every firewall (`firewalls.<name>.user_checker`, the
  Symfony way, and UserKit's `AccountStatusUserChecker`), so a disabled or locked person is refused on every call. The
  container refuses to build when no firewall has a real checker; then set `owner.user_checker` to a checker service
  id, or to `none` when your users have no account state ([CONFIGURATION.md](CONFIGURATION.md#owner-status)). The
  automatic mode applies every firewall's checker; to scope it to one firewall set
  `owner.user_checker: security.user_checker.<firewall>`.
- **Persistence:** the bundle prepends its XML mapping on `doctrine.entity_manager`; run
  `doctrine:migrations:diff` to create `nowo_api_token`.
- **Firewall (S2):** add the authenticator to a stateless firewall whose pattern derives from the bundle parameter:

  ```yaml
  security:
      firewalls:
          api:
              pattern: ^%nowo_api_token.api_prefix%/
              stateless: true
              custom_authenticators: [Nowo\ApiTokenBundle\Infrastructure\Security\ApiTokenFirewallAuthenticator]
  ```

- **Pages (S3):** `web_ui.enabled: true` for the account page, `admin_ui.enabled: true` for the operator page.

## Using it from a DDD / hexagonal application

The bundle never forces its classes into your domain:

| Concern | How a strict DDD host does it |
| --- | --- |
| Domain coupling | Your domain depends only on `Nowo\ApiTokenBundle\Contract\*`: interfaces and `final readonly` value objects (`OwnerRef`, `TokenId`, `Grants`, `Reach`, `ApiTokenView`, `ApiTokenPrincipal`). No Doctrine, Symfony or HTTP type appears in them (S1). |
| Owner | Implement `OwnerResolverInterface` (`ownerOf(object $user): OwnerRef`, `userOf(OwnerRef): ?object`) and `OwnerStatusInterface`; set `owner.resolver` / `owner.status`. `userOf()` and `isActive()` run on every authentication and must read current state: never answer from a cache or an EntityManager identity map (worker mode keeps them across requests). Tokens reference your user by `OwnerRef` (type + id), never by a Doctrine relation. |
| Mapping | Set `doctrine.auto_mapping: false` and register `vendor/nowo-tech/api-token-bundle/src/Resources/config/doctrine-mapping` (type `xml`, prefix `Nowo\ApiTokenBundle\Domain`, `is_bundle: false`) on your own entity manager, or copy it. Set `doctrine.entity_manager` to that manager (or to a DBAL connection name): the store writes through its connection. Reference tokens by `TokenId`. |
| Transactions | The bundle writes through DBAL in its own transaction and never flushes your EntityManager; called inside your transaction on the same connection, it joins it and holds its events until your commit. |
| Events | `ApiTokenIssuedEvent`, `ApiTokenRevokedEvent`, … carry ids and value objects only, dispatched after commit. |
| Configuration | `ApiTokenSettingsProviderInterface` and `ApiTokenPolicyInterface` replace config values when your settings live elsewhere (no hard dependency on InstanceSettings). |
| Tenancy | `ReachProviderInterface` lists the places a person may choose; `ReachFilterInterface` narrows them per request. |

A DDD host configuration, as the functional suite runs it:

```yaml
nowo_api_token:
    enabled: true
    doctrine: { entity_manager: identity, auto_mapping: false, table_prefix: 'iam_' }
    owner: { type: member, resolver: App\Identity\Infrastructure\MemberOwnerResolver, status: App\Identity\Infrastructure\MemberStatus }

doctrine:
    orm:
        entity_managers:
            identity:
                mappings:
                    ApiToken: { type: xml, dir: '%kernel.project_dir%/vendor/nowo-tech/api-token-bundle/src/Resources/config/doctrine-mapping', prefix: 'Nowo\ApiTokenBundle\Domain', is_bundle: false }
```

## Issuing, checking and revoking tokens (S1)

Inject the ports (public service ids, autowirable); they take and return value objects only:

```php
use Nowo\ApiTokenBundle\Contract\{ApiTokenIssuerInterface, ApiTokenAuthenticatorInterface, ApiTokenRevokerInterface, ApiTokenQueryInterface};
use Nowo\ApiTokenBundle\Contract\{IssueRequest, OwnerRef, Grants, Reach, RevocationReason, AuthFailure};

$issued = $issuer->issue(new IssueRequest(
    owner: new OwnerRef('user', (string) $user->getId()),
    name: 'CI deploy',
    grants: new Grants(['reports' => 'read']),      // module => level; flags: new Grants([...], ['mcp' => ['destructive']])
    reach: Reach::everything(),                      // or Reach::limitedTo(['<project-uuid>', 'wiki:handbook'])
    expiresInDays: 90,
));
$issued->secret();    // the full token: show it once, never store or log it
$issued->token;       // ApiTokenView: id, lookup id, name, grants, reach, dates (no secret, no hash)

$result = $authenticator->authenticate($presented);   // ApiTokenPrincipal or an AuthFailure case
$query->ofOwner($owner);                               // ApiTokenView list, newest first
$revoker->revoke($owner, $tokenId, RevocationReason::Owner);   // false when not found or not this owner's
$revoker->revokeAll($owner, RevocationReason::OwnerAll);
```

- **The secret** is only reachable through `IssuedToken::secret()`. The object protects itself: `json_encode()` gives
  the view and `"[redacted]"`, `serialize()` / `unserialize()` throw a `LogicException`, and `var_export()`, an
  `(array)` cast, `print_r()` and Symfony VarDumper never show it. Still, never put the string from `secret()` in a
  log, a flash message, the session or a cache.
- **Owner:** `issue()` refuses an owner that does not exist or is inactive (reason `owner`), so no token is ever
  created for a missing id that could later be assigned to someone else. Erasing a person must also revoke their
  tokens (`revokeAll($owner, RevocationReason::Erasure)`; the S4 UserKit eraser does it for you).
- **Refusals:** `issue()` throws `ApiTokenIssueRefusedException` (its `reason`: `disabled`, `policy`, `owner`, `grants`,
  `reach`, `expiry`, `too_many`, `duplicate_name`) for a well-formed request that is not allowed, and
  `InvalidApiTokenArgumentException` for a malformed one (name, channel, identifiers). Neither message contains a
  secret.
- **Grants** are checked against the module registry (`modules:` plus tagged `ModuleDefinitionProviderInterface`
  services), the policy's modules and the module switches. Stored grants are re-validated on every read: an unknown
  module or level is dropped, never widened.
- **Reach:** *everything* needs `reach.allow_everything: true`; a limited reach must be a non-empty subset of
  `ReachProviderInterface::choicesFor($owner)` (the default provider offers no choices).
- **Expiry** is mandatory: 1 to `min(expiry.max_days, policy max, 365)` days.
- **Authentication order** (contract §6.2): format and checksum (no database read) → row by lookup id (a miss still
  runs the constant-time comparison) → `hash_equals()` → expiry → module switch → owner resolved and active, on every
  call. *Last used* is written at most once a minute, outside any open transaction, and dispatches
  `ApiTokenUsedEvent`.
- **Revocation deletes the row**, runs the tagged `TokenRevocationListenerInterface` services, then dispatches
  `ApiTokenRevokedEvent`, all after the commit. A failing listener is logged and never undoes the revocation.
- **Names** are unique per owner, case-insensitively (database unique index on `owner_type, owner_id, name_key`). The
  live-token cap (`max_per_owner`) is checked inside the issue transaction under the owner's lock row, so concurrent
  issues for one owner cannot exceed it ([CONCURRENCY.md](CONCURRENCY.md)).
- **Lock conflicts:** a deadlock or lock wait timeout that outlives the store's replays throws
  `ApiTokenConflictException` (`conflictCode`: `CONFLICT_001` retry is safe, `CONFLICT_002` read again first). From a
  controller it is answered 409 with `X-Conflict-Code` (and `Retry-After` for `CONFLICT_001`); from a command or a
  handler, catch it ([CONCURRENCY.md](CONCURRENCY.md#conflict-codes)).
- **Inside your transaction:** called while your transaction is open on the same connection, the writes join it and
  the listeners and events wait for your outermost commit (they are dropped on rollback or when that commit fails).
  They never run inside your `commit()`: they run once the connection is back at transaction level 0, at the bundle's
  next call on that connection or at the end of the request / command / message at the latest, so a listener may write
  in its own `transactional()` (see the delivery model below). Note that `issue()` then
  returns the secret before your commit and `revoke()` answers true even if you later roll back: issue and revoke
  outside your transaction, or after it commits, when that matters.

**Delivery of events (audit ZJM).** A write made outside a transaction announces its events and runs the revocation listeners when the call returns.
A write that joined your transaction on the same connection holds them until your outermost commit; a rollback, a
rollback to a savepoint that contains the write or a failed commit drops them. They never run inside your `commit()`: they run once the connection is back at
transaction nesting level 0, in order (first committed, first delivered), at the first of

- the bundle's next call on that connection at level 0;
- the end of the main request (`kernel.finish_request`), `kernel.terminate`, `console.terminate`, or Messenger's
  `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent` (so for a Messenger handler they arrive after the message
  is acknowledged);
- your own call to `AfterCommitQueueResetListener->drain()` (service `nowo_api_token.after_commit`), which runs them now
  when the connection is at level 0 and returns `false` otherwise: inside a transaction, or when after-commit work calls
  it while the queue drains (the outer drain runs the rest). Long-running daemons and loops without one of those
  boundaries call it after their commit.

Held events live in memory only: they are lost when the process ends before that point (`exit()`, a fatal error,
SIGKILL, an out-of-memory kill). A listener that must never miss a change reads the bundle's tables instead (or
writes an outbox row in the same transaction).

If the connection is still inside a transaction at a boundary, a warning is logged and the queue waits for a later
boundary. Set `doctrine.close_open_transaction_at_boundary: true` to close the connection there instead (the open
transaction is rolled back and its events dropped): meant for FrankenPHP worker-mode hosts that never keep a
transaction open across a request; leave it off when tests wrap the kernel in a transaction, a `kernel.terminate`
listener commits, or a console application or a Messenger worker runs inside a transaction.

Until S2 ships the firewall authenticator, call `ApiTokenAuthenticatorInterface::authenticate()` from your own
authenticator with the `Authorization: Bearer` value; treat every `AuthFailure` the same towards the client.

## Console commands (S1)

Both commands are registered from their `#[AsCommand]` attribute.

| Command | What it does |
| --- | --- |
| `nowo:api-token:issue <owner-id> --name=… --grant=module:level [--flag=module:flag] [--reach=entry] [--days=N] [--owner-type=…]` | Issues a token through the same issuer (channel `cli`), for tests and break-glass. The secret is printed once on stdout; the summary goes to stderr |
| `nowo:api-token:purge-expired` | Deletes the tokens that expired more than `expiry.purge_after_days` ago, paging by id (keyset) in batches of `messenger.batch_size`, stopping after `messenger.max_seconds` (run it again for the rest). Damaged expired rows are deleted too (without an event: they carry no readable payload). Logs start, success and failure. Expired tokens are refused from the moment they expire; the purge only removes rows. In 0.x the command purges directly; from S5 it enqueues a `PurgeExpiredApiTokensMessage` by default and `--sync` keeps the direct run |

## Events (S1)

All are dispatched after the commit and carry ids and value objects only, never the secret, the hash or the presented
value:

| Event | When |
| --- | --- |
| `ApiTokenIssuedEvent` (`tokenId`, `lookupId`, `owner`, `name`, `grants`, `reachSummary`, `expiresAt`, `createdVia`) | After the insert commits |
| `ApiTokenRevokedEvent` (`tokenId`, `lookupId`, `owner`, `name`, `reason`, `actor`) | After the delete commits, once per token |
| `ApiTokenUsedEvent` (`tokenId`, `owner`, `module`: null; the generic firewall does not know the module, the S4 bridges may set it) | Only when *last used* was written (at most once a minute per token) |
| `ApiTokenAuthFailedEvent` (`failure`, `lookupId` for `WrongSecret` / `Expired` / `OwnerInactive` only, `clientIpHash`, `path`) | Every token refused by the firewall (S2) |

## Protecting your own API

**1. A stateless firewall with the bundle's authenticator.** Derive the pattern from the API prefix parameter:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        api:
            pattern: '^%nowo_api_token.api_prefix%/(reports|tokens)/'
            stateless: true            # required: the container refuses to build otherwise
            provider: app_users        # any; the token's user is loaded by the bundle's owner resolver
            user_checker: App\Security\UserChecker
            custom_authenticators:
                - Nowo\ApiTokenBundle\Infrastructure\Security\ApiTokenFirewallAuthenticator
```

The credential is the `Authorization` header only (`Bearer <token>`, or the bare token). Query strings, cookies and
bodies are never read. Only values that start with your `token_prefix` are the authenticator's business, so the
firewall can share `custom_authenticators` with `http_basic` or a JWT authenticator: their credentials are never
counted as failed tokens nor answered with `TOKEN_000`. The firewall's user checker runs as usual (and the bundle checks the owner's status itself on
every request).

**2. Read the principal in your controller.** `ApiTokenContext::current($request)` returns the `ApiTokenPrincipal`
(token id, name, owner, user, grants, reach, expiry) or null. Only the firewall writes it, after Symfony accepted the
passport; a value set earlier in the request is removed. Declare your module in `modules:` and check the grant; always
re-check the person's own permissions, because a token only narrows them:

```php
use Nowo\ApiTokenBundle\Infrastructure\Security\ApiTokenContext;

$principal = ApiTokenContext::current($request);
if ($principal === null) {
    $limit = ApiTokenContext::rateLimit($request);   // a refused budget: answer your own 429
    if ($limit !== null && !$limit->accepted) {
        return new JsonResponse(['err' => 'Too many requests'], 429, ['Retry-After' => (string) $limit->retryAfterSeconds(new \DateTimeImmutable())]);
    }

    return new JsonResponse(['err' => 'Unauthorized'], 401);   // your API's own refusal shape
}
if (!$principal->grants->atLeast('reports', 'read', $moduleRegistry)) {
    return new JsonResponse(['err' => 'Forbidden'], 403);
}
// $principal->reach->isEverything() / entries(): narrow your queries; then check the user's real access per object.
```

**3. Choose the refusal.** With `firewall.on_failure: pass` (default) a refused token reaches your controller with no
principal, so your API answers in its own JSON shape. With `unauthorized` the firewall answers `401 TOKEN_000` (and
`429 TOKEN_001`) itself, for APIs with no own refusal. Every failure kind (unknown, wrong secret, expired, revoked,
disabled owner, module switched off) gets the same answer: a client never learns whether a lookup id exists.

**4. Rate limits.** The firewall consumes the token's bucket (`rate_limit.per_token`) once per authenticated request,
for every module, and the write budget for unsafe methods when `rate_limit.count_rest_writes` is true. Do not consume
the bucket again: read `ApiTokenContext::rateLimit($request)` (the accepted state carries `limit` and `remaining`, for
`RateLimit-*` headers). For a write that is not an unsafe HTTP method (an RPC call), consume
`ApiTokenRateLimiterInterface::consumeWrite($principal->tokenId)` yourself. Failed tokens per client IP are counted by
the firewall; behind a reverse proxy, configure `framework.trusted_proxies`.

**5. Narrow the reach per request (optional).** Implement `ReachFilterInterface` (autoconfigured) to drop entries on
every request, e.g. organisations that forbid tokens. The bundle intersects every answer with the reach it was given,
so a filter can never widen a token.

**Failure events.** `ApiTokenAuthFailedEvent` (`failure`, `lookupId` only when the token exists, `clientIpHash`, route
name) is dispatched on every token failure; keep listeners cheap. A rate limit refusal is not a token failure and
dispatches nothing.

## Account and operator pages (S3)

Enable `web_ui` and/or `admin_ui` and import the routes ([INSTALLATION.md](INSTALLATION.md#pages-s3)).

If your application stores request bodies (HttpLogBundle, a profiler, an APM), mask the fields
`nowo_api_token_lookup[token]` and `…[reauth_password]`: see [SECURITY.md](SECURITY.md#logging) for the HttpLogBundle
`redaction.query_params` snippet.

- **Account → Security → API tokens** (`/account/security/api-tokens`): the signed-in person's tokens, *New token*,
  *Revoke* and *Revoke all*. *New token* and *Revoke all* ask for a fresh re-auth (the password by default) once per
  session every `reauth.fresh_seconds`. The secret is shown once, right after the create; a reload shows the list only.
- **Operator page** (`/admin/api-tokens`): every token with its whole handle (`nwt_k7m2q9x4ab3c`), filters by owner key
  (`user:42`) and by lookup id or handle, *Find token* for a whole leaked token (a POST form: only its lookup id is
  read, and the page redirects to the lookup-id filter, so the secret never lands in a URL or a log), *Revoke*. It
  needs a full sign-in (no remember-me) and refuses requests signed in with an API token. It is **not tenant-scoped**:
  it lists every token of the application, so a multi-tenant host must restrict it to super-admins with
  `admin_ui.security.access_checker`, or decide per token with a listener:

```php
use Nowo\ApiTokenBundle\Contract\Event\ApiTokenAccessCheckEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class OrganisationTokenAccess
{
    public function __invoke(ApiTokenAccessCheckEvent $event): void
    {
        if (!$this->sameOrganisation($event->user, $event->token->owner)) {
            $event->deny();   // 403
        }
    }
}
```

- **Reach choices**: implement `ReachProviderInterface` (`reach.provider`) to offer places in the *New token* form
  (`ReachChoice{key, label, group}`); without it only *everything* can be chosen.
- **Module labels and levels**: the form and the list translate `module.<key>` and `level.<level>` in the
  `NowoApiTokenBundle` domain (defaults for `tasks`, `wiki`, `mcp`, `time_track` and their levels); add your keys for
  your own modules, or set `modules.<key>.label`.
- **SSO hosts**: implement `ReauthGateInterface` (its `form()` returns your FormKit step-up form type) and set
  `reauth.gate`.

## FrankenPHP worker mode

The principal lives only on the request attributes; no token, owner or reach is memoised across requests. With the
kernel kept alive and not reset, Symfony would keep the last request's security token in the token storage (only the
services resetter clears it); the bundle removes its own token when the main request finishes and before the next one
is authenticated, so a request without a token never runs as the previous request's user. Rate limit counters live in
the cache pool. See
[FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

## Translations

The bundle ships its UI strings (used by the S3 pages) in the `NowoApiTokenBundle` translation domain for **seven
locales**: English (`en`), Spanish (`es`), Italian (`it`), French (`fr`), Portuguese (`pt`), German (`de`) and Dutch
(`nl`). To change a string, copy its key into your application's `translations/NowoApiTokenBundle.<locale>.yaml`
(application translations win over the bundle's); to add a locale, create that file with every key of
`NowoApiTokenBundle.en.yaml`. See [CONFIGURATION.md](CONFIGURATION.md#translations).
