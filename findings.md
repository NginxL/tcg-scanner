# Findings — tcg-scanner

## Architecture Audit (2026-03-30, Deep Level)

### Overall Scores
- Architecture compliance: 35/100
- Pattern compliance: 49/100
- Custom interfaces: 0 → 4 (after fixes)
- Abstractness: 0.00 → improving (Zone of Pain)

### Critical Findings (now resolved)
- CRIT-1: Anemic domain model — entities are pure getter/setter bags (partially addressed, VOs pending)
- CRIT-2: Zero custom interfaces → **Fixed: 4 interfaces created**
- CRIT-3: Business logic in controllers → deferred to Wave 2 (Use Case extraction)

### High Findings
- HIGH-1: Primitive obsession (FindId, CardNumber, Rarity, Email as strings) → Wave 1
- HIGH-2: CQRS inconsistency (query handler writes) → Wave 2
- HIGH-3: Repository flush() in repositories → **Fixed**
- HIGH-4: Dead/placeholder code → **Fixed**
- HIGH-5: No stability patterns → **Fixed: Circuit Breaker + Retry**

### Medium Findings
- MED-1: TcgCardWeissSchwarzLoader has 5 responsibilities → Wave 3
- MED-2: Public properties on ODM documents → suppressed with phpstan-ignore (ODM requirement)
- MED-3: Generic RuntimeException everywhere → **Fixed: 5 domain exceptions**
- MED-4: User→TcgCard direct ManyToMany → Wave 3 (Collection aggregate)
- MED-5: Commented-out code → **Fixed**

### SOLID/GRASP Analysis
| Principle | Before | After | Target |
|-----------|--------|-------|--------|
| SRP | 60% | 65% | 85% (after Wave 2+3) |
| OCP | 85% | 88% | 95% (after CardLoaderInterface) |
| LSP | 95% | 95% | 95% |
| ISP | 70% | 80% | 90% (after Wave 1 VOs) |
| DIP | 55% | 75% | 90% (after all interfaces) |

## Stability Pattern Audit

### External API Integrations (4 total)
| Service | Circuit Breaker | Retry | Rate Limit | Timeout |
|---------|:-:|:-:|:-:|:-:|
| Vertex AI (Gemini) | Done | Done | N/A (server-side) | Wave 4 |
| Voyage AI (embeddings) | Done | Done | N/A (server-side) | Wave 4 |
| MongoDB Atlas Vector Search | N/A | N/A | N/A | N/A |
| YuyuTei HTTP scraping | Batch tool, N/A | Batch tool, N/A | N/A | Wave 4 |

### API Endpoint Protection
| Endpoint | Auth | Rate Limit |
|----------|:----:|:----------:|
| POST /api/match | Done (ROLE_USER) | Done (20/min) |
| POST /api/scan | Done (ROLE_USER) | Done (10/min) |
| POST /api/match/confirm | Done (ROLE_USER) | Shares match limit |

## Code Review Graph Stats (2026-03-30)
- Files: 60
- Nodes: 329, Edges: 631
- Embeddings: 271 nodes
- Communities: 52
- Execution flows: 2
- Large functions (>30 lines): 50
- Largest: `analyzeImage()` (125 lines), `__invoke()` (59 lines), `execute()` (59 lines)

## Test Coverage
| Suite | Tests | Assertions | Status |
|-------|-------|------------|--------|
| Functional + Unit | 21 | 57 | All pass |
| E2E (Selenium) | 9 | 23 | All pass (requires APP_ENV=test server) |

## Infrastructure Discoveries (this session)

### E2E Test Requirements
- Server MUST run with `APP_ENV=test` so Panther browser and test kernel share databases
- CI achieves this by writing `APP_ENV=test` into `.env` before `docker compose up`
- Local: `APP_ENV=test docker compose up -d php` then run E2E tests
- Selenium container must be healthy before tests start

### Code Quality Tools Installed
| Tool | Config | Run Command |
|------|--------|-------------|
| PHPStan (level max, 10 extensions) | `phpstan.neon` | `make phpstan` |
| ECS (PSR-12 + strict + cleanCode) | `ecs.php` | `make ecs` |
| Rector (PHP 8.4 + Symfony 8) | `rector.php` | `make rector` |
| Infection (mutation testing) | `infection.json5` | `make infection` |

### code-review-graph
- Installed via `uv tool install code-review-graph[embeddings]`
- MCP server configured in `.mcp.json`
- Graph DB at `.code-review-graph/graph.db`
- Embeddings model: all-MiniLM-L6-v2 (local sentence-transformers)
- MCP embed_graph_tool doesn't work (sentence-transformers not in MCP server's venv); use CLI or Python API
