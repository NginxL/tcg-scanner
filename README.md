# TCG Scanner

Point a phone camera at a trading card: the app finds the card by vector search over card images and adds it to your
collection.

[![CI][ci-badge]][ci]
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777bb4.svg)
![Symfony 8.2](https://img.shields.io/badge/Symfony-8.2-000000.svg)

<p align="center">
  <img src="docs/assets/demo.gif" width="300"
       alt="Demo on a phone: tap a sample card on the scan page, the card is found and saved with an Undo button, then the collection shows it with quantity 2">
</p>
<p align="center">
  <img src="docs/assets/screenshot-scan.png" width="200" alt="Scan page in the demo right after a card was found: status SAVED, the Undo button and the sample card strip">
  <img src="docs/assets/screenshot-collection.png" width="200" alt="Collection page below the CSV export and the filters: card tiles with quantities, one with two copies, and +1, -1 and Remove buttons">
  <img src="docs/assets/screenshot-browse.png" width="200" alt="Card browser showing the set Ember Reach with its twelve sample cards">
  <img src="docs/assets/screenshot-card.png" width="200" alt="Card page of a sample card with its details and the number of copies owned, with buttons to change the quantity">
</p>

Recorded in demo mode with invented sample cards; recognition is simulated there.

[ci]: https://github.com/tony-stark-eth/tcg-scanner/actions/workflows/ci.yaml
[ci-badge]: https://github.com/tony-stark-eth/tcg-scanner/actions/workflows/ci.yaml/badge.svg

## Try it without an API key

Docker with Compose and `make` are all you need. No API key, no card data.

```bash
git clone https://github.com/tony-stark-eth/tcg-scanner.git
cd tcg-scanner
make demo
```

`make demo` builds the images and the frontend assets, starts the stack in the `demo` environment, loads the sample
cards and prints the URL. By default that is <https://localhost> (accept the self-signed certificate). Log in with:

```
demo@example.com / demo-password-2026
```

Card recognition in demo mode is simulated. The twelve sample cards of the invented game "Orrery Tactics" are
bundled with the repository, and only those are recognised. On the scan page, tap a sample card to "scan" it; the
card then shows up in your collection. The menu in the top right corner of the scan page leads to the collection
(`/collection`) and the card browser (`/browse`). The demo makes no
outbound calls and needs no Voyage key. It uses its own Postgres and MongoDB databases. `make up` brings the normal
environment back; `make demo-smoke` checks a running demo.

The demo has a published password and simulated data. It is meant for localhost only: do not expose it to a network.

The first run builds the images and takes several minutes. If a port is taken, choose others, for example:

```bash
HTTP_PORT=8080 HTTPS_PORT=8443 HTTP3_PORT=8443 POSTGRES_PORT=15432 MONGODB_PORT=27117 make demo
```

To keep such ports for later `make` calls, put the variables into `.env.local` instead. On Linux the containers
create `vendor/`, `var/` and `node_modules/` as root, so deleting the clone later needs `sudo`.

## Run it with real data

Prerequisites: Docker with Compose and `make`. Nothing else is needed on the host.

```bash
make .env.local   # creates .env.local (never committed) with a random APP_SECRET
```

Put your own secrets into that file; `.env` only holds defaults:

```
VOYAGE_API_KEY=...        # needed to create embeddings and to match; see https://www.voyageai.com
```

Then build the images and the frontend assets and start the stack:

```bash
make start
```

The dev stack is then reachable at <https://localhost> (HTTPS is needed for the camera). Migrations and the MongoDB
indexes, including the vector search index, are applied when the `php` container starts. If you change `.env.local`
while the stack is running, restart it with `make down && make up`: the running app does not pick up a new key by
itself, and scans would fail without a visible reason.

**Create a user.** Self-registration is off by default.

```bash
make sf c="app:user:create you@example.com"   # asks for a password, at least 12 characters
make sf c="app:user:verify you@example.com"   # only for accounts that exist but are not verified yet
```

Set `REGISTRATION_ENABLED=1` to open `/register`. The verification mail needs a mail transport. The dev stack sends
all mail to mailpit and ignores `MAILER_DSN`; `docker compose port mailer 8025` prints the address of its web UI.
The production compose file takes `MAILER_DSN` and `MAILER_FROM` from the environment.

**Import cards.** Card data is not part of this repository and you have to bring your own. Only the Weiss Schwarz
loader exists. The directory names below are those of the community databases
[CCondeluci/WeissSchwarz-ENG-DB](https://github.com/CCondeluci/WeissSchwarz-ENG-DB) and
[CCondeluci/WeissSchwarz-JP-DB](https://github.com/CCondeluci/WeissSchwarz-JP-DB). Those repositories declare no
licence: check their terms and the publisher's rights before you use the data. Put the JSON files (one per set) under
`files/WeissSchwarz-JP-DB/` or `files/WeissSchwarz-ENG-DB/`, then:

```bash
make sf-import-ws-jp     # app:load-tcg-cards --root files/WeissSchwarz-JP-DB --language=jp
make sf-import-ws-en     # app:load-tcg-cards --root files/WeissSchwarz-ENG-DB --language=en
```

Each file is a JSON array with one object per card. The loader (`TcgCardWeissSchwarzLoader`) needs the keys `code`,
`rarity`, `name`, `image` (absolute URL), `set` and `expansion`. It also stores the whole object as JSON next to the
card, so every other field of your file (card texts, for example) ends up in your database too:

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

**Create the embeddings.** This calls Voyage AI for every card without a vector and uses your Voyage credits:

```bash
make sf c="ai:store:vectorize --regex='.*'"   # all cards; a narrower regex on the findId limits the batch
```

Cards are sent in chunks of 50 per request (`--chunk-size=N` changes that). If a chunk fails, the command reports it,
continues with the next one and exits non-zero. It can be re-run: it only touches cards without a vector.

**Match.** Open `/match`, allow camera access and hold a card in front of the camera.

**Measure.** How often does the scanner find the right card? `make sample-set` draws synthetic phone photos of
your cards for a first (optimistic) number, `make eval-recognition dir=<folder>` turns a folder of photos plus a
`manifest.csv` into hit rates, scores and a threshold table. It makes one paid Voyage call per photo, asks before it
starts and says how many calls it made. See [docs/recognition-evaluation.md](docs/recognition-evaluation.md).

**Use it from a phone.** The dev stack listens on `127.0.0.1` only. To reach it from a phone on a network you trust,
put `APP_BIND_ADDRESS=0.0.0.0` into `.env.local` and run `make down && make up`. Caddy answers for `localhost` and for
names ending in `.local`, so if your computer is reachable as `my-computer.local` (mDNS: Bonjour, Avahi), open
`https://my-computer.local` on the phone and accept the certificate warning (the certificate comes from Caddy's
internal CA). For any other host name, add it to `SERVER_NAME` in `.env.local`:

```
SERVER_NAME="localhost, my-computer"
```

A bare IP address does not work: Caddy has no certificate for it. The camera only works over HTTPS. Remember that this
is the dev stack with debug tools.

## Install on a phone

The scanner is an installable app (PWA): on Android, Chrome offers "Install app" / "Add to Home screen" and the scanner
then opens full screen from the home screen. The camera and the installation both need HTTPS with a certificate that
the phone trusts (a click-through on the certificate warning is enough for the camera, but Chrome does not register
the service worker, and so does not offer the installation, on a page with a certificate error). Two ways:

- **A real certificate.** The production stack (`compose.prod.yaml`) gets one from Let's Encrypt for your `SERVER_NAME`
  domain, nothing more to do.
- **Caddy's internal CA (dev stack, `tls internal`).** Copy the root certificate out of the container and install it on
  the phone:

  ```bash
  docker compose cp php:/data/caddy/pki/authorities/local/root.crt ./caddy-root.crt
  ```

  Move `caddy-root.crt` to the phone (cable, a file share; it is the *public* certificate, never copy `root.key`). On
  Android: Settings > Security & privacy > More security settings > Encryption & credentials > Install a certificate >
  CA certificate, pick the file. Then open `https://my-computer.local` (see above) in Chrome and use the menu >
  Install app. The location of `root.crt` and the need to install it on other devices are from the
  [Caddy documentation](https://caddyserver.com/docs/running); the Android menu names are from memory and differ by
  device and Android version (unverified here, no phone was available).

The app keeps only its shell (the offline page, the icons, the scripts and styles). Recognition always needs the
server: without a connection the app shows a short "No connection" page instead of the camera. Pages, `/api/*`,
camera photos and your collection are never stored on the phone by the app.

## Configuration

Compose reads `.env` and, through the Makefile, `.env.local`. Real environment variables win over both.

| Variable | Default | Meaning |
|---|---|---|
| `VOYAGE_API_KEY` | empty | Voyage AI key; required for matching and vectorizing outside the demo |
| `VOYAGE_DAILY_LIMIT` | `2000` | Paid recognition calls (scans) per day for the whole instance; `0` turns the cap off, see [Costs](#data-and-privacy) |
| `MATCH_MIN_SCORE` | `0.85` | Candidates are shown only above this score (0 to 1) |
| `MATCH_MAX_CANDIDATES` | `5` | Candidates shown at most, best first (1 to 20) |
| `MATCH_AUTO_SAVE_SCORE` / `MATCH_AUTO_SAVE_MARGIN` | `0.90` / `0.025` | A scan is saved without asking only when the best score is at least the first and leads the runner-up by at least the second; otherwise the page asks. The margin is measured with a synthetic photo set, the score is a placeholder until calibrated with your own scans, see [docs/recognition-evaluation.md](docs/recognition-evaluation.md#results-so-far) |
| `OPENROUTER_API_KEY` / `GEMINI_API_KEY` | empty | Keys for the optional second opinion from a vision LLM (`MATCH_RERANKER=llm`); a model of a platform without a key is never asked, see [Data and privacy](#data-and-privacy) |
| `MATCH_LLM_MODELS` | two free OpenRouter vision models | Comma-separated `<platform>:<model>` entries (`openrouter` or `gemini`), asked in this order; the next one is asked when a model is rate limited, down, too slow or answers nonsense. Free tiers have small daily limits. Gemini is left out of the default because a Gemini key is billed when its Google project has billing on |
| `LLM_DAILY_LIMIT` / `LLM_TIMEOUT` / `LLM_COOLDOWN` | `200` / `8` / `600` | Photos sent to an LLM per day for the whole instance (`0` = no cap); seconds one request may take (no further model is tried after that); seconds a model that answered 429 is skipped |
| `MATCH_RERANKER` | `ocr` | Second opinion on a scan the vector search alone cannot save: `ocr` reads the card number printed on the card (Tesseract, in the image) and picks the candidate that carries it, `llm` asks a vision LLM (`MATCH_LLM_MODELS`), `ocr,llm` asks in this order until one is sure. `none` turns it off. Asked only for unclear scans (up to `MATCH_OCR_TIMEOUT` seconds extra); a name this version does not provide stops the start. See [docs/architecture.md](docs/architecture.md#second-opinion) |
| `MATCH_RERANK_AUTO_SAVE` | `1` | `1`: a candidate the second opinion picked is saved without asking; `0`: it only moves to the top of the list |
| `MATCH_OCR_TIMEOUT` | `3` | Seconds all Tesseract runs of one scan may take together (above 0, at most 30) |
| `APP_SECRET` | generated into `.env.local` | Symfony secret; required in `compose.prod.yaml` |
| `REGISTRATION_ENABLED` | `0` | `1` enables `/register` (needs a real `MAILER_DSN`) |
| `MAILER_DSN` | `null://null` | Mail transport; the dev stack overrides it with mailpit |
| `MAILER_FROM` | `no-reply@example.com` | Sender of the verification mails |
| `HTTP_PORT` / `HTTPS_PORT` / `HTTP3_PORT` | `80` / `443` / `443` | Host ports of the app |
| `APP_BIND_ADDRESS` | `127.0.0.1` | Address the dev app ports are published on |
| `DEV_BIND_ADDRESS` | `127.0.0.1` | Address of the Postgres, MongoDB, Selenium and mailpit ports in dev |
| `POSTGRES_PORT` / `MONGODB_PORT` / `SELENIUM_PORT` | `5432` / `27017` / `4444` | Host ports of the dev services |
| `CADDY_TRUSTED_PROXIES` | `127.0.0.1/32` | Space-separated CIDRs of reverse proxies in front of Caddy; the entrypoint passes the same list to Symfony |
| `SYMFONY_TRUSTED_PROXIES` | derived from `CADDY_TRUSTED_PROXIES` | Comma-separated proxies Symfony trusts for `X-Forwarded-For/-Proto/-Port`; set it only to override |
| `SERVER_NAME` | `localhost` in Compose (`.env`: `localhost *.local`) | Host names Caddy serves; set it to your domain in production |
| `APP_DEFAULT_URI` | `https://localhost` | Base URL for links generated outside a request (CLI) |
| `PROD_BIND_ADDRESS` | `0.0.0.0` | Address `compose.prod.yaml` publishes the app ports on, for example `127.0.0.1` when a proxy on the same host fronts it |
| `COMPOSE_PROJECT_NAME` | directory name | Set it, plus other ports, to run a second clone side by side |

### Accounts and deployment

- **Development stack:** `make start` runs the dev image with the Symfony profiler and debug mode on. Do not make it
  reachable from untrusted networks. For LAN access on a trusted network set `APP_BIND_ADDRESS=0.0.0.0`.
- **Reverse proxy:** set `CADDY_TRUSTED_PROXIES` to the proxy's CIDRs (space-separated). The container derives
  `SYMFONY_TRUSTED_PROXIES` from it, so Caddy and Symfony both take the client IP from `X-Forwarded-For`. Without it all
  clients behind a proxy share the proxy's IP for the login and registration rate limits.
- **TLS and host name:** the production stack (`compose.prod.yaml`) uses Caddy's automatic HTTPS. Set `SERVER_NAME` to
  your domain (ports 80 and 443 must be reachable for the ACME challenge). The dev, demo and test stacks use Caddy's
  internal CA instead (`tls internal`, set in `compose.override.yaml`). Behind a TLS-terminating proxy set
  `SERVER_NAME=:80` and publish only port 80 to the proxy.
- **Content-Security-Policy:** every page carries a strict policy (scripts and styles only from the app itself, no
  inline code, no eval; images from the own origin and `https:` because card images come from the hosts in the card
  data). Templates must not contain inline `<script>`, `<style>`, `style=` or `on*=`; see
  [docs/architecture.md](docs/architecture.md#accounts-and-security).
- **HSTS:** the production stack sends `Strict-Transport-Security: max-age=31536000` (no `includeSubDomains`, no
  `preload`); dev and demo do not. Once a browser has seen it, plain HTTP and certificate errors for your domain can no
  longer be clicked through for a year, so make sure HTTPS works before you expose the production stack. Set
  `CADDY_SERVER_EXTRA_DIRECTIVES` (it may be empty) to replace the header.
- **Production compose:** `docker compose -f compose.yaml -f compose.prod.yaml up -d` requires `APP_SECRET`,
  `VOYAGE_API_KEY`, `POSTGRES_USER`, `POSTGRES_PASSWORD`, `POSTGRES_DB`, `MONGODB_USERNAME`, `MONGODB_PASSWORD` and
  `MONGODB_DB`, and aborts if one is missing. Compose reads them from the shell or `--env-file`, not from
  `.env.local`. Database passwords end up in URLs and must be URL-safe or percent-encoded. The app is published on all
  interfaces unless `PROD_BIND_ADDRESS` says otherwise (for example `127.0.0.1` with a proxy on the same host). The
  container runs as an unprivileged user; Caddy volumes from an older root-run container need a one-time `chown`.
  Postgres and MongoDB are not published.
- **MongoDB:** the stack uses the `mongodb-atlas-local` image because the vector search index needs Atlas Search. A
  plain `mongod` will not work.

## How it works

The browser opens the camera, waits until a card is held still in the frame and posts a cropped JPEG to
`POST /api/match`. The server embeds the image with Voyage AI (`voyage-multimodal-3.5`, 1024 dimensions) and runs a
MongoDB Atlas vector search (dot product, the best 5 by default) against embeddings that were created beforehand from
the card images. Candidates scoring strictly above 0.85 (`MATCH_MIN_SCORE`) are looked up in Postgres by `findId` (card
number and rarity) and returned, together with the server's advice `autoSave`: true when the best candidate scores at
least 0.90 and leads the runner-up by at least 0.025. Then the scan page saves it on its own (with Undo), otherwise it
shows the candidates, also a single one ("Is this your card?"), for the user to tap or to try again.
`POST /api/match/confirm` adds the card to the collection.

```mermaid
flowchart LR
    Cam[Camera frame] -->|POST /api/match| API[Symfony app]
    API -->|embed image| V[Voyage AI]
    API -->|vector search| M[(MongoDB)]
    API -->|findId lookup| P[(PostgreSQL)]
    API -->|candidates| Cam
    Cam -->|POST /api/match/confirm| API
    API -->|add to collection| P
```

Details: [docs/architecture.md](docs/architecture.md) (stores, import pipeline, matching, tests and CI),
[docs/scanner.md](docs/scanner.md) (the scan page and its state machine),
[docs/collection-csv.md](docs/collection-csv.md) (exporting and importing a collection as CSV) and
[docs/recognition-evaluation.md](docs/recognition-evaluation.md) (measuring how often the right card is found).

## How well does it recognise cards?

Measured on 2 December 2026 with `voyage-multimodal-3.5`, against a catalogue of about 58,000 cards with an embedding:
the right card was the best candidate in 78.0 % of the photos (156 of 200) and among the best five in 93.5 % (187 of
200). With the easy variant of the same 200 photos (a nearly flat scan) it was 86.5 % and 95.5 %. With the default
settings no photo of these 400 was saved to the collection under the wrong card.

With the second opinion that reads the card number (`MATCH_RERANKER=ocr`) the right card was the best candidate in
83.5 % (medium) and 91.0 % (easy) instead of 78.5 % and 87.0 % in the same run; all 66 cards it picked were right, and
half again as many photos were saved without a question.

The photos are synthetic: `app:recognition:make-sample-set` draws them from the catalogue pictures themselves (smaller
card, background, rotation, tilt, light, blur, glare, JPEG), so the numbers are optimistic. Photos taken with a phone are
the reference and will follow. Method, tables, limits and how to repeat the run:
[docs/recognition-evaluation.md](docs/recognition-evaluation.md#results-so-far).

## Development

Docker and `make` are the only host dependencies.

```bash
make test c='--testsuite="Project Test Suite"'  # unit, functional and integration tests
make quality                                    # ECS, PHPStan and Rector dry-run
make assets                                     # build the frontend once (make assets-watch while developing)
make release-check mode=static                  # release gate: static, prod, demo or all (default)
make help                                       # every target
```

`make test` starts the `selenium` service (Compose profile `e2e`, so a plain `make up` does not pull or start it),
then creates and migrates the test database. The browser tests (suite `E2E`) drive the scan page through that
service. They need the `php` container itself in the test environment, because the browser
and the tests must share one database:

```bash
APP_ENV=test make up && make test c='--testsuite=E2E'; make up
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for conventions and the pull request checklist. The `.claude/` folder and
`CLAUDE.md` hold guidance for AI coding assistants and can be ignored by everyone else.

## Languages

The interface is available in German and English. It follows the language of the browser; any other language falls
back to English. The `EN` and `DE` buttons in the navbar override that and are remembered in a cookie (`locale`, one
year, no personal data). The texts are in `translations/`; [CONTRIBUTING.md](CONTRIBUTING.md#texts-and-languages)
explains how to change a text or add a language. The CSV file format, the console commands, the logs and the
documentation stay English.

## Scope and limitations

- A hobby project, maintained in spare time.
- One game loader only (Weiss Schwarz). `CardLoaderInterface` is the extension point for others.
- Matching is vector search; the second opinion that reads the card number (`MATCH_RERANKER`, `ocr` by default) only re-ranks unclear
  scans, and there is no fallback when no candidate scores above `MATCH_MIN_SCORE` (0.85). An LLM-only scan existed
  once and was removed.
- A clear match (see `MATCH_AUTO_SAVE_SCORE` and `MATCH_AUTO_SAVE_MARGIN`) is added to the collection without a
  confirmation tap; the scan page has an Undo button (and "Wrong card" when the match had other candidates) while the
  card is in the frame. A match that is not clear is shown as a question or a list. Scanning a card you already own
  adds a copy; copies and cards are removed on the collection page or the card page.
- No hosted instance: you run it yourself. The setup is single-node (one app container, one Postgres, one MongoDB).
- Recognition quality depends on the image data you embed and on lighting and camera. No accuracy numbers are published;
  `app:recognition:evaluate` measures them for your own photos, and `app:recognition:make-sample-set` makes a synthetic
  (optimistic) photo set for a first estimate, see [docs/recognition-evaluation.md](docs/recognition-evaluation.md).
- The project has not been security-audited. See [SECURITY.md](SECURITY.md) for reporting problems.

## Roadmap

Intentions, not promises:

- Loaders for more card games
- Market price data
- UI polish

## Data and privacy

- **Camera frames** are sent to the server. Outside the demo, each frame that is matched is also sent to Voyage AI
  to be embedded; check their terms before you scan anything you consider private. In demo mode nothing leaves the
  machine.
- **Not stored:** the uploaded image is read from PHP's temporary file and is never saved by this app.
- **Stored in PostgreSQL:** accounts (email, password hash, roles, verified flag), the cards, sets and games you
  imported, and each user's collection (one row per user and card with the number of copies and the time the card was first
  added).
- **Stored in MongoDB:** the card documents with their embeddings, and a short-lived match result per request
  (references to the matched cards and a timestamp), which a TTL index deletes after one hour.
- **Card images are not copied.** The app stores only the image URL from the data you import. Your browser loads
  the pictures from that host when you browse cards, and Voyage AI fetches them when embeddings are created.
- **Passwords:** when an account is created, the first five characters of the password's SHA-1 hash are sent to the
  Have I Been Pwned range API to reject leaked passwords (Symfony's `NotCompromisedPassword`). Not in demo mode.
- **No publisher assets:** game logos are only shown when the app serves them itself (the demo does); the importer stores
  none, and a remote logo URL left over from an older import is ignored, the game name is shown instead.
- **Cookies:** the session cookie, and a `locale` cookie (`en` or `de`, one year) when you choose a language with the
  navbar buttons.
- **Nothing else:** the templates and frontend assets load no analytics, trackers, CDN scripts or fonts; the
  frontend is built locally and served by the app.
- **Second opinion from a vision LLM (off by default):** when `MATCH_RERANKER=llm` and a key is set, the photo of an
  unclear scan and the names (OpenRouter also the picture URLs) of the candidates are sent to the model of
  `MATCH_LLM_MODELS` that answers, that is OpenRouter or Google Gemini. Free tiers may use the inputs to train their
  models and have small daily limits, so do not scan photos you want to keep private with them. The photo is neither
  stored nor logged by this app; keys never appear in logs. At most `LLM_DAILY_LIMIT` photos a day are sent. OpenRouter
  limits the `:free` models to 20 requests a minute and, per day, to 1000 requests with at least 10 credits bought and
  50 without ([limits](https://openrouter.ai/docs/api-reference/limits)); the quota is shared with every other app that
  uses the same key, so it can be used up before this app asked once. A model that answers that its daily free quota is
  used up is skipped until 00:00 UTC, together with the other free OpenRouter models. Some free endpoints take no
  picture URLs; they then get the candidates as text only.
- **Costs:** every scan and every vectorized card is a paid Voyage API call. `/api/match` is limited to 20 requests
  per minute and user, and the whole instance is capped at `VOYAGE_DAILY_LIMIT` scans per day (default 2000, `0`
  disables the cap). The window is 24 hours from the first scan; when it is used up, scans fail with HTTP 503 and the
  scan page shows `DAILY LIMIT REACHED` until the window has passed. The count lives in PostgreSQL, so it survives
  restarts and `cache:clear`, but not a database reset. The demo mode and the operator's `ai:store:vectorize` import are
  not counted. Also set a spending limit in your Voyage account before you open the app to others.

## Trademarks and card data

This is an unofficial fan project. It is not affiliated with or endorsed by Bushiroad or any other card game
publisher. Weiß Schwarz is a trademark of Bushiroad Inc. Card names, texts and images belong to their owners. The
repository ships no card images or card data, except the invented cards of the demo. You are responsible for the data
you import and for having the right to use it. Voyage AI and MongoDB are named only to describe what the software
works with.

## License

[MIT](LICENSE), copyright 2026 Kevin Mauel.

## Credits and third-party notices

- The Docker setup (`Dockerfile`, `compose*.yaml`, `frankenphp/`, parts of the `Makefile`) is derived from
  [Symfony Docker](https://github.com/dunglas/symfony-docker) by Kévin Dunglas, co-maintained by Maxime Helias,
  available under the MIT License.
- `assets/controllers/csrf_protection_controller.js` and several files under `config/` come from
  [Symfony recipes](https://github.com/symfony/recipes), copyright (c) 2017-present Fabien Potencier, MIT License.
- The inline SVG icons in the templates are from [Heroicons](https://github.com/tailwindlabs/heroicons), copyright (c)
  Tailwind Labs, Inc., MIT License.

The MIT License text in [LICENSE](LICENSE) applies to these parts as well, under their respective copyright holders.
The PHP and JavaScript dependencies are installed by Composer and Bun and carry their own licences.
