# Progress Log — tcg-scanner

## 2026-03-30 — Session: Code Quality Tooling & Architecture Improvements

### Status: COMPLETE

**Branch:** `chore/code-quality-tooling` (target: `feat/multiple-candidates`)

### What was done

#### Phase 1 — Code Quality Tooling
- [x] Transferred rules from smart-habit-app (CLAUDE.md, .claude/ configs)
- [x] Added declare(strict_types=1) to 25 files
- [x] Installed 10 PHPStan extensions + configured level max, no baseline
- [x] Installed ECS, Rector, Infection with matching smart-habit-app configs
- [x] Fixed all 323 PHPStan errors (was 287 at level 5, grew to 323 at level max)
- [x] Created Makefile targets: phpstan, ecs, ecs-fix, rector, rector-fix, infection, quality
- [x] Configured Infection with --path-coverage and XDEBUG_MODE=coverage

#### Phase 2 — Architecture Audit
- [x] Deep architecture audit (DDD, CQRS, Clean Architecture, SOLID, GRASP)
- [x] Deep design patterns audit (Stability, Behavioral, Structural, Creational, Integration)
- [x] code-review-graph: built graph (329 nodes, 631 edges), computed embeddings (271 nodes)
- [x] Change impact analysis (53 files changed, 125 test gaps identified)

#### Phase 3 — Implementing Audit Recommendations
- [x] Circuit Breaker + Retry patterns for Vertex AI and Voyage AI
- [x] 4 domain interfaces (CardAnalyzerInterface, CardMatcherInterface, TcgCardRepositoryInterface, CardLoaderInterface)
- [x] 5 domain exceptions (CardAnalysisFailedException, VectorizationFailedException, VectorSearchFailedException, InvalidCardDataException, ImportFailedException)
- [x] Rate limiting on POST /api/match (20/min) and POST /api/scan (10/min)
- [x] IsGranted('ROLE_USER') added to ApiScanController
- [x] Dead code removed from 4 placeholder controllers
- [x] Commented-out code removed from CardAnalyzerService, MatchQueryHandler, repositories
- [x] Repository flush() calls moved to callers (unit-of-work fix)
- [x] Hardcoded dummy data removed from CollectionController

#### Phase 4 — Quality Gate Verification
- [x] PHPStan level max: 0 errors
- [x] ECS: 0 errors
- [x] Rector dry-run: 0 changes
- [x] Functional + Unit tests: 21/21 pass (57 assertions)
- [x] E2E tests: 9/9 pass (23 assertions, APP_ENV=test server)

### Bugs Fixed During Session
- BrowseController route name double-prefix (app_browse_app_browse_index)
- ApiScanControllerTest 302 redirect after adding IsGranted (needed auth)
- TcgCardRepositoryInterface covariant return type (PHP doesn't allow narrowing)
- Rector-introduced return type regressions in MatchQueryHandler

### Files Changed
- ~60 files modified across src/, tests/, config/, and project root
- 11 new files created (interfaces, exceptions, resilience patterns, configs)

### Next Steps (see task_plan.md)
- Wave 1: Value Objects (FindId, CardNumber, Rarity, Email) + Doctrine custom types
- Wave 2: Use Case extraction + CQRS fix + Messenger integration
- Wave 3: Loader split + Collection aggregate + phpat architecture tests
- Wave 4: Timeout config + fallback strategies + idempotency

---

## 2026-03-15 — Session: E2E Coverage Gaps

### Status: COMPLETE

- Assessed current test suite (17 tests, all green)
- Identified 5 coverage gaps
- Final test count: 25 tests, all green

---

## 2026-03-15 — Session: Multi-candidate Match UI

### Status: COMPLETE

- Refactored ApiMatchController for multi-candidate response
- Added POST /api/match/confirm endpoint
- Frontend XState: choosing + confirming states
- E2E test: testChoiceUIAppearsWhenMultipleCandidates
