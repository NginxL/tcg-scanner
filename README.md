# tcg-scanner

A Symfony 8 web application for scanning and managing TCG (Trading Card Game) card collections. Upload a photo of a card and the app uses AI to identify it and add it to your collection.

## Screenshots

| Login | Browse | Register |
|:---:|:---:|:---:|
| ![Login](docs/screenshots/login.png) | ![Browse](docs/screenshots/browse.png) | ![Register](docs/screenshots/register.png) |

## How it works

Two AI-powered identification pipelines run in parallel:

**LLM analysis** (`POST /api/scan`): The image is sent to Google Vertex AI (Gemini 2.5 Flash Lite), which returns a structured JSON response containing the card name, set code, card number, rarity, language, and confidence scores. Cards with `confidence_card_number >= 0.9` are persisted to Postgres. Uploaded images are stored in `public/uploads/`.

**Vector similarity search** (`POST /api/match`): The image is vectorized using Voyage AI (`voyage-multimodal-3.5`) and matched against pre-computed embeddings stored in MongoDB Atlas Vector Search (dot-product similarity, 1024 dimensions). All candidates scoring above 0.85 are returned. When multiple candidates cluster, the user picks the correct card via a choice UI. A separate `POST /api/match/confirm` endpoint adds the chosen card to the user's collection.

### User flow

```mermaid
flowchart TD
    A[User opens scanner] --> B[Camera initializes]
    B --> C[Background learning 3s]
    C --> D{Card detected?}
    D -- No --> D
    D -- Yes --> E[Stabilize 1.2s]
    E -- Motion detected --> C
    E -- Stable --> F[Send image to /api/match]
    F --> G{Candidates > 0.85?}
    G -- None --> C
    G -- 1 match --> H[Auto-confirm]
    G -- 2+ matches --> I[Show choice UI]
    I -- User picks card --> H
    H --> J[POST /api/match/confirm]
    J --> K[Show result + progress bar]
    K -- Card removed --> C
    K -- 2.5s hold --> L[Saved to collection]
    L --> C
```

### System architecture

```mermaid
graph TB
    subgraph Client
        Browser[Browser / Camera]
    end

    subgraph FrankenPHP Container
        Controller[Symfony Controllers]
        Analyzer[CardAnalyzerService]
        Matcher[MatchQueryHandler]
        Loader[TcgCardWeissSchwarzLoader]
    end

    subgraph External APIs
        VertexAI[Google Vertex AI<br/>gemini-2.5-flash-lite]
        VoyageAI[Voyage AI<br/>voyage-multimodal-3.5]
    end

    subgraph Databases
        Postgres[(PostgreSQL<br/>Cards, Users, Sets)]
        MongoDB[(MongoDB<br/>Embeddings, Vector Search)]
    end

    Browser -->|POST /api/scan| Controller
    Browser -->|POST /api/match| Controller
    Browser -->|POST /api/match/confirm| Controller

    Controller --> Analyzer
    Controller --> Matcher

    Analyzer -->|Image analysis| VertexAI
    Matcher -->|Vectorize query| VoyageAI
    Matcher -->|Vector search| MongoDB

    Loader -->|Import cards| Postgres
    Loader -->|Import documents| MongoDB
    Loader -->|Generate embeddings| VoyageAI

    Controller -->|Read/write cards| Postgres
    Controller -->|Read matches| MongoDB

    style VertexAI fill:#4285f4,color:#fff
    style VoyageAI fill:#6c5ce7,color:#fff
    style Postgres fill:#336791,color:#fff
    style MongoDB fill:#4db33d,color:#fff
```

### Data flow: card import pipeline

```mermaid
flowchart LR
    JSON[JSON files<br/>WeissSchwarz DB] --> Load[app:load-tcg-cards]
    Load --> PG[(PostgreSQL<br/>Entity: TcgCard)]
    Load --> MDB[(MongoDB<br/>Document: TcgCard)]
    MDB --> Vec[ai:store:vectorize]
    Vec --> VoyageAI[Voyage AI API]
    VoyageAI --> MDB2[(MongoDB<br/>embeddingVector 1024d)]
    MDB2 --> IDX[Vector Search Index<br/>dot-product]
```

## Tech stack

| Layer | Technology |
|---|---|
| Runtime | FrankenPHP (worker mode) + Caddy |
| Framework | Symfony 8 |
| Relational DB | PostgreSQL (Doctrine ORM) |
| Document/Vector DB | MongoDB (Doctrine ODM + Atlas Vector Search) |
| LLM platform | Google Vertex AI — `gemini-2.5-flash-lite` |
| Embedding model | Voyage AI — `voyage-multimodal-3.5` |
| AI integration | Symfony AI Bundle (`symfony/ai-bundle`) |
| Frontend | Webpack Encore, Stimulus, Tailwind CSS |
| Real-time | Mercure (built into FrankenPHP) |

## Requirements

- Docker + Docker Compose
- A Google Cloud project with Vertex AI enabled and a service account key (`GOOGLE_APPLICATION_CREDENTIALS`)
- A Voyage AI API key
- A MongoDB instance with Atlas Vector Search (local or Atlas)

## Setup

1. Create `.env.local` (never committed) and set the required values there. `.env` holds the defaults and contains no secrets.

Required variables:

```
APP_SECRET=<random string>

# Google Vertex AI
VERTEX_AI_PROJECT_ID=your-gcp-project
VERTEX_AI_LOCATION=us-central1
GOOGLE_APPLICATION_CREDENTIALS=/path/to/service-account.json

# Voyage AI
VOYAGE_API_KEY=your-voyage-key

# Databases (defaults work with Docker Compose)
DATABASE_URL="postgresql://app:!ChangeMe!@database:5432/app?serverVersion=16&charset=utf8"
MONGODB_URI=mongodb://root:root@mongodb:27017/?directConnection=true
MONGODB_DB=symfony
```

2. Build and start the containers:

```bash
make start
```

3. Run database migrations:

```bash
make sf-migrate
```

## Importing card data

Card data must be imported before vector search works. Currently only Weiss Schwarz is supported.

1. Place JSON export files (one per set) in `files/WeissSchwarz-JP-DB/` or `files/WeissSchwarz-ENG-DB/`.

2. Import into Postgres and MongoDB:

```bash
make sf-import-ws-jp   # Japanese
make sf-import-ws-en   # English
```

3. Generate vector embeddings for the imported cards:

```bash
make sf c="ai:store:vectorize --regex=<findId-pattern>"
# e.g. all cards: --regex=.*
# e.g. one set:   --regex=SFN
```

This runs in batches of 500 and can be re-run safely — it skips cards that already have embeddings.

## Common commands

```bash
make up              # Start containers
make down            # Stop containers
make logs            # Follow logs
make sh              # Shell into the PHP container
make test            # Run PHPUnit
make cc              # Clear Symfony cache
make sf c="<cmd>"    # Run any bin/console command
```

### Code quality

```bash
make quality         # Run all checks (ECS + PHPStan + Rector dry-run)
make phpstan         # PHPStan static analysis (level max, 10 extensions)
make ecs             # ECS coding standard check (PSR-12 + strict)
make ecs-fix         # ECS auto-fix
make rector          # Rector dry-run (PHP 8.4 + Symfony 8)
make rector-fix      # Rector auto-fix
make infection       # Infection mutation testing (XDEBUG_MODE=coverage)
```

### Database backup/restore

```bash
make export-postgres  # Dump Postgres to backup/postgres_backup.sql
make import-postgres  # Restore Postgres from that file
make export-mongo     # Dump MongoDB to backup/mongo_backup/
make import-mongo     # Restore MongoDB from that directory
```

## Application routes

| Route | Method | Auth | Description |
|---|---|---|---|
| `/` | GET | No | Home / landing |
| `/scan` | GET | No | Card scanner UI (manual LLM) |
| `/api/scan` | POST | Yes | LLM-based scan endpoint (multipart `image`) |
| `/api/match` | POST | Yes | Vector-search match endpoint (multipart `image`) |
| `/api/match/confirm` | POST | Yes | Confirm and add a matched card to collection |
| `/browse` | GET | No | Browse games, sets, and cards |
| `/collection` | GET | Yes | User's personal card collection |
| `/register` | GET/POST | No | Registration with email verification |
| `/login` | GET/POST | No | Login |

**Rate limiting:** `/api/scan` (10 req/min), `/api/match` (20 req/min) per IP — sliding window.

## Architecture

### Domain structure

```
src/
├── Controller/                  # HTTP layer — thin controllers delegating to services
├── TcgCardMatching/             # Card recognition domain
│   ├── CardAnalyzerInterface    # Port: LLM card analysis
│   ├── CardAnalyzerService      # Adapter: Vertex AI implementation
│   ├── CardMatcherInterface     # Port: vector-search matching
│   ├── Query/                   # MatchQuery + MatchQueryHandler (CQRS query side)
│   ├── Document/                # MongoDB result documents (MatchCandidate, MatchQueryResult)
│   ├── Exception/               # Domain exceptions (CardAnalysisFailedException, etc.)
│   └── ValueObject/             # RequestedObject (embeddable query)
├── Import/
│   ├── TcgCard/                 # Weiss Schwarz JSON loader + console commands
│   │   └── Loader/
│   │       └── CardLoaderInterface  # Strategy interface for card loaders
│   ├── MarketPrice/             # YuyuTei price importer
│   └── Exception/               # Import-specific exceptions
├── Shared/TcgCard/              # Cross-domain shared kernel
│   ├── Entity/                  # Postgres: TcgCard, TcgSet, TcgGame
│   ├── Document/                # MongoDB: TcgCard (with embeddingVector)
│   ├── Repository/              # TcgCardRepositoryInterface + implementations
│   ├── Dto/                     # CardRecognitionDto, CardInfoDto, MarketContextDto, MetadataDto
│   └── Factory/                 # TcgCardFactory
└── User/                        # User entity, registration, email verification
```

### Dual-database design

Every card exists in two stores linked by `findId` (`cardNumber + ' ' + rarity`):

- **PostgreSQL** — relational data: name, card number, rarity, set/game relations, source JSON, image URL
- **MongoDB** — vector store: summary text, image URLs, 1024-dimensional embedding vector for Atlas Vector Search

### AI integration

The Symfony AI bundle (`symfony/ai-bundle`) provides the integration layer. Each AI platform uses a scoped HTTP client with automatic retry (3 retries, exponential backoff, 30s timeout):

| Platform | Service | HTTP Client | Purpose |
|---|---|---|---|
| Vertex AI | `ai.platform.vertexai` | `ai.http_client.vertex_ai` | LLM card image analysis |
| Voyage AI | `ai.platform.voyage` | `ai.http_client.voyage` | Multimodal embeddings for vector search |

### Code quality tooling

| Tool | Config | Level/Sets |
|---|---|---|
| PHPStan | `phpstan.neon` | Level max, 10 extensions, no baseline |
| ECS | `ecs.php` | PSR-12 + common + strict + cleanCode |
| Rector | `rector.php` | PHP 8.4 + Symfony 8 + Doctrine + PHPUnit |
| Infection | `infection.json5` | Path coverage, MSI >= 80% |

PHPStan extensions: `strict-rules`, `deprecation-rules`, `doctrine`, `phpunit`, `symfony`, `shipmonk/phpstan-rules`, `voku/phpstan-rules`, `tomasvotruba/cognitive-complexity`, `tomasvotruba/type-coverage`, `phpat/phpat`.

## Testing

```bash
make test                                    # All tests (excluding E2E)
make test c="--testsuite=E2E"                # E2E browser tests (requires Selenium)
make test c="tests/path/to/FooTest.php"      # Single test file
```

E2E tests require the PHP container running with `APP_ENV=test` so the browser and the test kernel share the same database. CI handles this automatically. For local E2E:

```bash
APP_ENV=test docker compose up -d php
make test c="--testsuite=E2E"
docker compose up -d php   # switch back to dev
```

## Documentation

- [`docs/scanner.md`](docs/scanner.md) — XState state machine, background learning, motion detection, pinch-to-zoom, frame capture, and differences between the vector and LLM scanners
- [`docs/camera.md`](docs/camera.md) — Camera calibration parameters (BG_LEARN_DURATION, BG_LEARN_ALPHA)
- [`CLAUDE.md`](CLAUDE.md) — Instructions for Claude Code AI assistant
