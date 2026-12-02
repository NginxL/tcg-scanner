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

- Config: `infection.json5`; run: `make infection` (Xdebug coverage first, then the mutants with 4 threads; about a
  minute on the current code, 22 minutes with path coverage, which is why it is off)
- Runs the `Project Test Suite` only (no E2E), in the default order (`ApiMatchControllerTest` relies on it), without
  path coverage (it makes the initial run several times slower).
- Thresholds: MSI and covered MSI are set a few points below the last measured values (see `infection.json5`); raise
  them when the numbers rise, never lower them to make a run pass.
- Excludes: Entity, Document, Kernel, Controller, Console (their behaviour is covered by functional tests)
- Nightly in CI: `.github/workflows/mutation.yaml` (cron plus manual start, not on forks).

## MongoDB search index in tests

Dropping the collection `tcg_cards` while its vector search index is still being built leaves the local search engine
stuck (the index stays `DOES_NOT_EXIST` and `waitForSearchIndexes()` times out for every later test). Tests that call
`createSearchIndexes()` (the import service does) must `waitForSearchIndexes()` before they hand the collection over,
and must not drop it in between. Test data goes in with fixed prefixes (`TS1/...`) and is removed with `deleteMany`.

## OCR tests

`tests/Integration/TcgCardMatching/Rerank/OcrCardNumberRerankerWithTesseractTest.php` runs the real `tesseract` of the
php image (installed in the base stage of the `Dockerfile`) on photos drawn by `tests/Support/CardNumberPhoto.php` (GD
with FreeType and the DejaVu fonts that come with tesseract-ocr; no card artwork). The unit tests of
`OcrCardNumberReranker` use a shell script as a stand-in for the program, so they need no OCR. A host without the php
image cannot run the integration test: start it through `make test`.

## CI Pipeline

Four jobs (`.github/workflows/ci.yaml`):

- **Tests & Static Analysis** runs against the Docker stack and reports all failures together: `composer validate`,
  `composer audit`, PHPStan, ECS, Rector dry-run, Twig/YAML/translation/container lint, schema validation, PHPUnit (unit,
  integration, functional) and the E2E browser tests. The stack is started with `--profile e2e`, which adds the Selenium
  browser (`make test` does the same locally).
- **Release gate (static)**: `bin/release-check.sh static` (dependency audits, tracked-file deny list, forbidden
  strings, gitleaks over the full history, actionlint and zizmor).
- **Production image smoke test**: `bin/release-check.sh prod` builds the production image, starts the production
  stack with dummy secrets and probes it.
- **Demo from a fresh clone**: `make demo` with an empty API key, then `bin/demo-smoke.sh`.

Infection runs nightly in `.github/workflows/mutation.yaml` and locally with `make infection`.

After rebuilding the frontend (`make assets`) clear the test cache and restart `php` (`APP_ENV=test php bin/console
cache:clear --env=test`, `docker compose restart php`): the page lists the old bundle file names until then and the
E2E tests wait for a status that never comes.

Browser tests collect the browser console (`goog:loggingPrefs`) and fail on a Content-Security-Policy violation
("Refused to ..."); the Twig worker keeps compiled templates, so restart the `php` container after editing a template
when you run the E2E suite against a running stack.

Locally: `make quality` (ECS, PHPStan, Rector dry-run, translation lint) and `make test`.
