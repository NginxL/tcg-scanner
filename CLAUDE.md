# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

All commands run via `make` from the project root:

```bash
make up              # Start containers (detached)
make down            # Stop containers
make build           # Rebuild Docker images
make start           # Build + start
make logs            # Follow logs
make sh              # Shell into FrankenPHP container
make test            # Run full PHPUnit suite
make test c="tests/path/FooTest.php"  # Run a single test file
make cc              # Clear Symfony cache
make sf c="<command>"  # Run any bin/console command
make sf-migrate      # Run Doctrine migrations
```

Code quality commands:

```bash
make quality         # Run all checks (ECS + PHPStan + Rector dry-run)
make phpstan         # PHPStan static analysis
make ecs             # ECS coding standard check
make ecs-fix         # ECS auto-fix
make rector          # Rector dry-run
make rector-fix      # Rector auto-fix
make infection       # Infection mutation testing (uses XDEBUG_MODE=coverage)
```

Import commands (require JSON source files mounted under `files/`):

```bash
make sf-import-ws-jp   # Import Weiss Schwarz JP cards (sets memory_limit=-1)
make sf-import-ws-en   # Import Weiss Schwarz EN cards
make sf c="ai:store:vectorize --regex=<pattern>"  # Generate embeddings for cards matching findId regex
```

## Architecture

### Dual-database TcgCard design

Every card exists in **two stores** linked by the `findId` field:

- **Postgres** (`src/Shared/TcgCard/Entity/TcgCard.php`) — relational data: name, card number, rarity, set/game relations, source JSON, image URL. `findId` is derived from `cardNumber + ' ' + rarity`.
- **MongoDB** (`src/Shared/TcgCard/Document/TcgCard.php`) — the same card as a document with a `summary` string, `imageUrls`, and `embeddingVector` (1024-dim float array). Used exclusively for vector search.

The `findId` is the cross-store key: the matching pipeline finds a MongoDB document and then looks up the Postgres entity via `TcgCardRepository::findOneBy(['findId' => ...])`.

### Import pipeline

Card data flows through three stages:

1. **Load** (`app:load-tcg-cards`): Reads JSON files, persists a Postgres entity and a MongoDB document (no embedding yet) for each card. Only Weiss Schwarz format is implemented (`TcgCardWeissSchwarzLoader`).
2. **Vectorize** (`ai:store:vectorize`): Queries MongoDB for documents where `embeddingVector IS NULL` (filtered by `--regex` on `findId`), batches them in chunks of 500, calls the Voyage `voyage-multimodal-3.5` model, and writes vectors back to MongoDB via `findAndUpdate`.
3. **Ensure indexes**: `$schemaManager->ensureIndexes()` + `createSearchIndexes()` must be called before the first vector search (done in the loader and in `ApiMatchController`). The MongoDB vector search index is named `default` on path `embeddingVector`.

### Two card-matching approaches

| Approach | Entry point | How it works |
|---|---|---|
| **LLM analysis** | `CardAnalyzerService::analyzeImage()` | Sends image to Vertex AI (`gemini-2.5-flash-lite`), returns structured `CardRecognitionDto` (name, set\_code, card\_number, rarity, confidence scores). No DB lookup — caller must resolve the DTO to a card. |
| **Vector search** | `MatchQueryHandler` | Vectorizes the query (text + optional image) via Voyage, runs MongoDB Atlas Vector Search (top-10, 200 candidates, dot-product), persists a `MatchQueryResult` document, returns `MatchCandidate[]` with scores. `ApiMatchController` auto-adds a card to the user's collection when score > 0.85. |

`CardAnalyzerService` uses `#[Autowire(service: 'ai.platform.vertexai')]`.
`MatchQueryHandler` uses the same platform alias for LLM calls but `#[Autowire(service: 'ai.vectorizer.voyage')]` for embeddings.

### AI bundle configuration

`config/packages/ai.yaml` configures one vectorizer:

```yaml
vectorizer:
  voyage:
    platform: 'ai.platform.voyage'
    model: 'voyage-multimodal-3.5'
```

The Vertex AI and Voyage platforms are wired in `config/packages/ai_vertex_ai_platform.yaml` and `config/packages/ai_voyage_platform.yaml`. `DoctrineODMStore` (`src/TcgCardMatching/Store/DoctrineODMStore.php`) implements `StoreInterface` and is wired in `services.yaml` with `$documentClass: 'App\Document\TcgCard'` (note: this is a stale class reference — the real document class is `App\Shared\TcgCard\Document\TcgCard`).

### Shared domain vs. feature domains

- `src/Shared/TcgCard/` — entities, repositories, DTOs, and the MongoDB document that are shared across features.
- `src/TcgCardMatching/` — the card-recognition feature: `CardAnalyzerService`, CQRS-style `MatchQuery`/`MatchQueryHandler`, `DoctrineODMStore`, `RequestedObject` value object, and MongoDB result documents.
- `src/Import/` — data import: `TcgCardWeissSchwarzLoader` (only TCG game implemented), `LoadTcgCardsCommand`, `VectorizeCommand`, and market-price importer.
- `src/User/` — user entity, registration, and email verification.

### No tests yet

`tests/` contains only `bootstrap.php`. PHPUnit is configured and `make test` works, but there are no test classes.

## Guidelines

- `.claude/coding-php.md` — PHP Coding Guidelines
- `.claude/testing.md` — Testing, PHPStan, CI Pipeline

## Rules

- No `DateTime` — use `DateTimeImmutable` only
- No `var_dump`/`dump`/`dd`
- No `empty()`
- No `ignoreErrors` in phpstan.neon
- Conventional Commits: `feat:`, `fix:`, `refactor:`, `test:`, `docs:`, `chore:`
- Use Sonnet (model: "sonnet") for sub-agents, Opus for planning
- Docker is the only host dependency
- All timestamps in UTC
- Always check Context7 for existing Symfony components before writing custom implementations
- Prefer Symfony interfaces over concrete classes to reduce coupling (e.g. `HttpClientInterface`, `PlatformInterface`)

## Key Technical Decisions

- **FrankenPHP = ZTS PHP** → PCOV doesn't work, use XDEBUG_MODE=coverage
- **Test container**: `php` (not `frankenphp`) — run tests via `docker compose exec php vendor/bin/phpunit`

<!-- code-review-graph MCP tools -->
## MCP Tools: code-review-graph

This project uses **code-review-graph** for structural code analysis via MCP.

### Available Tools

| Tool | Description |
|------|-------------|
| `build_or_update_graph` | Build or incrementally update the knowledge graph |
| `detect_changes` | Risk-scored change impact analysis for code review |
| `get_impact_radius` | Blast radius from changed files |
| `get_review_context` | Focused review context with source snippets |
| `get_affected_flows` | Find execution flows affected by changes |
| `query_graph` | Predefined graph queries (callers, callees, imports, tests) |
| `semantic_search_nodes` | Search by name or semantic similarity |
| `list_flows` / `get_flow` | Explore execution flows |
| `list_communities` / `get_community` | Explore code communities |
| `get_architecture_overview` | High-level architecture from communities |
| `find_large_functions` | Find oversized functions/classes |
| `refactor_tool` / `apply_refactor_tool` | Graph-powered refactoring |
| `list_graph_stats` | Codebase metrics |
| `embed_graph` | Compute vector embeddings for semantic search |

### Workflow

1. The graph auto-updates on file changes (via hooks).
2. Use `detect_changes` for code review.
3. Use `get_affected_flows` to understand impact.
4. Use `query_graph` pattern="tests_for" to check coverage.
