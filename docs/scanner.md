# Match page

The match page identifies trading cards from a live camera feed using vector similarity search.

| Part | Location |
|---|---|
| Page (`GET /match`, route `app_match`, requires `ROLE_USER`) | `src/Controller/MatchController.php`, `templates/home/match.html.twig` |
| Match API (`POST /api/match`, multipart field `image`) | `src/Controller/ApiMatchController.php` |
| Confirm API (`POST /api/match/confirm`, JSON `{"findId": "..."}`) | `src/Controller/ApiMatchController.php` |
| Undo API (`POST /api/collection/decrease`, JSON `{"findId": "..."}`) | `src/Controller/ApiCollectionController.php` |

The page has no inline script or style (it runs under a strict Content-Security-Policy, see [architecture.md](architecture.md#accounts-and-security)). The code is the Webpack Encore entry `scan` (`assets/scan.js`, which also imports `assets/styles/scan.css`). The page is full screen and does not load the Tailwind build or Turbo; `match.html.twig` brings its own `<body>`.

| File | Purpose |
|---|---|
| `assets/scan/scan_controller.js` | Stimulus controller `scan` on `<body>`: camera start, rendering of the status line, result and choices, the API calls, the demo sample strip. Elements are Stimulus targets (`data-scan-target`); the ids (`#status-indicator`, `#ui-layer`, `#display-name`, ...) stay because the E2E test and the CSS use them |
| `assets/scan/machine.js` | The XState machine (states, transitions, timings). It has no DOM or network access: the controller passes hooks |
| `assets/scan/config.js` | The tunable constants (table below) |
| `assets/scan/api.js` | `callApi()` with CSRF header and the error labels (`ApiFailure`) |
| `assets/scan/frames.js`, `detector.js` | Reading pixels from the video; background learning, card presence and motion |
| `assets/scan/zoom.js` | Pinch-to-zoom |

Values that Twig used to write into the script reach the controller as Stimulus values (`stimulus_controller()` in the template renders `data-scan-login-url-value`, `-match-url-value`, `-confirm-url-value`, `-undo-url-value`, `-csrf-token-value`, `-csrf-header-value` and `-demo-value` on `<body>`). In demo mode `<body>` also has the class `is-demo`, which the stylesheet uses for the sample strip. While the result panel (result, choices or question) shows, the strip is hidden (`visibility`, so nothing moves): the panel would cover it, and a sample can only be tapped when the machine is idle anyway. The sample cards give every outcome of the scan page with the default thresholds: Cinder Fox is saved on its own, Tidal Warden is saved on its own with Velvet Tide as runner-up ("Wrong card" offers it), Glass Comet and Quartz Sprite are too close (both offered), Salt Pilgrim is a poor scan (one candidate, "Is this your card?"); see [architecture.md](architecture.md#demo-mode). With `?_test=1` in the URL the controller exposes the state machine as `window.tcgActor` for the browser E2E test.

## Flow

```
camera opens
  -> learn background (3 s)
  -> poll for a card in the frame (every 1.8 s)
  -> card detected: wait until the image is still (1.2 s)
  -> POST /api/match with a cropped JPEG of the scan frame
       no candidate above the server's score threshold -> "NO MATCH", then idle
       request failed -> "SERVICE ERROR" / "TOO MANY REQUESTS", then idle
       daily budget used up (503 + Retry-After) -> "DAILY LIMIT REACHED", scanner stops until reload
       "autoSave": true  -> the best candidate is saved right away
       "autoSave": false -> the candidates are shown, also a single one ("Is this your card?"): tap one to save it,
                            or "Try again"
  -> POST /api/match/confirm adds the card to the user's collection (one more copy if it is already there)
  -> progress bar (2.5 s), then "SAVED!", after 3 s "REMOVE CARD" until the card has left the frame, then idle again
     (Undo and "Wrong card" are available from the saved card until the machine is idle again)
```

Moving the card or taking it out of the frame at any point sends the machine back to `idle`. The card is already in the collection once `POST /api/match/confirm` has succeeded; the progress bar afterwards is only feedback and cannot undo the save. A failed match or confirm request shows a message in the status line for 2.5 s (`ERROR_DISPLAY`) and then returns to `idle`: `SERVICE ERROR` (HTTP 5xx, including 502 when Voyage or MongoDB fail, or no network), `TOO MANY REQUESTS` (HTTP 429) and `NO MATCH` (no candidate above the threshold). `DAILY LIMIT REACHED` (HTTP 503 with a `Retry-After` header: the instance's daily recognition budget is used up) is different: it is not cleared after 2.5 s but moves the machine to the final state `limitReached`, so the page stops sending images until it is reloaded. An expired session (HTTP 401 or a redirect to the login page) sends the browser to the login page. In demo mode the notice that only the sample cards are recognised is still shown below the scanner.

Without a camera, or after the permission prompt was declined, the status line says `CAMERA ERROR`, or `NO CAMERA - TAP A SAMPLE CARD` in demo mode, where the sample cards still work. The page does not poll for a stream in that case. A small menu in the top right corner links to the collection, the card browser and log out.

## State machine

The page is driven by an XState v5 machine with the states `idle`, `stabilizing`, `scanning`, `choosing` (the user decides), `confirming`, `failed` (error message, then back to `idle`), `limitReached` (final), `success`, `confirmed`, `awaitingRemoval`, `undoing` and `undone`. Events: `SCAN_TICK` (card present), `CARD_REMOVED` (motion detected), `CARD_CHOSEN` (user picked a candidate), `RETRY` ("Try again" tapped), `CONFIRMED` (progress bar finished), `CARD_GONE` (presence check: the card is no longer in the frame), `SAMPLE_PICKED` (demo), `UNDO` (Undo or "Wrong card" was tapped, field `reselect`).

### When a match is saved on its own

The answer of `POST /api/match` carries `autoSave`, decided on the server by `MatchPolicy`: true when the best score is at least `MATCH_AUTO_SAVE_SCORE` (default 0.90) and leads the second best by at least `MATCH_AUTO_SAVE_MARGIN` (default 0.025); a single candidate has no runner-up and always leads. The machine does not weigh scores and has no thresholds. After `scanning`:

- `autoSave` true: `confirming` with the first candidate, then `success` as before (progress bar, Undo, "Wrong card" when there are other candidates).
- `autoSave` false and at least one candidate: `choosing`. The candidates are buttons (name and score, a tap saves that card, the event `CARD_CHOSEN`) and a button "Try again" (`#retry-btn`, event `RETRY`) is shown below them. With one candidate the status line says `IS THIS YOUR CARD?` (the question), with several `SELECT CARD...`. `RETRY` saves nothing: with a camera it goes to `awaitingRemoval` (the card must leave the frame, otherwise the same picture would be sent again and cost another recognition call), without a camera to `idle`. Motion (`CARD_REMOVED`) also ends `choosing`.
- no candidate: `NO MATCH` as before.

The answer may also carry `secondOpinion` (`{"source": "ocr", "picked": true|false}`) when a second opinion on the candidates was asked (`MATCH_RERANKER`, see [architecture.md](architecture.md#second-opinion)); the page ignores it and acts on `candidates` and `autoSave`, which already include the pick (the picked candidate first, `autoSave` true with `MATCH_RERANK_AUTO_SAVE=1`). An answer without the `autoSave` field (not sent by this server) keeps the old rule: one candidate is saved, several are chosen from.

### Undo and correction

The context keeps the `candidates` of the last match, the `confirmedFindId` (set when the confirm request succeeded, empty after an undo, after `idle` and when nothing was saved) and `reselect`. While a card is confirmed, `success`, `confirmed` and `awaitingRemoval` accept `UNDO`; the controller shows the `#undo-bar` (a `<button id="undo-btn">Undo</button>`, and `<button id="wrong-card-btn">Wrong card</button>` when the match had candidates other than the saved one) under the status line, outside `#ui-layer`, so it is still there when `awaitingRemoval` hides the result panel. `UNDO` goes to `undoing`, which calls `POST /api/collection/decrease` for the saved card:

- plain Undo (`reselect: false`): `undone`, status `COPY TAKEN BACK`, after `ERROR_DISPLAY` back to `awaitingRemoval` (with a camera) or `idle`;
- "Wrong card" (`reselect: true`) with other candidates: `choosing`, status `COPY TAKEN BACK - PICK THE RIGHT CARD`, with the candidates of the same match minus the card that was taken back. Tapping one is the normal `CARD_CHOSEN`, so the second tap confirms the right card. No new `POST /api/match` is made, so a correction costs no recognition call;
- the request failed: `failed` (the copy stays in the collection), then `idle`.

Motion (`CARD_REMOVED`) ends `undone` and `choosing` as before; once the machine is `idle` the buttons are gone (a later correction is made on the collection or card page). In demo mode without a camera `confirmed` returns to `idle` after `CONFIRMED_RESET`, so the buttons are shown for the 2.5 s of the progress bar plus those 3 s.

### Wait for removal

`confirmed` goes to `awaitingRemoval` after `CONFIRMED_RESET`, and so does `failed` when the label was `NO MATCH` (after `ERROR_DISPLAY`); other failures (service error, rate limit) still go straight to `idle`, because the card may well be recognised on the next try. In `awaitingRemoval` the status line says `REMOVE CARD`, the result panel is hidden, and the background is not re-learned: the old (empty) background stays the reference. The poll that looks for cards (`SCAN_INTERVAL`) sends `CARD_GONE` as soon as one presence check finds no card, and motion (`CARD_REMOVED`) also ends the wait; both lead to `idle`, which calibrates again and then behaves as before. `choosing` needed no change: it already ends with `CARD_REMOVED`. `limitReached` stays final. Without a camera stream (demo without a camera) the machine skips the wait, and `SAMPLE_PICKED` is accepted in `awaitingRemoval` too, so tapping sample cards works repeatedly.

## Tunable constants

In `assets/scan/config.js`.

| Constant | Default | Purpose |
|---|---|---|
| `CONFIRM_TIME` | 2500 ms | Length of the progress bar shown after the card was saved |
| `SCAN_INTERVAL` | 1800 ms | Card-presence poll interval while idle |
| `STABILIZE_DELAY` | 1200 ms | Stillness required before the image is sent |
| `CONFIRMED_RESET` | 3000 ms | Time until `confirmed` returns to `idle` |
| `ERROR_DISPLAY` | 2500 ms | Time an error message stays in the status line before `failed` returns to `idle` |
| `MOTION_THRESHOLD` | 0.12 | Fraction of changed pixels that counts as motion |
| `CARD_PRESENT_THRESHOLD` | 0.18 | Fraction of pixels differing from the background that counts as a card |
| `BG_LEARN_DURATION` | 3000 ms | Background learning time |
| `BG_LEARN_ALPHA` | 0.1 | Weight of new frames in the background model |

## Detection details

- Presence and motion checks compare 64x64 downscaled frames of the scan frame area against a running-average background (per-channel difference above 25 for presence, above 30 for motion).
- `FrameSource.captureFrame()` crops the scan frame area from the video at native resolution, scales it to 800 px width and exports a JPEG (quality 0.92).
- Pinch-to-zoom uses hardware zoom when the camera supports it and a CSS scale otherwise. Double-tap resets the zoom.
- `DEBUG_LOG_ACTIVE` (top of `scan_controller.js`) toggles the on-screen debug log.

## Server side

`POST /api/match` is rate limited (`api_match`, 20 requests per minute and user) and every call to Voyage counts against the daily budget (`VOYAGE_DAILY_LIMIT`, see [architecture.md](architecture.md#matching)). The image is embedded with the Voyage multimodal model and matched against the MongoDB vector index; the response contains `candidates` (score, `tcgCard.name`, `tcgCard.findId`), already filtered to scores above `MATCH_MIN_SCORE` (default 0.85) and cut at `MATCH_MAX_CANDIDATES` (default 5), and `autoSave` (see above). The thresholds are server configuration (`.env`), not constants of the page. See [architecture.md](architecture.md#matching) for the matching pipeline.
