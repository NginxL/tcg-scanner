# Changelog

All notable changes to this project are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Installable app (PWA): web app manifest, icons and a service worker that keeps the app shell and static files only
  (never pages, `/api/*`, POSTs or camera photos); without a connection a short offline page is shown. README section
  "Install on a phone" (HTTPS, trusting Caddy's internal CA on Android). Caddy sends `sw.js` with `Cache-Control:
  no-cache` and, for `sw.js` and `offline.html` only, a slightly wider Content-Security-Policy.
- Second opinion on unclear matches from a vision LLM (`LlmReranker`, `MATCH_RERANKER=llm`): the photo and the
  candidates go to the first model of `MATCH_LLM_MODELS` (`openrouter:<model>` or `gemini:<model>`, free models by
  default); when it is rate limited (429, then skipped for `LLM_COOLDOWN` seconds), down, too slow or answers
  nonsense, the next one is asked. Only a findId of the candidates is accepted. Off without `OPENROUTER_API_KEY` /
  `GEMINI_API_KEY`; capped at `LLM_DAILY_LIMIT` photos a day; the photo goes to the provider, see the privacy note in
  the README. New dependencies: `symfony/ai-open-router-platform`, `symfony/ai-gemini-platform` (MIT).
- Second opinion on unclear matches: when the vector search alone cannot save the best candidate, `MATCH_RERANKER=ocr`
  (default `none`) reads the card number printed on the card with Tesseract and picks the candidate that carries it
  (exactly one found; none or several is undecided). The best candidate is replaced by the pick and, with
  `MATCH_RERANK_AUTO_SAVE=1` (default), saved on its own. `MATCH_RERANKER` takes a comma list (`ocr,llm`) that is asked in
  order until one is sure. `MATCH_OCR_TIMEOUT` (default 3 s) is the time for all Tesseract runs of one scan. `/api/match` adds an optional
  `secondOpinion` field (`source`, `picked`) only when a second opinion was asked; the scan page ignores it. The
  contract is `CandidateRerankerInterface`; `tesseract-ocr` (English data only, about 89 MB on disk) is part of the
  image and `symfony/process` moved to the production dependencies.
- `app:recognition:evaluate --reranker=<list>` measures the second opinion under the rule of the web (top-1 before and
  after, asked, picked, picked right or wrong, the auto-save table after it; the report rows get its source, pick and
  detail). `--embedding-cache=<dir>` (default `var/evaluation-cache`) keeps the matcher's answer per prepared photo, so a
  repeated run makes no paid call; the call count and `--max-calls` count only the photos that are not in the cache.
- The measured hit rates (78.0 % best candidate and 93.5 % among the best five on medium photos, 86.5 % and 95.5 % on
  easy ones, synthetic set, optimistic) in the README ("How well does it recognise cards?") and the full tables, the
  limits and the commands to repeat the run in [docs/recognition-evaluation.md](docs/recognition-evaluation.md).
- `app:recognition:evaluate <folder>` measures how often the scanner finds the right card. The folder holds photos and
  a `manifest.csv` (`file,find_id`); every photo is prepared like the scan page does (800 px JPEG, quality 0.92, EXIF
  orientation applied), embedded (one paid Voyage call per photo) and matched by the same matcher as `/api/match`, with
  the candidates kept before the `MATCH_MIN_SCORE` cut (it asks the vector search for ten candidates, independent of
  `MATCH_MAX_CANDIDATES`, so `--top` up to 10 works). The command prints top-1 and top-K hit rates (`--top`), the score of the
  right card and of the best wrong card (quartiles), the margin between the best and the second candidate for hits and
  misses, and what an auto-save score from 0.80 to 0.98 would have done (auto-saved, right, wrong, offered to
  pick, no match). `--report=FILE.csv|.json` writes one row per photo (it holds card keys and stays on your disk),
  `--limit`, `--dry-run`. The manifest is validated before any call (missing file, unknown card, card without
  embedding, duplicate row). The cost guard prints the number of paid calls, refuses more than `--max-calls` (300),
  asks for confirmation unless `--no-interaction`, and reports the calls it made; these calls are not counted against
  `VOYAGE_DAILY_LIMIT`. An empty vector index or a search index that is not ready is reported before any call.
- `app:recognition:make-sample-set [<folder>]` draws a synthetic photo set from the card pictures of random cards that
  have an embedding (`--count`, `--variants`, `--difficulty=easy|medium|hard`, `--seed`, `--game`): the card smaller on a
  plain, gradient or noisy background, rotated, tilted, with brightness, contrast and colour shift, blur, a glare spot
  and JPEG compression. Downloads are https only, refuse private network addresses and have size and time limits.
  The set is optimistic (the photographed pictures are the embedded ones); real photos are the reference.
- `make eval-recognition dir=<folder>` and `make sample-set`, and [docs/recognition-evaluation.md](docs/recognition-evaluation.md)
  (how to take photos, the manifest, how to read the numbers, privacy of the report).
- The scan page saves a match on its own only when it is clear: the answer of `POST /api/match` has a new field
  `autoSave`, true when the best score is at least `MATCH_AUTO_SAVE_SCORE` (default 0.90) and leads the second best by
  at least `MATCH_AUTO_SAVE_MARGIN` (default 0.025; a single candidate has no runner-up). The decision is made in PHP
  (`MatchPolicy`); the scan page only follows it. Otherwise it shows the candidates, a single one as the question
  "Is this your card?", with a "Try again" button that waits for the card to leave the frame. The defaults are
  placeholders until they are calibrated with real scans.
- `MATCH_MIN_SCORE` (0.85), `MATCH_MAX_CANDIDATES` (5) and the two auto-save variables are configuration instead of
  constants, documented in `.env` and `README.md`, validated (scores 0 to 1, candidates 1 to 20) with an error that
  names the variable. `bin/console app:match:settings` shows the effective values; the container entrypoint runs it, so
  a wrong value stops the start. `compose.prod.yaml` passes them on.
- Demo mode: the sample cards now give realistic candidate lists. Tidal Warden and Velvet Tide are each other's
  runner-up (1.0 and 0.90, saved on its own, "Wrong card" offers the other one), Glass Comet and Quartz Sprite are
  too close to tell apart (both offered), Salt Pilgrim is scanned poorly (0.87, one candidate that asks). `cards.json`
  takes the optional keys `similarTo`, `similarity` and `scanScore` for this. `bin/demo-smoke.sh` checks the three
  cases.

### Changed

- `MATCH_RERANKER` now defaults to `ocr`: unclear scans get the card-number second opinion without setting anything
  (local, no outbound call, up to `MATCH_OCR_TIMEOUT` seconds extra on unclear scans only). `MATCH_RERANKER=none` turns it
  off; the vision LLM stays off unless named.

- `MATCH_AUTO_SAVE_MARGIN` defaults to 0.025 instead of 0.03, measured with two synthetic sets of 200 photos: no wrong
  card was saved without a question in 400 photos and about a third more photos are saved on their own. 0.02 is too
  close to the largest margin of a wrong best candidate (0.0184).
- `POST /api/match` returns at most `MATCH_MAX_CANDIDATES` (5) candidates instead of up to 10, and the vector search
  asks for that many with 20 times as many `numCandidates` (before: limit 10, 200 candidates). Behaviour change: a
  single candidate scoring 0.85 to 0.90 or a best candidate with a runner-up less than 0.025 behind is no longer saved
  or listed as before but put to the user (single: asked, several: chosen from).
- Demo, 390 px wide phone: the strip of sample cards is hidden while the result panel shows, instead of lying under it.

### Removed

- The unused `MIN_SCORE` constant of `assets/scan/config.js` (the threshold has always been applied on the server).

### Fixed

- The LLM second opinion works with free OpenRouter models that refuse image URLs (404 "No endpoints found that
  support image URLs"): the same model is asked once more with the candidates by name only and remembered for 24 hours.
  A 429 for the daily free quota (`free-models-per-day`, per OpenRouter account) cools all free OpenRouter models down
  until 00:00 UTC instead of `LLM_COOLDOWN`.
- The card number check of the OCR second opinion no longer misses cards whose rarity starts with a letter that looks
  like a digit (`SR`, `OR`, `BR`). A number that is the start of another candidate's number is only picked when
  its own rarity follows it (OCR often drops a letter of the longer number).
- The card import keeps sets of different games apart: a set with the same name and code in another game, or in
  another language of the same game, was merged into the set that was imported first, so its cards were listed under
  the wrong game in the card browser. Existing data is not changed (a card that is already in the database keeps its
  set when the game is imported again).

## [0.3.0] - 2026-12-01

Upgrading from 0.2.0: run `make start` (rebuilds the images and the frontend assets), `make vendor` and
`make sf-migrate` (one migration, see Changed). The migration keeps every collection row.

### Security

- Every response of the application carries a strict `Content-Security-Policy`: `default-src 'self'`, scripts and
  styles only from the app's own origin (no `unsafe-inline`, no `unsafe-eval`), images from the own origin, `https:`
  and `data:`, `connect-src 'self'`, `object-src 'none'`, `base-uri`, `form-action 'self'`, `frame-ancestors 'none'`.
  The only inline element that is allowed is the `<style>` of Turbo's progress bar, by a per-request nonce. Static
  files get `default-src 'none'` from Caddy. Production error pages are rendered by an own template, because
  Symfony's default error page has an inline style. See [docs/architecture.md](docs/architecture.md#accounts-and-security).

### Added

- The whole interface is available in German and English. The language follows the browser (`Accept-Language`);
  anything that is not German is shown in English. The language buttons `EN` and `DE` in the navbar choose a language
  and remember it in a cookie, which overrides the browser language. Pages, flash messages, form labels and validation
  messages, the import report of the CSV transfer, the two registration e-mails (in the language of the request that
  caused them), the error page and the texts of the scan page (status line, buttons) are translated through Symfony
  Translation (`translations/`). `<html lang>` and the `Content-Language` header follow the language, the responses
  vary by `Accept-Language` and `Cookie`. See [docs/architecture.md](docs/architecture.md#languages).
- `make lint-translations` (part of `make quality`, and a CI step) checks the translation catalogues; a unit test
  compares the German and the English keys, their parameters and their use in the code, and another one rejects
  text in a template that does not go through a translation key.
- Accessibility: the cards of the card browser are buttons (keyboard access, visible focus, the card name as
  accessible name, the name shown on focus, focus back on the tile when the dialog closes), the sign-up, login and
  resend forms connect labels, hints and errors to their fields (`aria-describedby`, `aria-invalid`) and state the
  password rule before the user fails it, flash messages are announced (`role="status"` or `role="alert"`), the
  language and menu buttons have names, and every page has a skip link to the main content.

- Quantities in the collection: scanning (or confirming) a card that is already in the collection adds a copy. The
  collection page shows the number of copies on each tile, has buttons to add a copy, remove a copy (the last copy
  removes the card) and remove the card, and the header shows the number of distinct cards and of copies. The buttons
  are POST requests with a stateless CSRF token (token id `collection`); afterwards you are back on the same page with
  the same search and filters.
- Search and filters on the collection page: text over card name and card number (case-insensitive, substring), game,
  set and rarity, combined with AND, as GET parameters (`q`, `game`, `set`, `rarity`, `page`) so the URL can be
  shared. The choices list only games, sets and rarities that occur in the collection. The list is paginated (24 cards
  per page).
- `POST /api/match/confirm` also returns the new `quantity` in `tcgCard`; nothing else in the response changed.
- CSV export and import of the collection. `GET /collection/export.csv` streams the logged-in user's collection (card
  key `find_id`, game, set, card number, name, rarity, quantity, `added_at` in UTC; RFC 4180, cells that start with
  `=`, `+`, `-`, `@`, tab or carriage return get a leading apostrophe against spreadsheet formula injection).
  `POST /collection/import` (form on the collection page, CSRF token id `collection_transfer`, 10 per minute and
  user) sets the quantity of each card in the file, creates missing entries, leaves other cards alone and changes
  nothing when the same file is imported again. Bad rows are skipped and reported by row number; a file over 2 MB, with
  more than 20,000 rows or that is not UTF-8 CSV is refused with a message and writes nothing. See
  [docs/collection-csv.md](docs/collection-csv.md).
- Tests for the import pipeline (`JsonFileReader`, `TcgCardImportService`, the Weiss Schwarz loader and the
  `app:load-tcg-cards` and `app:mongo:ensure-indexes` commands, end to end against PostgreSQL and MongoDB with small
  invented files), for `src/User` (repository, e-mail type, forms, verification links) and for the shared card
  repositories, Doctrine types and value objects, the browse, home and match controllers and the sign-up path
  (register, signed link, tampered or expired link).
- A nightly GitHub Actions workflow (`.github/workflows/mutation.yaml`) runs Infection with the thresholds from
  `infection.json5`.
- Undo and correction on the scan page: after a card was saved, an "Undo" button takes the copy back. It stays
  available while the page shows `REMOVE CARD`, because that is when a wrong match is noticed. When the match had
  several candidates, "Wrong card" takes the copy back and offers the other candidates of the same match: two taps
  correct a wrong match, and no second recognition request is made. The demo offers the same buttons. The button
  calls the new `POST /api/collection/decrease` (JSON `{"findId": "..."}`, answer `{"tcgCard": {"name", "findId",
  "quantity"}, "removed": bool}`), protected like `/api/match/confirm` (token id `api_match` in the `X-CSRF-Token`
  header, 403 and 404 as JSON). New states `undoing` and `undone` in the state machine (see docs/scanner.md).
- Card page `GET /card/{id}`: image, name, number, rarity, the games and sets the card is listed in and, for the
  logged-in user, the number of copies with the buttons to remove and add a copy and to remove the card. It is linked
  from the collection tiles and from the card dialog of the card browser. Unknown or non-numeric ids give a 404.
- The collection buttons announce what they did in a message ("Added a copy of ... You now own 3."), and "Remove"
  asks for a confirmation first (Stimulus controller `confirm`; without JavaScript the form is simply submitted).
  The buttons on the card page return to the card page.

### Changed

- The collection is an entity (`CollectionEntry`) instead of a many-to-many link. Migration
  `Version20261202090000` keeps the table `user_tcg_card` and all its rows, adds `quantity` (existing rows get 1) and
  `added_at` (UTC, the time of the migration for existing rows) and a check `quantity >= 1`, and drops the unique index
  `uniq_user_tcg_card` where it exists (a duplicate of the primary key left by a migration that no longer exists, so
  `doctrine:schema:validate` is in sync again). Rolling the migration back loses the quantities and the times.
- Quantity changes are single SQL statements (upsert and `UPDATE ... RETURNING`), so two scans of the same card at the
  same moment cannot lose a copy.
- After a card was saved, or was not recognised ("NO MATCH"), the scan page waits until the card has left the frame
  before it scans again (status `REMOVE CARD`). Before, a card that stayed in view was sent again every few seconds:
  a paid recognition call each time and, once the card was saved, another copy. Without a camera (demo) tapping a sample
  card still works repeatedly.
- The scan page has no inline script or style any more: the code is a Stimulus controller and plain ES modules in
  `assets/scan/` (state machine, camera, card detection, API calls), the styles are `assets/styles/scan.css`, and
  XState is imported as a module instead of `window.XState`. Webpack entry `match` is now `scan`. Behaviour, labels
  and timings are unchanged; the values the template injected (URLs, CSRF token, demo flag) are `data-scan-*-value`
  attributes of `<body>`. Inline `style` and `on*` attributes of the other templates are classes and Stimulus actions.
- `make infection` works again: Infection is updated to 0.35 (0.32 cannot start with Symfony Console 8.2), runs the
  `Project Test Suite` in the default order and without path coverage, and `minMsi`/`minCoveredMsi` are set to
  measured values. The test stubs are no longer named in `#[UsesClass]` (that made PHPUnit warn under coverage).

### Fixed

- The card browser and Turbo work again. Since 0.2.0 the script `app.js` stopped with `require is not defined`
  (`require.context` in `assets/stimulus_bootstrap.js` is not available in an ES module build), so no Stimulus
  controller started: clicking a game or a set in the card browser did nothing. The scan page was not affected.
- `/browse/game/{id}/sets` and `/browse/set/{id}/cards` answer 404 for an id that is not a number (or is too
  long to be one) instead of 500.

## [0.2.0] - 2026-12-01

Upgrading from 0.1.0: run `make start` (rebuilds the images and the frontend assets), `make vendor`, `make sf-migrate`
(two migrations) and `make sf-mongo-indexes` (the recreated `mongodb` container starts without its search index).
Scripts that call `POST /api/match` directly must send the CSRF header (see Security).

### Security

- `POST /api/match` and `POST /api/match/confirm` now require a stateless CSRF token (Symfony's
  `SameOriginCsrfTokenManager`, token id `api_match`), sent by the scan page in the `X-CSRF-Token` header, and a
  same-origin request. A missing or invalid token is answered with 403 and `{"error": "Invalid CSRF token"}`. Before,
  only `SameSite=Lax` protected these endpoints. Scripts that call the API directly must send the header and an
  `Origin` of the app (see `bin/demo-smoke.sh`).
- Logging out needs a POST with a CSRF token; `GET /logout` no longer ends the session (the menu entries are small
  forms now).
- Registering with an address that already has an account no longer reveals that: the visible answer is the same as
  for a new registration, no second account is created, and the existing account gets a short notice mail.
- Production sends `Strict-Transport-Security: max-age=31536000` (no `includeSubDomains`, no `preload`); dev, demo and
  test stacks do not.

### Changed

- A scan no longer writes a `MatchQueryResult` document to MongoDB; nothing ever read it back. The collection
  `MatchQueryResult` is not used any more and can be dropped by hand.
- E-mail addresses are trimmed and stored lower-cased, and login ignores the case. A migration lower-cases existing
  addresses, except rows whose lower-cased address would collide with another row (they keep their spelling and have
  to be merged by hand). The migration cannot be reverted.
- The registration form rejects an empty e-mail address instead of failing later.
- The production image no longer contains Composer, git, `pg_dump`/`psql`, `mongodump`/`mongorestore` or the
  `imagick` extension. They stay in the dev image (the backup targets of the `Makefile` run there); vendors are
  installed in a separate build stage. `bin/release-check.sh prod` asserts that the tools are absent.
- Selenium (the E2E browser) is in the Compose profile `e2e`: `make up` and `make start` no longer pull or start it.
  `make test` starts it itself; CI and `make down` use the profile too.
- Frontend build: `@symfony/webpack-encore` 7, Babel 8, webpack-cli 7 and webpack 5.113 (`bun audit` reports no
  vulnerabilities and the `overrides` pins are gone). `webpack.config.js` is an ES module now; Babel 8 has no
  `core-js` polyfill injection, so `core-js` and `regenerator-runtime` were dropped.
- The MongoDB Atlas Local image moves from 8.2.6 to 8.3.17 (still pinned by tag and digest) and Renovate may update it
  again; the block that held it back is removed.
  Existing data volumes upgrade in place (documents and the feature compatibility version are kept; back up with
  `make export-mongo` first; a downgrade needs a fresh volume). The search index itself lives in the container, not in
  the volume, so recreating the `mongodb` container drops it: run `make sf-mongo-indexes` (or restart the `php`
  container) afterwards; the index is rebuilt from the stored documents.

### Added

- Community files: issue forms, a pull request template and a code of conduct (Contributor Covenant 2.1).
- `POST /verify/resend` (form at `/verify/resend`, linked from the login page while registration is enabled) sends a new
  confirmation mail. It is limited to 5 requests per hour per client IP, and the answer is the same whether the
  address has an account, is verified or unknown.
- Daily cap on paid recognition calls: `VOYAGE_DAILY_LIMIT` (default 2000 scans per day for the whole instance, `0`
  disables it). When it is used up, `POST /api/match` answers 503 with `Retry-After` and the scan page shows
  `DAILY LIMIT REACHED`. The count is stored in PostgreSQL (new table `cache_items`, run `make sf-migrate`). The demo
  mode and the `ai:store:vectorize` import are not counted.

### Removed

- Unused Composer packages and their configuration: `symfony/notifier`, `symfony/doctrine-messenger` (and with it
  `symfony/messenger`; mails are sent synchronously as before), `symfony/web-link`, `symfony/expression-language`,
  `symfony/intl`, `symfony/process` (still installed for the dev tools), `twig/extra-bundle` and
  `tales-from-a-dev/twig-tailwind-extra`.

## [0.1.0] - 2026-12-01

First public release.

### Added

- Card matching by image: a photo is embedded with Voyage `voyage-multimodal-3.5` and matched against the card
  database with MongoDB Atlas Vector Search.
- Camera scan page with automatic capture, a candidate list for uncertain matches, and automatic add to the
  collection for confident matches.
- Card browser (games, sets, cards) and a personal collection.
- Import pipeline for Weiss Schwarz card data (JSON) and a command that generates the embeddings.
- Accounts with email verification. Self-registration is off by default; `app:user:create` and `app:user:verify`
  manage users from the command line.
- Demo mode (`make demo`): try the app without an API key or card data. It uses its own databases, twelve invented
  sample cards and a simulated recognition, and makes no outbound calls.
- Docker setup with FrankenPHP, PostgreSQL and MongoDB: development stack, production image and CI.

### Security and deployment

- Symfony now trusts the reverse proxies listed in `CADDY_TRUSTED_PROXIES` (via `SYMFONY_TRUSTED_PROXIES`, derived by the
  entrypoint), so the login throttling and the registration limiter see the real client IP behind a proxy.
- `tls internal` moved from the Caddyfile to the dev, demo and test stacks. Production uses Caddy's automatic HTTPS for
  `SERVER_NAME` (or `SERVER_NAME=:80` behind a TLS-terminating proxy).
- The production container runs as an unprivileged user. Caddy volumes created by an older root-run container must be
  chowned (or recreated) once.
- `compose.prod.yaml` takes the publish address from `PROD_BIND_ADDRESS` (default all interfaces); the release gate
  binds to 127.0.0.1.
- GitHub Actions are pinned to commit SHAs; the release gate runs actionlint and zizmor; the Postgres image is pinned
  by digest.
- The Weiss Schwarz importer no longer stores the publisher's logo URL, and the game library never loads a remote logo.
- The dev stack really runs in debug mode now (empty `APP_DEBUG` removed); `DEFAULT_URI` comes from `APP_DEFAULT_URI`;
  Doctrine uses `serverVersion=16` everywhere.

### Changed

- The scan page shows `SERVICE ERROR`, `TOO MANY REQUESTS` and `NO MATCH` instead of silently resetting; a failing
  Voyage or MongoDB call answers HTTP 502. An expired session leads to the login page.
- The scan page has a menu with links to the collection, the card browser and log out.
- `make test` creates and migrates the test database first.
- `ai:store:vectorize` takes `--chunk-size` (default 50) and continues after a failing chunk.
- The collection page lost its search form, which never filtered anything; the login form lost "Remember me", which
  had no effect.
- README: credits and third-party notices, phone access, mail in the dev stack, and a start order that makes the
  Voyage key visible to the app.
