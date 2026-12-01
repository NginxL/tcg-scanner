# Testing & Code Quality

## PHPStan — Level max + 10 Extensions

Configuration in `phpstan.neon`. Extensions:

| Extension | What it checks |
|---|---|
| `phpstan-strict-rules` | `===`, no `empty()`, strict `in_array()` |
| `phpstan-deprecation-rules` | Deprecated code (PHP, Symfony, Doctrine) |
| `shipmonk/phpstan-rules` | ~40 rules: enum safety, forgotten exceptions, custom bans |
| `voku/phpstan-rules` | Operator type compatibility, assignment-in-condition |
| `tomasvotruba/cognitive-complexity` | function: 8, class: 50 |
| `tomasvotruba/type-coverage` | return: 100, param: 100, property: 100, constant: 100, declare: 100 |
| `phpat/phpat` | Architecture tests (layer dependencies, naming) |
| `phpstan-symfony` | Container-aware, route parameters |
| `phpstan-doctrine` | Entity mapping, repository return types |
| `phpstan-phpunit` | Mock type inference, assertion types |

Bleeding Edge flags active: `checkUninitializedProperties`, `checkImplicitMixed`,
`checkBenevolentUnionTypes`, `reportPossiblyNonexistentGeneralArrayOffset`

## PHPUnit 12/13

- Run: `make test c='--testsuite="Project Test Suite"'` (creates and migrates the test database first)
- Container name is `php` (not `frankenphp`)
- `#[CoversClass(...)]` on unit, integration and functional test classes (the E2E browser test has none)
- `createStub()` instead of `createMock()` where invocation verification is not needed
- Data Providers for edge cases

## FrankenPHP = ZTS PHP

PCOV doesn't work on ZTS builds — use `XDEBUG_MODE=coverage` for code coverage.

## ECS (Easy Coding Standard)

- PSR-12 + common + strict + cleanCode sets
- Config: `ecs.php`
- Run: `docker compose exec php vendor/bin/ecs check`
- Fix: `docker compose exec php vendor/bin/ecs check --fix`

## Rector

- PHP 8.4 + Symfony + Doctrine + PHPUnit sets
- Config: `rector.php`
- Dry run: `docker compose exec php vendor/bin/rector --dry-run`
- Apply: `docker compose exec php vendor/bin/rector`

## Infection (Mutation Testing)

- Config: `infection.json5`
- Run: `docker compose exec php vendor/bin/infection`
- `infection.json5` asks for MSI >= 80 % and covered MSI >= 80 %. Infection is not part of CI, so nothing guarantees
  that the current tree reaches it.
- Excludes: Entity, Document, Kernel, Controller, Console

## CI Pipeline

Four jobs (`.github/workflows/ci.yaml`):

- **Tests & Static Analysis** runs against the Docker stack and reports all failures together: `composer validate`,
  `composer audit`, PHPStan, ECS, Rector dry-run, Twig/YAML/container lint, schema validation, PHPUnit (unit,
  integration, functional) and the E2E browser tests. The stack is started with `--profile e2e`, which adds the Selenium
  browser (`make test` does the same locally).
- **Release gate (static)**: `bin/release-check.sh static` (dependency audits, tracked-file deny list, forbidden
  strings, gitleaks over the full history, actionlint and zizmor).
- **Production image smoke test**: `bin/release-check.sh prod` builds the production image, starts the production
  stack with dummy secrets and probes it.
- **Demo from a fresh clone**: `make demo` with an empty API key, then `bin/demo-smoke.sh`.

Infection is run locally with `make infection`.

After rebuilding the frontend (`make assets`) clear the test cache and restart `php` (`APP_ENV=test php bin/console
cache:clear --env=test`, `docker compose restart php`): the page lists the old bundle file names until then and the
E2E tests wait for a status that never comes.

Browser tests collect the browser console (`goog:loggingPrefs`) and fail on a Content-Security-Policy violation
("Refused to ..."); the Twig worker keeps compiled templates, so restart the `php` container after editing a template
when you run the E2E suite against a running stack.

Locally: `make quality` (ECS, PHPStan, Rector dry-run) and `make test`.
