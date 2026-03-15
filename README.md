# tcg-scanner

A Symfony 8 web application for scanning and managing TCG (Trading Card Game) card collections. Upload a photo of a card and the app uses AI to identify it and add it to your collection.

## How it works

Two AI-powered identification pipelines run in parallel:

**LLM analysis** (`POST /api/scan`): The image is sent to Google Vertex AI (Gemini 2.5 Flash Lite), which returns a structured JSON response containing the card name, set code, card number, rarity, language, and confidence scores. Cards with `confidence_card_number >= 0.9` are persisted to Postgres. Uploaded images are stored in `public/uploads/`.

**Vector similarity search** (`POST /api/match`): The image is vectorized using Voyage AI (`voyage-multimodal-3.5`) and matched against pre-computed embeddings stored in MongoDB Atlas Vector Search (dot-product similarity, 1024 dimensions). If the top result scores above 0.85, the card is automatically added to the authenticated user's collection.

## Tech stack

| Layer | Technology |
|---|---|
| Runtime | FrankenPHP (worker mode) + Caddy |
| Framework | Symfony 8 |
| Relational DB | PostgreSQL (Doctrine ORM) |
| Document/Vector DB | MongoDB (Doctrine ODM + Atlas Vector Search) |
| LLM platform | Google Vertex AI — `gemini-2.5-flash-lite` |
| Embedding model | Voyage AI — `voyage-multimodal-3.5` |
| Frontend | Webpack Encore, Stimulus, Tailwind CSS |
| Real-time | Mercure (built into FrankenPHP) |

## Requirements

- Docker + Docker Compose
- A Google Cloud project with Vertex AI enabled and a service account key (`GOOGLE_APPLICATION_CREDENTIALS`)
- A Voyage AI API key
- A MongoDB instance with Atlas Vector Search (local or Atlas)

## Setup

1. Copy the environment file and fill in the required values:

```bash
cp .env.dist .env.local
```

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

make export-postgres  # Dump Postgres to backup/postgres_backup.sql
make import-postgres  # Restore Postgres from that file
make export-mongo     # Dump MongoDB to backup/mongo_backup/
make import-mongo     # Restore MongoDB from that directory
```

## Application routes

| Route | Auth | Description |
|---|---|---|
| `/` | No | Home / landing |
| `/scan` | No | Card scanner UI |
| `/api/scan` | No | LLM-based scan endpoint (multipart `image`) |
| `/api/match` | Yes | Vector-search match endpoint (multipart `image`) |
| `/browse` | No | Browse games, sets, and cards |
| `/collection` | Yes | User's personal card collection |
| `/register` | No | Registration with email verification |
| `/login` | No | Login |

## Documentation

- [`docs/scanner.md`](docs/scanner.md) — in-depth technical documentation for both scanner pages, covering the XState state machine, background learning, motion detection, pinch-to-zoom, frame capture strategy, and the differences between the automatic vector scanner and the manual LLM scanner

## Project structure

```
src/
├── Controller/          # HTTP layer (scan, match, browse, collection, auth)
├── TcgCardMatching/     # Card recognition domain
│   ├── CardAnalyzerService.php   # Vertex AI image → CardRecognitionDto
│   ├── Query/                    # MatchQuery + MatchQueryHandler (vector search)
│   ├── Store/                    # DoctrineODMStore (StoreInterface adapter)
│   ├── Document/                 # MongoDB result documents
│   └── ValueObject/              # RequestedObject (embeddable query)
├── Import/
│   ├── TcgCard/                  # Weiss Schwarz JSON loader + console commands
│   └── MarketPrice/              # Yuyutei price importer
├── Shared/TcgCard/      # Entities, documents, repositories, DTOs shared across domains
│   ├── Entity/          # Postgres: TcgCard, TcgSet, TcgGame
│   ├── Document/        # MongoDB: TcgCard (with embeddingVector)
│   └── Dto/             # CardRecognitionDto, CardInfoDto, MarketContextDto, MetadataDto
└── User/                # User entity, registration, email verification
```
