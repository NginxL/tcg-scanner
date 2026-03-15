# Architecture & Design Pattern Audit Findings

**Date:** 2026-03-15 | **Files analysed:** 41 | **Level:** Standard

---

## Overall Health

| Category | Compliance |
|---|---|
| Layered Architecture | 35% |
| DDD (tactical) | 20% |
| CQRS | 25% |
| Clean / Hexagonal Architecture | 10–15% |
| SOLID Principles | 55% |
| Stability Patterns | 0% |
| GoF Behavioral | 50% |
| GoF Structural | 25% |
| Creational Patterns | 50% |
| Observability | 5% |

---

## Immediate — Production is Broken

### 1. `TcgCardFactory` calls non-existent methods
**File:** `src/Shared/TcgCard/Factory/TcgCardFactory.php:17,19`
`->setSetCode()` and `->setLanguage()` are called on `Entity\TcgCard`, which does not define these methods or their backing properties. Every call to `POST /api/scan` will fatal with `Error: Call to undefined method`.
**Fix:** Add `setCode` / `language` column + getter/setter pair to `Entity\TcgCard`, or correct the factory to use existing methods.

### 2. `dd()` debug call in production catch block
**File:** `src/Import/MarketPrice/Console/UpdateYuyuTeiPricesCommand.php:154`
`dd($throwable->getMessage())` halts execution and dumps to output in production.
**Fix:** Replace with a PSR-3 logger call.

### 3. Empty catch blocks silently swallow all exceptions
**File:** `src/Import/MarketPrice/Console/UpdateYuyuTeiPricesCommand.php:111,115`
`catch (\Exception $e) {}` — exceptions are consumed with no logging or user notification. Price data can be silently lost.
**Fix:** Log the exception at minimum; consider re-throwing for fatal errors.

### 4. Dead imports to non-existent classes
**Files:**
- `src/TcgCardMatching/Store/DoctrineODMStore.php:5`
- `src/TcgCardMatching/Query/MatchQueryHandler.php:5`
- `src/Import/TcgCard/Loader/TcgCardWeissSchwarzLoader.php:5–6`

`App\Document\Artefact` and `App\Document\YearRange` are imported but these classes do not exist in the codebase. Any code path that triggers autoloading will fail.
**Fix:** Remove all three `use` statements.

### 5. MongoDB schema management on every HTTP request
**File:** `src/Controller/ApiMatchController.php:43–45`
`$schemaManager->ensureIndexes()` and `$schemaManager->createSearchIndexes()` are called on every `POST /api/match`. This is a migration operation. It adds significant latency and risks race conditions under concurrent requests.
**Fix:** Move to a Doctrine migration, CLI command, or container warm-up event.

---

## High Priority — Architectural Risk

### 6. No error handling on external AI calls
**Files:**
- `src/TcgCardMatching/CardAnalyzerService.php:125` — Vertex AI (Gemini)
- `src/TcgCardMatching/Query/MatchQueryHandler.php:45` — Voyage AI (vectorizer)

Both calls have zero try/catch, no timeout, no retry, no circuit breaker. An outage or rate-limit response propagates as an unhandled exception returning HTTP 500.
**Skills:** `/acc:create-circuit-breaker`, `/acc:create-retry-pattern`

### 7. No error handling on HTTP scraper
**File:** `src/Import/MarketPrice/Console/UpdateYuyuTeiPricesCommand.php:44`
The yuyu-tei.jp scraper has no retry on transient failures, no rate limiting, no timeout configuration.
**Skills:** `/acc:create-retry-pattern`, `/acc:create-rate-limiter`

### 8. Fat controllers violating SRP
**Files:** `src/Controller/ApiScanController.php`, `src/Controller/ApiMatchController.php`
Both controllers handle file I/O, AI invocation, business rule evaluation (score/confidence thresholds), entity creation, persistence, and response building in a single method — 5–7 responsibilities each.
**Fix:** Extract application service / use case handlers.
**Skill:** `/acc:create-use-case`

### 9. CQRS query handler with side effects
**File:** `src/TcgCardMatching/Query/MatchQueryHandler.php:68–69`
`MatchQueryHandler` persists a `MatchQueryResult` document to MongoDB inside a query operation. Queries must be side-effect-free. Also: the caller (`ApiMatchController:49`) names the variable `$command`, revealing the conceptual confusion.
**Fix:** Move persistence to a decorator, event subscriber, or command handler.

### 10. `DoctrineODMStore::query()` is a stub
**File:** `src/TcgCardMatching/Store/DoctrineODMStore.php:39–42`
`query()` unconditionally returns `[]`. If anything calls this via the `StoreInterface` contract it silently returns nothing.
**Fix:** Implement or throw `\RuntimeException('Not implemented')`.

### 11. Static `HttpClient::create()` in constructor
**File:** `src/Import/TcgCard/Loader/TcgCardWeissSchwarzLoader.php:31`
Creates a concrete HTTP client statically instead of accepting `HttpClientInterface` via DI. Untestable, unconfigurable (no timeouts, retries, mocking).
**Fix:** Inject `HttpClientInterface $httpClient` via constructor.

### 12. Zero application-level interfaces
The entire `src/` directory defines no custom interfaces. All dependencies are concrete classes (`TcgCardRepository`, `MatchQueryHandler`, `CardAnalyzerService`, etc.). Nothing can be substituted for testing or swapped without modifying consumers — violates DIP throughout.
**Fix:** Start with repository interfaces (`TcgCardRepositoryInterface`, etc.).
**Skill:** `/acc:create-repository`

### 13. No structured logging
No PSR-3 logger is injected in any controller or service (except `VectorizeCommand`'s `ConsoleLogger`). No log entries for scan attempts, match results, collection mutations, or import progress.
**Skill:** `/acc:create-structured-logger`

### 14. No health check endpoint
No endpoint to verify Postgres, MongoDB, Vertex AI, or Voyage AI connectivity.
**Skill:** `/acc:create-health-check`

---

## Medium Priority — Quality and Extensibility

### 15. Single hardcoded loader — no Strategy for multiple TCG games
**File:** `src/Import/TcgCard/Console/LoadTcgCardsCommand.php:21`
`LoadTcgCardsCommand` is hardwired to `TcgCardWeissSchwarzLoader`. Adding support for Pokemon, Magic, Yu-Gi-Oh, etc. requires modifying existing code.
**Fix:** Define a `CardLoaderInterface`, use tagged services.
**Skill:** `/acc:create-strategy`

### 16. Hardcoded dummy data in production controller
**File:** `src/Controller/CollectionController.php:31–42`
Hardcoded array of Pokemon card names and external image URLs in the production code path.
**Fix:** Remove; implement real `TcgCardRepository` query for the user's cards.

### 17. `DocumentManager` injected directly in 4 placeholder controllers
**Files:** `HomeController`, `ForgotPasswordController`, `ProfileController`, `SettingsController`
All four query MongoDB for `TcgCard` documents directly. Infrastructure leaks into presentation layer. Also these appear to be unfinished scaffolding that pass empty arrays to templates.
**Fix:** Add an ODM repository abstraction; implement or remove placeholder controllers.

### 18. AI prompt string embedded in domain service
**File:** `src/TcgCardMatching/CardAnalyzerService.php:81–120`
40-line Gemini prompt hardcoded as a HEREDOC inside the service. This is a configuration/infrastructure concern mixed into domain code.
**Fix:** Externalise to a config file or a dedicated prompt adapter.
**Skill:** `/acc:create-adapter`

### 19. Dual Postgres + MongoDB writes with no transaction boundary
**File:** `src/Import/TcgCard/Loader/TcgCardWeissSchwarzLoader.php:37–97`
The loader writes to both databases in the same operation with no wrapping transaction. A failure midway leaves both stores in an inconsistent state. The `findId` link between Postgres and MongoDB has no consistency mechanism.
**Skill:** `/acc:create-outbox-pattern`

### 20. No request correlation IDs
No correlation ID middleware exists. Tracing a single request across Postgres, MongoDB, Vertex AI, and Voyage AI is impossible.
**Skill:** `/acc:create-correlation-context`

### 21. `declare(strict_types=1)` missing from 30 of 41 files
Only 11 files declare strict types. All repositories, most controllers, all entities, all console commands, and `MatchQueryHandler` are missing it.
**Fix:** Add `declare(strict_types=1)` to all PHP files.

### 22. Inconsistent `final` and `readonly` usage
8 of 41 classes are `final`, 3 are `readonly`. No consistent policy. Entities, repositories, `DoctrineODMStore`, and several controllers are neither.
**Fix:** Establish and document a policy (e.g. all services `final`, all DTOs `final readonly`).

---

## Low Priority — Refinement

### 23. Primitive obsession — key domain concepts are raw strings
`cardNumber`, `rarity`, `language`, `email` are all `?string` on their respective entities with no value object wrapping. Invariants (valid rarity values, email format, etc.) cannot be enforced.
**Skill:** `/acc:create-value-object`

### 24. Anemic domain entities — no invariants enforced
All ORM entities (`TcgCard`, `TcgGame`, `TcgSet`, `User`) allow null for nearly every field and expose only setters. Entities can exist in invalid states.
**Fix:** Introduce required constructor parameters; enforce invariants.
**Skill:** `/acc:create-entity`

### 25. No Facade for the AI/matching subsystem
Controllers interact with multiple AI services directly. A `CardMatchingFacade` would simplify the controller layer and be a natural home for cross-cutting concerns (logging, resilience).
**Skill:** `/acc:create-facade`

### 26. Builder pattern opportunity for `TcgCard` construction
`TcgCard` is constructed via 6–8 chained setter calls in both the factory and the loader. A Builder would provide a clear construction contract and prevent incomplete entities.
**Skill:** `/acc:create-builder`

### 27. `MatchQueryHandler` invoked directly — no Symfony Messenger bus
`$this->matchQueryHandler->__invoke($command)` called directly in the controller. No middleware for transparent logging, tracing, retry, or validation.
**Fix:** Wire through Symfony Messenger query bus.

---

## Cross-Cutting Conflicts

**1. Partial CQRS vs. direct controller mutations**
`MatchQuery`/`MatchQueryHandler` implies CQRS intent but there is no command side — card creation and collection mutation happen inline in controllers. Commit to CQRS with Symfony Messenger or simplify by dropping the Query/Handler naming.

**2. DDD naming vs. anemic model**
`ValueObject/`, `Factory/`, `Repository/`, `Document/` namespaces exist but entities enforce no invariants, the sole value object (`RequestedObject`) is an AI platform DTO, and the factory chains nullable setters.

**3. Dual-database vs. no integration patterns**
Same logical operation writes to Postgres and MongoDB with no outbox, saga, or eventual-consistency mechanism. Partial failures leave both databases inconsistent with no recovery path.
