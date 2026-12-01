# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

TCG Scanner is a Symfony 8.2 app on FrankenPHP that identifies trading cards from a camera image (Voyage AI embeddings
plus MongoDB Atlas vector search) and manages a personal collection. Cards live in PostgreSQL (Doctrine ORM) and, for
similarity search, in MongoDB (Doctrine ODM). Docker is the only host dependency; everything runs through `make`.

## Commands

```bash
make help            # List every target
make start           # Build images and frontend assets, start the stack
make up / make down  # Start / stop the containers
make sh              # Shell in the php container
make test            # PHPUnit; pass options with c="tests/path/FooTest.php"
make quality         # ECS + PHPStan + Rector dry-run + translation lint (same checks as CI)
make sf c="<cmd>"    # Run any bin/console command
make sf-migrate      # Run Doctrine migrations
make sf-mongo-indexes  # (Re)create the MongoDB indexes and the vector search index
make infection       # Mutation testing (XDEBUG_MODE=coverage)
```

## Where to look

- `CONTRIBUTING.md` — workflow, checks before a pull request
- `docs/architecture.md` — data model, import pipeline, matching, security model, tests and CI
- `docs/scanner.md` — the match page (state machine and constants)
- `src/Demo/`, `demo/` — demo mode (`make demo`, `APP_ENV=demo`): own databases, simulated recognition of the bundled
  sample cards, no outbound calls; `bin/demo-smoke.sh` checks a running demo
- `.claude/coding-php.md` — PHP coding guidelines
- `.claude/testing.md` — testing, PHPStan, CI pipeline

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
