# Architecture

The design source of truth is [CONTRACT.md](CONTRACT.md) (contract 221-A). This page summarises the layout the slices
follow.

## Table of contents

- [Layers](#layers)
- [Two host kinds](#two-host-kinds)
- [S0 contents](#s0-contents)
- [S1 contents](#s1-contents)
- [S2 contents](#s2-contents)
- [S3 contents](#s3-contents)
- [Architecture checks](#architecture-checks)

## Layers

New bundles use layered namespaces (architecture bar rule 3):

| Namespace | Holds |
| --- | --- |
| `Nowo\ApiTokenBundle\Contract` | Public ports: interfaces and value objects. No Doctrine, Symfony or HTTP type |
| `Nowo\ApiTokenBundle\Domain` | Plain-PHP domain classes, mapped in XML (`src/Resources/config/doctrine-mapping/`; not `config/doctrine`, which DoctrineBundle auto-maps by convention) |
| `Nowo\ApiTokenBundle\Application` | Bundle-implemented services behind the ports |
| `Nowo\ApiTokenBundle\Infrastructure` | DBAL stores, Symfony integration (security, Messenger, console) |
| `Nowo\ApiTokenBundle\Presentation` | Controllers, forms, Twig (UiKit + FormKit) |
| `Nowo\ApiTokenBundle\Bridge` | Optional integrations, active when the other package is installed |

## Two host kinds

- **Standard Symfony host** (default, zero config): the bundle's XML mapping is prepended on the configured entity
  manager; the host references bundle rows by id and may read them through Doctrine.
- **DDD / hexagonal host** (opt-in): `doctrine.auto_mapping: false`, the XML mapping registered on the host's own
  entity manager, every host-side extension point implemented as an SPI interface, references by id only.

Both paths run the same functional suite from S1 on.

## S0 contents

`NowoApiTokenBundle`, `DependencyInjection\NowoApiTokenExtension`, `DependencyInjection\Configuration` (strict tree with every
contract key), `DependencyInjection\ConfigNodes` (shared node definitions), the empty XML mapping folder and the seven
translation catalogues.

## S1 contents

| Layer | Classes |
| --- | --- |
| `Contract` | Value objects `OwnerRef`, `TokenId`, `LookupId`, `Grants`, `Reach`, `ReachChoice`, `ModuleDefinition`, `ModuleRegistry`, `ApiTokenView`, `ApiTokenPrincipal`, `ApiTokenPage`, `IssueRequest`, `IssuedToken`; enums `AuthFailure`, `RevocationReason`, `ModuleLevelMode`; the issuer, revoker, query and authenticator ports; the host SPIs (owner resolver / status, reach provider, policy, settings provider, revocation listener, module provider); events and exceptions |
| `Domain` | `ApiToken` (plain class, XML-mapped, holds the hash, never leaves the bundle), `ApiTokenStoreInterface`, `LookupIdTakenException` |
| `Application` | `ApiTokenIssuer`, `ApiTokenRevoker`, `ApiTokenQuery`, `ApiTokenAuthenticator`; `TokenCodec` (format, checksum), `TokenHasher` (SHA-256 / HMAC); config-backed defaults (`ConfigApiTokenPolicy`, `ConfigSettingsProvider`, `NoReachChoices`); `ModuleRegistryFactory` |
| `Infrastructure` | `DbalApiTokenStore` and the after-commit DBAL middleware (`AfterCommitMiddleware`, `AfterCommitConnection`, `AfterCommitQueue`, `AfterCommitQueueResetListener`); `ApiTokenMetadataListener` (table prefix, MySQL binary collations); the attribute twin `ApiTokenRecord`; `DoctrineOwnerResolver`, `UserCheckerOwnerStatus`; the `issue` and `purge-expired` commands |

Writes never go through an EntityManager: the store uses the DBAL connection of `doctrine.entity_manager` in its own
transaction, or joins the host's open transaction, and the after-commit queue releases listeners and events after the
outermost commit, once the connection is back at nesting level 0 (the store's next unit of work or the request /
message boundary, in commit order; never inside the driver commit, audit ZJM).

## S2 contents

| Layer | Classes |
| --- | --- |
| `Contract` | `ApiTokenRateLimiterInterface` and its answer `RateLimitState` (`RateLimitScope`: token, write, failed IP); the host SPI `ReachFilterInterface`; `ApiTokenAuthFailedEvent` |
| `Application` | `ReachFilterChain` (runs the tagged filters in the authenticator's step 8 and intersects each answer with the reach it was given) |
| `Infrastructure\Security` | `ApiTokenFirewallAuthenticator` (Symfony authenticator and entry point), `ApiTokenContext` (reads the request stamp), `ApiTokenTokenStorageResetListener` (worker mode), `ClientIpHasher`, the internal `ApiTokenAuthenticationException` / `ApiTokenRateLimitedException` |
| `Infrastructure\RateLimit` | `SymfonyApiTokenRateLimiter` (fixed windows in `rate_limit.cache_pool`) |
| `DependencyInjection` | `Compiler\FirewallPass`: the cache pool must exist; a firewall that lists the authenticator must be stateless |

Request flow: `supports()` (an `Authorization` value with the token prefix; earlier stamps removed) → failed-IP peek (a blocked IP stops
here, no parsing) → `ApiTokenAuthenticatorInterface::authenticate()` (contract §6.2, reach filters included) → token
bucket (and write budget) → `SelfValidatingPassport` → Symfony's passport checks (the firewall's user checker) →
`createToken()` → `onAuthenticationSuccess()` stamps `ApiTokenContext` on the request and marks it signed in (the
reset listener then empties the token storage on `kernel.finish_request`, whatever token a later listener put there,
and again before the next main request's firewall). A failure counts against the
IP, dispatches `ApiTokenAuthFailedEvent` and answers per `firewall.on_failure`.

## S3 contents

| Layer | Classes |
| --- | --- |
| `Contract` | `ReauthGateInterface`, `ApiTokenAccessCheckerInterface`, `ApiTokenAccessCheckEvent`; `ApiTokenQueryInterface::findByLookupId()`; `ApiTokenRateLimiterInterface::consumeIssue()` / `consumeReauth()` |
| `Infrastructure\Security` | `PasswordReauthGate`, `ReauthSession` (the session mark and the attempts), `ConfigurableApiTokenAccessChecker`, `AllowAllApiTokenAccessChecker` (demo), `ApiTokenAdminGuard` |
| `Presentation` | `Controller\AccountTokensController`, `Controller\OperatorTokensController`, `Form\*` (FormKit form types), `View\AccountPages` / `OperatorPages` / `TokenRow` (UiKit page objects), `Routing\ApiTokenRouteLoader`, `Http\FramingHeadersListener` |
| `DependencyInjection` | `Compiler\UiPass` (Twig, forms, router, SecurityBundle, CSRF, password hasher) |

The controllers only call the public ports (issuer, revoker, query, policy, reach provider, rate limiter): the pages
add no write path of their own, so the S1 concurrency and after-commit rules hold unchanged.

## Architecture checks

[Deptrac](https://github.com/deptrac/deptrac) checks the dependencies between the layers on every CI run (REQ-ARCH-002; `deptrac.yaml`, `composer deptrac` / `make deptrac`, part of `make release-check` and of the PHPStan CI job). A violation, a dependency on an unlisted vendor namespace or a class under `src/` that belongs to no layer fails the build.

| Deptrac layer | Namespaces | May depend on |
| --- | --- | --- |
| `Domain` | `Contract`, `Domain` | itself, `psr/clock`, `psr/log`, `psr/event-dispatcher`, `nowo-tech/transaction-contract` |
| `Application` | `Application`, plus `Infrastructure\Security\ClientIpHasher` (framework-free HMAC helper shared by the authenticator and the rate limiter) | `Domain` and the same contract packages |
| `Infrastructure` | `Infrastructure` except `Security` and `Http` | `Domain`, `Application`, Symfony, Doctrine, Twig, transaction-doctrine, UiKit / FormKit |
| `UI` | `Presentation`, and the HTTP / security edge `Infrastructure\{Security, Http}` (firewall authenticator, admin guard, re-auth session, kernel listeners) | `Domain`, `Application`, Symfony, Twig, transaction-doctrine, UiKit / FormKit |
| `DependencyInjection` | `DependencyInjection`, the bundle class | every layer (composition root) |

Ports keep the core framework-free: token row ids come from `Domain\IdGeneratorInterface` (the container wires
`Infrastructure\Identity\UuidV7IdGenerator`; a hand-built issuer falls back to a plain-PHP UUIDv7), the services fall
back to `Application\Clock\SystemClock` when the host has no `clock` service, the translation domain is
`Contract\TranslationDomain::NAME` and the hard limits are `Domain\ApiTokenLimits` (the bundle class and
`Configuration` re-export both with the same values). The only skipped entry is `Contract\Exception\ApiTokenConflictException`,
built on transaction-doctrine's conflict types (REQ-RUNTIME-003 rule 6); it goes once `nowo-tech/transaction-contract`
ships framework-free conflict types (REQ-ARCH-002 rule 8).
