# Configuration

Root key: `nowo_api_token`. The tree is **strict** (REQ-SF-006): unknown keys and invalid values are refused at
container build, and the message names the path and the allowed values. Every key of contract §7 is accepted from S0;
the column *Used from* says which slice reads it. With `enabled: false` (the default) nothing is registered, whatever
the other values.

`enabled: true` (S1) needs DoctrineBundle and an owner: `owner.class` (your user entity, for the default Doctrine
resolver) or `owner.resolver` (an `OwnerResolverInterface` service); the container refuses to build otherwise, with a
message that says so. It also needs a real account-status check: see [Owner status](#owner-status).

## Table of contents

- [Full reference](#full-reference)
- [Firewall and rate limits](#firewall-and-rate-limits)
- [Pages (S3)](#pages-s3)
- [Owner status](#owner-status)
- [Changes that invalidate every token](#changes-that-invalidate-every-token)
- [Container parameters](#container-parameters)
- [Translations](#translations)
- [Validation rules](#validation-rules)

## Full reference

```yaml
nowo_api_token:
    enabled: false                       # nothing reachable while false
    token_prefix: 'nwt_'                 # ^[a-z]{2,8}_$ ; the host application sets 'bt_'
    checksum: true                       # CRC32 base62 suffix (Q-O3)
    hash: { version: 1, pepper: null }   # 2 = HMAC-SHA256, pepper required (read it from an environment variable)
    doctrine: { entity_manager: default, table_prefix: 'nowo_', auto_mapping: true, close_open_transaction_at_boundary: false, mapping: xml }   # mapping: xml | attribute
    owner: { type: user, class: null, id_field: id, resolver: null, status: null, user_checker: null }   # user_checker: null (auto) | service id | 'none'
    modules:                             # merged with bridge-provided modules
        # reports: { levels: [read], flags: [], label: 'Reports' }
    bridges: { task_board: auto, wiki: auto, mcp_kit: auto, time_track: false, http_log: auto, user_kit: auto, audit_kit: auto, auth_kit: auto }
    reach: { allow_everything: true, provider: null, max_entries: 200 }
    expiry: { default_days: 90, max_days: 365, choices: [7, 30, 90, 365], purge_after_days: 30, notify_before_days: null }
    max_per_owner: 20                    # enforced under the owner lock row (CONCURRENCY.md)
    concurrency: { attempts: 3, lock_timeout_ms: 5000 }   # replays of a lock conflict; PostgreSQL lock_timeout (0 = server default)
    conflict_response: { status: 409, retry_after: 1 }    # 409 | 503; Retry-After of a CONFLICT_001 answer
    reauth: { enabled: true, fresh_seconds: 300, max_attempts: 5, gate: null }
    rate_limit:
        cache_pool: cache.rate_limiter
        per_token: { limit: 100, interval: '1 minute' }
        writes: { limit: 30, interval: '1 minute' }
        count_rest_writes: false
        failed_per_ip: { limit: 20, interval: '15 minutes' }
        issue_per_owner: { limit: 10, interval: '1 hour' }
    firewall: { on_failure: pass }       # pass | unauthorized
    legacy: { beacon_v1: false }         # dual-read of migrated host application v1 tokens
    http_log: { erase_usage_on_revoke: false }
    schedule: { enabled: false, purge_expired: '20 3 * * *', notify_expiring: '0 8 * * *' }
    messenger: { max_seconds: 50, batch_size: 500 }
    revoke_on_sessions_revoked: []       # UserKit RevocationReason values
    api:
        enabled: false
        prefix: '/api'                   # container parameter %nowo_api_token.api_prefix%
        revocation_endpoint: false       # Q-O9
    web_ui:
        enabled: false
        path_prefix: '/account/security/api-tokens'
        layout_template: null
        templates: { list: null, created: null }
    admin_ui:
        enabled: false
        path_prefix: '/admin/api-tokens'
        security: { access_roles: ['ROLE_ADMIN'], access_checker: null, allow_unauthenticated: false }
    settings_provider: null              # ApiTokenSettingsProviderInterface service (rule 8)
```

| Key | Used from |
| --- | --- |
| `enabled`, `doctrine`, `owner`, `modules`, `token_prefix`, `checksum`, `hash`, `expiry` (except `choices`, `notify_before_days`), `max_per_owner`, `reach`, `settings_provider`, `messenger` (the purge command), `concurrency`, `conflict_response` | S1 |
| `firewall`, `rate_limit` (except `issue_per_owner`) | S2 |
| `reauth`, `web_ui`, `admin_ui`, `expiry.choices`, `rate_limit.issue_per_owner`, `reach.allow_everything` (form) | S3 |
| `bridges`, `http_log`, `revoke_on_sessions_revoked` | S4 |
| `api`, `legacy`, `schedule`, `expiry.notify_before_days` | S5 |

S1 service ids (all public aliases a host may replace through the keys above or by decorating them):
`ApiTokenIssuerInterface`, `ApiTokenRevokerInterface`, `ApiTokenQueryInterface`, `ApiTokenAuthenticatorInterface`,
`OwnerResolverInterface` (`owner.resolver`), `OwnerStatusInterface` (`owner.status`), `ReachProviderInterface`
(`reach.provider`), `ApiTokenPolicyInterface`, `ApiTokenSettingsProviderInterface` (`settings_provider`), all in
`Nowo\ApiTokenBundle\Contract`. Services implementing `TokenRevocationListenerInterface` or
`ModuleDefinitionProviderInterface` are tagged automatically (autoconfiguration).

S2 adds `ApiTokenRateLimiterInterface` (public alias of the default `symfony/rate-limiter` implementation) and the
firewall authenticator service `Nowo\ApiTokenBundle\Infrastructure\Security\ApiTokenFirewallAuthenticator`, which
you list in a firewall's `custom_authenticators`. Services implementing `ReachFilterInterface` are tagged
`nowo_api_token.reach_filter` automatically and chained by tag priority.

## Firewall and rate limits

| Key | Effect |
| --- | --- |
| `firewall.on_failure: pass` (default) | A refused token lets the request through **with no user**; each API answers its own 401 / 403 / 404 (and its own 429, from `ApiTokenContext::rateLimit()`) |
| `firewall.on_failure: unauthorized` | A refused token answers `401 {"err": "Invalid token", "ECODE": "TOKEN_000"}` with `WWW-Authenticate: Bearer`; a rate limit answers `429 {"err": "Too many requests", "ECODE": "TOKEN_001"}` with `Retry-After` |
| `rate_limit.cache_pool` | The cache pool of every counter (default `cache.rate_limiter`, which FrameworkBundle defines when `symfony/rate-limiter` is installed). The container refuses to build when the pool does not exist. Use a pool **shared by every worker and server** (Redis, a database); a per-process array pool would give each worker its own budget |
| `rate_limit.per_token` | Requests per token, one bucket for every module and protocol, consumed by the firewall once per authenticated request |
| `rate_limit.writes` | Writes per token. With `count_rest_writes: true` the firewall consumes it for every unsafe method (`POST`, `PUT`, `PATCH`, `DELETE`); bridges consume it for their own writes (S4, McpKit tools) |
| `rate_limit.failed_per_ip` | Failed tokens per client IP: peeked before the presented value is parsed (a blocked IP gets no database read), counted on every failure. The IP comes from `Request::getClientIp()`, so configure `framework.trusted_proxies` behind a proxy, or every client shares the proxy's budget |

Every limit is a fixed window (`symfony/rate-limiter` `fixed_window`) without a lock (contract §10): two exactly
concurrent requests may both take the last unit of a window, which over-admits by at most the number of concurrent
workers. The IP is keyed by an HMAC with `kernel.secret`, never stored in clear.

## Pages (S3)

| Key | Effect |
| --- | --- |
| `web_ui.enabled`, `web_ui.path_prefix` | The account pages (`IS_AUTHENTICATED_FULLY`): list, *New token*, *Revoke*, *Revoke all* |
| `web_ui.layout_template` | Layout of the account pages (default: UiKit's admin layout) |
| `web_ui.templates.list`, `web_ui.templates.created` | Replace the list page and the one-time secret block ([TEMPLATES.md](TEMPLATES.md)) |
| `admin_ui.enabled`, `admin_ui.path_prefix` | The operator page |
| `admin_ui.security.access_roles` | Any one of these roles opens the operator page (default `[ROLE_ADMIN]`, REQ-UI-002) |
| `admin_ui.security.access_checker` | Your `ApiTokenAccessCheckerInterface` service instead of the role check |
| `admin_ui.security.allow_unauthenticated` | **Demo only**: the operator page without sign-in. Never in production |
| `reauth.enabled`, `reauth.fresh_seconds` | The re-auth step before *New token* and *Revoke all*, and how long it stays fresh in one session |
| `reauth.max_attempts` | Failed or successful attempts per session per 15 minutes |
| `reauth.gate` | Your `ReauthGateInterface` (SSO step-up, MFA); default the password gate on the host's password hasher |
| `rate_limit.issue_per_owner` | Tokens created from the account page per owner |
| `expiry.choices`, `expiry.default_days` | The expiry select (values above the policy's maximum are hidden) |

Per-token decisions of the operator page: listen to `ApiTokenAccessCheckEvent` (`ApiTokenEvents::ACCESS_CHECK`) and
call `deny()` (a deny wins over any grant). The operator page is not tenant-scoped (it lists every token of the
application): on a multi-tenant host, point `access_checker` at a checker that only lets super-admins in.

## Owner status

Every authentication (and every issue) asks whether the token's owner is still active. The default
`UserCheckerOwnerStatus` runs a Symfony user checker's `checkPreAuth()` (an `AccountStatusException` means inactive):

| `owner.status` | `owner.user_checker` | Checker used |
| --- | --- | --- |
| null | null (default) | **Auto:** the user checker of every firewall (`security.user_checker.<firewall>`), chained, so your own checker and UserKit's `AccountStatusUserChecker` are consulted. The container refuses to build when no firewall has a checker other than Symfony's stock `security.user_checker` (`InMemoryUserChecker`, which checks nothing for entity users) |
| null | a service id | That `UserCheckerInterface` service only (e.g. `App\Security\UserChecker`, or `security.user_checker.chain.api`) |
| null | `none` | No checker: an owner the resolver finds is active. Explicit opt-out for hosts without account states |
| a service id | (ignored) | Your `OwnerStatusInterface` (DDD hosts) |

**Scope.** The automatic mode applies the checkers of *all* firewalls, so a user refused by any of them (an admin-only
firewall with stricter rules, for example) is also refused through API tokens. To use one firewall's rules only, name
its checker: `owner.user_checker: security.user_checker.api` (the alias Symfony keeps per firewall, which follows
UserKit's chain when it is installed), or your checker service directly.

With a checker, a user object that is not a Symfony `UserInterface` is **inactive** (fail closed). The default Doctrine
resolver re-reads the user from the database on every call, so a deactivation by another process takes effect on the
next request.

## Changes that invalidate every token

There is no key rotation in 0.x. Each of these changes makes **every existing token** fail at once (their stored hash
or their prefix no longer matches), so plan it as a forced re-issue and warn your users first:

- changing `hash.pepper`;
- going from `hash.version: 2` back to `1` (or removing the pepper);
- changing `token_prefix`.

Switching from `hash.version: 1` to `2` keeps the existing version-1 tokens working (each row stores its version);
only new tokens use HMAC.

## Container parameters

| Parameter | Value |
| --- | --- |
| `nowo_api_token.enabled` | `enabled` |
| `nowo_api_token.api_prefix` | `api.prefix`: derive firewall patterns from it, e.g. `^%nowo_api_token.api_prefix%/(tasks\|wiki\|tokens)/` |
| `nowo_api_token.table_prefix` | `doctrine.table_prefix` |
| `nowo_api_token.rate_limit_pool` | `rate_limit.cache_pool` |
| `nowo_api_token.config` | the processed tree, with `hash.pepper` redacted (the pepper stays only in the hasher service) |

## Translations

The bundle's UI strings (S3 pages) use the translation domain `NowoApiTokenBundle` and ship in **seven locales**: `en`,
`es`, `it`, `fr`, `pt`, `de`, `nl` (`src/Resources/translations/NowoApiTokenBundle.<locale>.yaml`, key parity checked by
`make validate-translations`). To override a string, put the same key in your application's
`translations/NowoApiTokenBundle.<locale>.yaml`; application translations win over bundle ones. To add a locale, create
that file in your application with every key of the English catalogue.

## Validation rules

- `token_prefix`: 2 to 8 lower-case letters and `_`.
- `hash.version: 2` needs a non-empty `hash.pepper`.
- `expiry.max_days` ≤ 365 (tokens always expire, Q-O5); `default_days` and every `choices` entry ≤ `max_days`;
  `notify_before_days` null or 1 to 365.
- `modules`: keys, levels and flags match `^[a-z][a-z0-9_]{0,31}$`; at least one level; no duplicate level.
- `owner.type`: `^[a-z][a-z0-9_]{0,31}$`.
- `doctrine.table_prefix`: lower-case letters, digits and `_`, at most 16 characters, may be empty.
- `doctrine.close_open_transaction_at_boundary` (default `false`): the bundle's connection still inside a transaction
  at the end of a request / command / message: `false` logs a warning and leaves it (tests wrapping the kernel in a
  transaction, a commit in `kernel.terminate`); `true` closes it, rolling the transaction back (FrankenPHP
  worker-mode hosts that never span a request with a transaction). See the delivery model in [USAGE.md](USAGE.md).
- Tri-state switches (`bridges.*`): `true`, `false` or `"auto"` (on when the integration is installed).
- Paths (`api.prefix`, `web_ui.path_prefix`, `admin_ui.path_prefix`): absolute, no trailing slash.
- Rate-limit intervals: `<n> second|minute|hour|day[s]`; schedules: five-field cron expressions.
- Service ids (`owner.resolver`, `owner.status`, `reauth.gate`, …): null or a non-empty string; `owner.user_checker`:
  null, `none` or a service id.
