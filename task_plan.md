# Task Plan — Architecture & Quality Improvements

## Current status

> Last updated: 2026-03-30
> Branch: chore/code-quality-tooling (target: feat/multiple-candidates)

---

## Goal

Implement all outstanding architecture improvements identified by the deep audit (2026-03-30).
The audit found 35% architecture compliance and 49% pattern compliance. This plan addresses
every actionable finding across 4 waves of work.

---

## Completed (this session, 2026-03-30)

| Item | Status |
|------|--------|
| PHPStan level max + 10 extensions, no baseline | Done |
| ECS (PSR-12 + strict + cleanCode) | Done |
| Rector (PHP 8.4 + Symfony 8 + Doctrine + PHPUnit) | Done |
| Infection mutation testing config | Done |
| declare(strict_types=1) on all files | Done |
| Circuit Breaker + Retry on AI services | Done |
| Domain interfaces (4: CardAnalyzerInterface, CardMatcherInterface, TcgCardRepositoryInterface, CardLoaderInterface) | Done |
| Domain exceptions (5: CardAnalysisFailedException, VectorizationFailedException, VectorSearchFailedException, InvalidCardDataException, ImportFailedException) | Done |
| Rate limiting on API endpoints (10/min scan, 20/min match) | Done |
| IsGranted('ROLE_USER') on ApiScanController | Done |
| Dead code cleanup (4 controllers, commented code, repository flush) | Done |
| All quality gates green (PHPStan, ECS, Rector, 21 functional + 9 E2E tests) | Done |

---

## Wave 1 — Value Objects & Entity Enrichment (High Impact, Medium Risk)

### Phase 1.1 — Create Value Objects [  ]

**Estimated effort:** Medium
**Files to create:**
- `src/Shared/TcgCard/ValueObject/FindId.php`
- `src/Shared/TcgCard/ValueObject/CardNumber.php`
- `src/Shared/TcgCard/ValueObject/Rarity.php`
- `src/User/ValueObject/Email.php`

**What to do:**
- Each VO: `final readonly class`, self-validating constructor, `__toString()`, `equals()`, `value()` accessor
- `FindId` enforces `cardNumber + ' ' + rarity` derivation — single source of truth
- `CardNumber` validates non-empty, trimmed
- `Rarity` validates against known rarity codes (or accepts any non-empty string)
- `Email` validates RFC-compliant email format

### Phase 1.2 — Doctrine Custom Types [  ]

**Files to create:**
- `src/Shared/TcgCard/Doctrine/FindIdType.php`
- `src/Shared/TcgCard/Doctrine/CardNumberType.php`
- `src/Shared/TcgCard/Doctrine/RarityType.php`
- `src/User/Doctrine/EmailType.php`

**What to do:**
- Register types in `config/packages/doctrine.yaml` (or `doctrine.php`)
- Migrate entity properties from `string` to VO types
- Update all getters/setters in TcgCard, TcgGame, User
- Update `TcgCardFactory`, `TcgCardWeissSchwarzLoader`, controllers
- Generate Doctrine migration for column type changes (if needed — strings stay strings in DB)

### Phase 1.3 — Enrich TcgCard Entity [  ]

**Files:**
- `src/Shared/TcgCard/Entity/TcgCard.php`

**What to do:**
- Replace getter/setter pairs with domain methods
- `findId` should be computed and enforced, not set externally
- Named constructor: `TcgCard::create(CardNumber, Rarity, string $name, TcgSet, ...)`
- Remove `setFindId()` — it should be derived, never set
- Remove nullable return types where properties are initialized (audit LOW-1)

---

## Wave 2 — Use Case Extraction & CQRS Fix (High Impact, High Risk)

### Phase 2.1 — Extract Use Cases from Controllers [  ]

**Files to create:**
- `src/TcgCardMatching/UseCase/ScanCardUseCase.php`
- `src/TcgCardMatching/UseCase/MatchCardUseCase.php`
- `src/TcgCardMatching/UseCase/ConfirmMatchUseCase.php`

**What to do:**
- Move business logic out of `ApiScanController` → `ScanCardUseCase`
  - File upload handling → dedicated `UploadedImageStorage` service
  - Confidence threshold (0.9) → use case
  - Entity creation → use case
- Move business logic out of `ApiMatchController` → `MatchCardUseCase` + `ConfirmMatchUseCase`
  - Score threshold (0.85) → use case
  - Cross-DB lookup (loadCardsByFindId) → use case
  - Collection write → `ConfirmMatchUseCase`
- Controllers become thin: validate input, call use case, return JSON

### Phase 2.2 — Fix CQRS Violation in MatchQueryHandler [  ]

**Files:**
- `src/TcgCardMatching/Query/MatchQueryHandler.php`

**What to do:**
- Remove `persist()` + `flush()` of `MatchQueryResult` from the handler
- Either: rename to Command (acknowledging write side-effect) OR
- Extract result persistence into `MatchResultCacheService` (decorator pattern)
- The variable `$command` → rename to `$query` for consistency

### Phase 2.3 — Symfony Messenger Integration [  ]

**Files:**
- `config/packages/messenger.yaml`
- Possibly refactor MatchQuery dispatch to use `HandleMessageInterface`

**What to do:**
- Configure Symfony Messenger with `sync` transport for now
- Dispatch MatchQuery via query bus → enables middleware (logging, caching, retry)
- Dispatch ScanCard/ConfirmMatch as commands via command bus
- Add `#[AsMessageHandler]` to handlers

---

## Wave 3 — Structural Improvements (Medium Impact, Low Risk)

### Phase 3.1 — Split TcgCardWeissSchwarzLoader [  ]

**Files to create:**
- `src/Import/TcgCard/Reader/JsonFileReader.php`
- `src/Import/TcgCard/Service/TcgCardImportService.php`

**What to do:**
- Extract file I/O + JSON parsing → `JsonFileReader`
- Extract orchestration (game/set creation, entity persistence, document creation) → `TcgCardImportService`
- Keep `TcgCardWeissSchwarzLoader` as format-specific mapper (row → entity)
- `LoadTcgCardsCommand` calls `TcgCardImportService` which uses `CardLoaderInterface`

### Phase 3.2 — Bounded Context Separation (User → Collection) [  ]

**Files to create:**
- `src/Collection/Entity/UserCardCollection.php` (or `CollectionEntry.php`)

**What to do:**
- Remove direct `ManyToMany` between `User` and `TcgCard`
- Introduce `UserCardCollection` aggregate (user_id, tcg_card_id, added_at)
- `CollectionController` queries this entity instead of `User::getCards()`
- Separate concern: User domain doesn't need to know about TcgCard

### Phase 3.3 — Architecture Tests (phpat) [  ]

**Files to create:**
- `tests/Architecture/LayerDependencyTest.php`
- `tests/Architecture/NamingConventionTest.php`

**What to do:**
- Enforce: Controllers must not depend on Repository implementations (only interfaces)
- Enforce: Domain (Entity, ValueObject) must not depend on Infrastructure (Doctrine, MongoDB)
- Enforce: Exception classes must live in `Exception/` namespace
- Enforce: Use Cases must not depend on Controllers
- Register in `phpstan.neon` under `services:` with `phpat.test` tag

---

## Wave 4 — Resilience Hardening (Medium Impact, Low Risk)

### Phase 4.1 — Timeout Configuration [  ]

**Files:**
- `config/packages/framework.yaml` or `config/services.yaml`

**What to do:**
- Set explicit timeout on Symfony HTTP client used by Vertex AI platform
- Set explicit timeout on Voyage AI HTTP calls
- Set explicit timeout on YuyuTei scraper HTTP client
- Default: 30s for AI calls, 15s for scraping

### Phase 4.2 — Fallback Strategies [  ]

**Files:**
- `src/TcgCardMatching/CardAnalyzerService.php`
- `src/TcgCardMatching/Query/MatchQueryHandler.php`

**What to do:**
- When Vertex AI circuit opens → return a "service degraded" DTO (not throw)
- When Voyage AI circuit opens → return empty match result with degradation flag
- Controller returns 503 with `Retry-After` header when services degraded
- Optional: cache last-known-good results for recently-scanned cards

### Phase 4.3 — Idempotency on Collection Writes [  ]

**Files:**
- `src/Controller/ApiMatchController.php` (or `ConfirmMatchUseCase` after Wave 2)

**What to do:**
- Add unique constraint on `user_tcg_card` join table (user_id, tcg_card_id)
- Or: check `User::getCards()->contains()` before adding
- Return 200 (not error) when re-confirming an already-collected card

---

## Key Decisions

| Decision | Rationale |
|---|---|
| Wave ordering: VOs → Use Cases → Structure → Resilience | VOs are leaf changes (no consumer changes yet); Use Cases depend on VOs; Structure builds on both |
| Doctrine custom types for VOs | Keep DB columns as strings but gain PHP type safety; zero-migration approach |
| Sync Messenger transport initially | Don't add async complexity until there's a need (no queue infrastructure yet) |
| phpat for architecture enforcement | CI-enforced boundaries prevent regression of new clean architecture rules |
| Separate Collection aggregate | Decouples User and TcgCard bounded contexts; enables collection-specific features later |

---

## Errors Encountered

| Error | Attempt | Resolution |
|-------|---------|------------|
| TcgCardRepositoryInterface::findOneBy covariant return type | Interface returned ?TcgCard but ServiceEntityRepository returns ?object | Changed interface to return ?object with @return PHPDoc |
| BrowseController double route prefix | Class-level name='app_browse_' + method name='app_browse_index' = 'app_browse_app_browse_index' | Fixed method route names to short form (index, game_sets, set_cards) |
| ApiScanControllerTest 302 after adding IsGranted | Tests didn't authenticate | Added createAuthenticatedClient() with test user seeding |
| Rate limiter autowiring | RateLimiterFactory not directly autowirable | Used #[Autowire(service: 'limiter.api_scan')] |
