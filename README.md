# tcg-scanner

A Symfony 8 web application for scanning and managing TCG (Trading Card Game) card collections. Point your camera at a card and the app identifies it via vector similarity search and adds it to your collection. LLM-based scanning is on the roadmap.

## Try the demo

Docker with Compose and `make` are all you need, and no API key:

```bash
git clone <this repository> && cd tcg-scanner
make demo
```

The first run builds the images and the frontend assets, which takes a few minutes. When it finishes it prints the URL
(`https://localhost` unless you changed `HTTPS_PORT`; the certificate is self-signed, so the browser asks you to accept
it) and the login: **`demo@example.com` / `demo-password-2026`**. If port 80 or 443 is taken, run for example
`HTTP_PORT=8080 HTTPS_PORT=8443 HTTP3_PORT=8443 make demo`.

What is simulated: the demo ships 12 invented cards of an invented game ("Orrery Tactics") with generated artwork, so no
real card names or images are involved. Card recognition does not call Voyage AI. The demo vectorizer only knows the
sample images (matched by the SHA-256 of the uploaded bytes) and returns a fixed vector per card, so the real MongoDB
vector search, the 0.85 score threshold and the confirm/collection flow run unchanged. Every other image finds nothing,
and a notice says so. On the scan page, tap a sample card below the viewfinder to scan it; the camera path is untouched
but cannot recognise anything else. Every page shows the notice "Demo mode: card recognition is simulated". Any other
outgoing HTTP request from the app fails with an error in the log.

The demo runs with `APP_ENV=demo` and its own databases (`<POSTGRES_DB>_demo` in Postgres, `<MONGODB_DB>_demo` in
MongoDB), so it never touches data of a normal stack in the same Compose project. `make up` returns to the normal
environment; `make demo` again reloads the samples (the seeder is idempotent). `make demo-smoke` checks a running demo
(login, a sample match, a non-sample image, `/match`, `/browse`); `bin/demo-smoke.sh <base-url>` does the same from the
host. The samples live in `demo/` (`make demo-images` regenerates the artwork with `demo/generate-images.php`); the
directory is not part of the production image, and the demo services (`App\Demo\`) exist only in `APP_ENV=demo`.

## Screenshots

| Login | Browse | Register |
|:---:|:---:|:---:|
| ![Login](docs/screenshots/login.png) | ![Browse](docs/screenshots/browse.png) | ![Register](docs/screenshots/register.png) |

## How it works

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
        Matcher[MatchQueryHandler]
        Loader[TcgCardWeissSchwarzLoader]
    end

    subgraph External APIs
        VoyageAI[Voyage AI<br/>voyage-multimodal-3.5]
    end

    subgraph Databases
        Postgres[(PostgreSQL<br/>Cards, Users, Sets)]
        MongoDB[(MongoDB<br/>Embeddings, Vector Search)]
    end

    Browser -->|POST /api/match| Controller
    Browser -->|POST /api/match/confirm| Controller

    Controller --> Matcher

    Matcher -->|Vectorize query| VoyageAI
    Matcher -->|Vector search| MongoDB

    Loader -->|Import cards| Postgres
    Loader -->|Import documents| MongoDB
    Loader -->|Generate embeddings| VoyageAI

    Controller -->|Read/write cards| Postgres
    Controller -->|Read matches| MongoDB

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
| Embedding model | Voyage AI — `voyage-multimodal-3.5` |
| AI integration | Symfony AI Bundle (`symfony/ai-bundle`) |
| Frontend | Webpack Encore, Stimulus, Tailwind CSS |

## Requirements

- Docker + Docker Compose
- A Voyage AI API key (not needed for the demo)
- A MongoDB instance with Atlas Vector Search (local or Atlas)

## Setup

1. `make start` creates `.env.local` (never committed) with a random `APP_SECRET` when it does not exist, and never
   touches an existing one. Put your own values there. `.env` holds the defaults and contains no secrets.

Variables you will want to set in `.env.local`:

```
# Voyage AI (needed for embeddings and card matching)
VOYAGE_API_KEY=your-voyage-key
```

The database settings need no changes with Docker Compose.

2. Build the images and the frontend assets, then start the containers (Docker and `make` are the only host
   dependencies; the frontend is built in a bun container):

```bash
make start
```

   The MongoDB indexes, including the vector search index, are created when the `php` container starts.

3. Run database migrations:

```bash
make sf-migrate
```

### Environment variables

Symfony reads `.env` (defaults, committed), then `.env.local` (yours, git-ignored), then `.env.<APP_ENV>`; real
environment variables win. Docker Compose reads `.env` and `.env.local` through `make` (see the `Makefile`).

| Variable | Required | Default | Purpose |
|---|---|---|---|
| `APP_SECRET` | yes | empty in `.env`; `make` writes a random value to `.env.local` | Symfony secret (CSRF, remember-me, signed URLs) |
| `VOYAGE_API_KEY` | yes, except in the demo | empty | Voyage AI key for card matching and `ai:store:vectorize` |
| `DATABASE_URL` | with Compose: set by `compose.yaml` | Postgres service `database` | Doctrine ORM connection |
| `MONGODB_URI` | with Compose: set by `compose.yaml` | MongoDB service `mongodb` | MongoDB connection (needs Atlas Vector Search, as the bundled `mongodb-atlas-local` image has) |
| `MONGODB_DB` | no | `symfony` | MongoDB database name (`_demo` is appended in the demo, the test environment uses `symfony_test`) |
| `APP_ENV` | no | `dev` | `dev`, `test`, `demo` (see above) or `prod` |
| `APP_DEBUG` | no | by environment | Symfony debug mode |
| `REGISTRATION_ENABLED` | no | `0` | Enables `/register` (needs a real `MAILER_DSN`) |
| `MAILER_DSN` / `MAILER_FROM` | no | `null://null` / `no-reply@example.com` | Mail transport and sender (the dev stack delivers to mailpit) |
| `DEFAULT_URI` | no | built from `SERVER_NAME` and `HTTPS_PORT` by Compose | Base URL for links generated in console commands |
| `SERVER_NAME` | no | `localhost *.local` (in `.env`) | Host names Caddy answers to |
| `CADDY_TRUSTED_PROXIES` | no | `127.0.0.1/32` | CIDRs of reverse proxies in front of Caddy |
| `POSTGRES_USER`, `POSTGRES_PASSWORD`, `POSTGRES_DB`, `POSTGRES_VERSION` | no (required by `compose.prod.yaml`, except the version) | `app`, `!ChangeMe!`, `app`, `16` | Compose Postgres service and `DATABASE_URL` |
| `MONGODB_USERNAME`, `MONGODB_PASSWORD` | no (required by `compose.prod.yaml`) | `root`, `root` | Compose MongoDB service and `MONGODB_URI` |
| `HTTP_PORT`, `HTTPS_PORT`, `HTTP3_PORT` | no | `80`, `443`, `443` | Published app ports |
| `POSTGRES_PORT`, `MONGODB_PORT`, `SELENIUM_PORT` | no | `5432`, `27017`, `4444` | Published dev ports |
| `APP_BIND_ADDRESS`, `DEV_BIND_ADDRESS` | no | `127.0.0.1` | Interface the dev ports are published on |

## Importing card data

Card data must be imported before vector search works. Currently only Weiss Schwarz is supported.

Card data is not part of this repository (`files/` is git-ignored), and the app ships no real card data. The two
directory names the `make` targets expect are the names of the public community databases
[CCondeluci/WeissSchwarz-ENG-DB](https://github.com/CCondeluci/WeissSchwarz-ENG-DB) and
[CCondeluci/WeissSchwarz-JP-DB](https://github.com/CCondeluci/WeissSchwarz-JP-DB) on GitHub. Cloning them into `files/`
works, since the importer reads every `*.json` below the directory. Those repositories declare no license: check their
terms and the card publisher's rights before you use or redistribute the data.

1. Place the JSON files in `files/WeissSchwarz-JP-DB/` or `files/WeissSchwarz-ENG-DB/` (or pass another directory with
   `app:load-tcg-cards --root=<dir> --language=<language>`).

   Each file is a JSON array with one object per card. The loader (`TcgCardWeissSchwarzLoader`) reads these keys and
   ignores the others; a card without a string `rarity` is skipped, any other missing key becomes an empty string:

   | Key | Meaning |
   |---|---|
   | `code` | Card number, for example `5HY/W101-E001` |
   | `rarity` | Rarity, for example `RR` (`code` + space + `rarity` is the cross-store key `findId`) |
   | `name` | Card name |
   | `image` | Absolute URL of the card image |
   | `set` | Set code, for example `5HY` |
   | `expansion` | Set name |

   ```json
   [
       {
           "name": "Example Card",
           "code": "ABC/W01-001",
           "rarity": "RR",
           "expansion": "Example Set",
           "set": "ABC",
           "image": "https://example.com/cards/ABC_W01_001.png"
       }
   ]
   ```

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
make assets          # Build the frontend assets once (bun container, production build)
make assets-watch    # Rebuild the frontend assets on every change (development build)
make sf-mongo-indexes # (Re)create the MongoDB indexes and the vector search index
make help            # List every target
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
make import-postgres CONFIRM=yes  # Restore Postgres from that file (drops and recreates the tables)
make export-mongo     # Dump MongoDB to backup/mongo_backup/
make import-mongo CONFIRM=yes     # Restore MongoDB from that directory (drops the collections in the dump)
```

Destructive targets (`import-postgres`, `import-mongo`, `sf-setup-database`) refuse to run without `CONFIRM=yes`.

## Application routes

All routes require login except the ones marked "No" (default-deny `access_control` in `config/packages/security.yaml`).

| Route | Method | Auth | Description |
|---|---|---|---|
| `/` | GET | Yes | Redirects to `/match` |
| `/match` | GET | Yes | Camera scan page |
| `/api/match` | POST | Yes | Vector-search match endpoint (multipart `image`: JPEG/PNG/WebP, max 5 MB) |
| `/api/match/confirm` | POST | Yes | Confirm and add a matched card to collection |
| `/browse` | GET | Yes | Browse games, sets, and cards |
| `/collection` | GET | Yes | User's personal card collection |
| `/register` | GET/POST | No | Registration with email verification; returns 404 unless `REGISTRATION_ENABLED=1` |
| `/verify/email` | GET | No | Target of the verification link in the confirmation mail |
| `/login` | GET/POST | No | Login (unverified accounts are rejected; 5 failed attempts per 15 minutes) |

**Rate limiting:** `/api/match` (20 req/min) per logged-in user, sliding window. `/register` POSTs (5/hour) per client IP.

## Accounts and deployment

- **First user:** self-registration is off by default. Create a (verified) user with
  `make sf c="app:user:create you@example.com"` (asks for the password; at least 12 characters). Use
  `make sf c="app:user:verify you@example.com"` to verify an existing account manually.
- **Registration:** set `REGISTRATION_ENABLED=1` to enable `/register`. This needs a real `MAILER_DSN`, otherwise the
  verification mails are dropped and new users cannot log in. The dev stack delivers mail to mailpit.
- **Reverse proxy:** set `CADDY_TRUSTED_PROXIES` (space-separated CIDRs of the proxies in front of Caddy). Without it all
  clients behind a proxy share one IP for the login and registration limits.
- **Production compose:** `docker compose -f compose.yaml -f compose.prod.yaml up -d` requires `APP_SECRET`,
  `VOYAGE_API_KEY`, `POSTGRES_USER/PASSWORD/DB`, `MONGODB_USERNAME/PASSWORD/DB` and aborts if one is missing. Docker
  Compose reads them from the shell or `--env-file`, not from `.env.local`. Database passwords end up in URLs
  and must be URL-safe (or percent-encoded).
- **Development stack:** `make start` runs the dev image with the Symfony profiler and debug mode enabled. Do not make
  it reachable from untrusted networks.
- **Bind addresses and ports:** in dev the app ports are published on `127.0.0.1` only (`APP_BIND_ADDRESS`, default
  `127.0.0.1`); set `APP_BIND_ADDRESS=0.0.0.0` in `.env.local` for LAN access on a trusted network. Postgres, MongoDB,
  Selenium and mailpit follow `DEV_BIND_ADDRESS` (default `127.0.0.1`). `compose.prod.yaml` publishes the app on all
  interfaces. Every published port is configurable: `HTTP_PORT`, `HTTPS_PORT`, `HTTP3_PORT`, `POSTGRES_PORT`,
  `MONGODB_PORT`, `SELENIUM_PORT`. To run a second clone next to a running stack, give it its own
  `COMPOSE_PROJECT_NAME` and different ports.

## Architecture

### Domain structure

```
src/
├── Controller/                  # HTTP layer — thin controllers delegating to services
├── TcgCardMatching/             # Card recognition domain
│   ├── CardMatcherInterface     # Port: vector-search matching
│   ├── Query/                   # MatchQuery + MatchQueryHandler (CQRS query side)
│   ├── Document/                # MongoDB result documents (MatchCandidate, MatchQueryResult)
│   ├── Exception/               # Domain exceptions (VectorizationFailedException, etc.)
│   └── ValueObject/             # RequestedObject (embeddable query)
├── Import/
│   ├── TcgCard/                 # Weiss Schwarz JSON loader + console commands
│   │   └── Loader/
│   │       └── CardLoaderInterface  # Strategy interface for card loaders
│   └── Exception/               # Import-specific exceptions
├── Shared/TcgCard/              # Cross-domain shared kernel
│   ├── Entity/                  # Postgres: TcgCard, TcgSet, TcgGame
│   ├── Document/                # MongoDB: TcgCard (with embeddingVector)
│   └── Repository/              # TcgCardRepositoryInterface + implementations
└── User/                        # User entity, registration, email verification
```

### Dual-database design

Every card exists in two stores linked by `findId` (`cardNumber + ' ' + rarity`):

- **PostgreSQL** — relational data: name, card number, rarity, set/game relations, source JSON, image URL
- **MongoDB** — vector store: summary text, image URLs, 1024-dimensional embedding vector for Atlas Vector Search

### AI integration

The Symfony AI bundle (`symfony/ai-bundle`) provides the integration layer. The Voyage AI platform uses a scoped HTTP client with automatic retry (3 retries, exponential backoff, 30s timeout):

| Platform | Service | HTTP Client | Purpose |
|---|---|---|---|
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

- [`docs/scanner.md`](docs/scanner.md) — XState state machine, background learning, motion detection, pinch-to-zoom, frame capture, and and thresholds of the vector scanner
- [`docs/camera.md`](docs/camera.md) — Camera calibration parameters (BG_LEARN_DURATION, BG_LEARN_ALPHA)
- [`CLAUDE.md`](CLAUDE.md) — Instructions for Claude Code AI assistant
