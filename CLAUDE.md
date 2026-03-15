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

`CardAnalyzerService` uses `#[Autowire(service: 'ai.traceable_platform.vertexai')]`.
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
