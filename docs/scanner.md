# Match page

The match page identifies trading cards from a live camera feed using vector similarity search.

| Part | Location |
|---|---|
| Page (`GET /match`, route `app_match`, requires `ROLE_USER`) | `src/Controller/MatchController.php`, `templates/home/match.html.twig` |
| Match API (`POST /api/match`, multipart field `image`) | `src/Controller/ApiMatchController.php` |
| Confirm API (`POST /api/match/confirm`, JSON `{"findId": "..."}`) | `src/Controller/ApiMatchController.php` |

All client logic lives in one `<script type="module">` block in `match.html.twig`. There are no separate JS files or Stimulus controllers for this page.

## Flow

```
camera opens
  -> learn background (3 s)
  -> poll for a card in the frame (every 1.8 s)
  -> card detected: wait until the image is still (1.2 s)
  -> POST /api/match with a cropped JPEG of the scan frame
       no candidate above the minimum score -> back to idle
       one candidate    -> confirmation bar (2.5 s)
       several          -> user picks one, then confirmation bar
  -> POST /api/match/confirm adds the card to the user's collection
  -> show "GESPEICHERT!", reset after 3 s
```

Moving the card or taking it out of the frame at any point sends the machine back to `idle`.

## State machine

The page is driven by an XState v5 machine with the states `idle`, `stabilizing`, `scanning`, `choosing`, `confirming`, `success` and `confirmed`. Events: `SCAN_TICK` (card present), `CARD_REMOVED` (motion detected), `CARD_CHOSEN` (user picked a candidate), `CONFIRMED` (progress bar finished).

## Tunable constants

Declared at the top of the script block.

| Constant | Default | Purpose |
|---|---|---|
| `CONFIRM_TIME` | 2500 ms | Hold time before a match is saved |
| `SCAN_INTERVAL` | 1800 ms | Card-presence poll interval while idle |
| `STABILIZE_DELAY` | 1200 ms | Stillness required before the image is sent |
| `CONFIRMED_RESET` | 3000 ms | Time until `confirmed` returns to `idle` |
| `MOTION_THRESHOLD` | 0.12 | Fraction of changed pixels that counts as motion |
| `CARD_PRESENT_THRESHOLD` | 0.18 | Fraction of pixels differing from the background that counts as a card |
| `MIN_SCORE` | 0.85 | Minimum vector-search score to accept a match |
| `BG_LEARN_DURATION` | 3000 ms | Background learning time |
| `BG_LEARN_ALPHA` | 0.1 | Weight of new frames in the background model |

## Detection details

- Presence and motion checks compare 64x64 downscaled frames of the scan frame area against a running-average background (per-channel difference above 25 for presence, above 30 for motion).
- `captureFrame()` crops the scan frame area from the video at native resolution, scales it to 800 px width and exports a JPEG (quality 0.92).
- Pinch-to-zoom uses hardware zoom when the camera supports it and a CSS scale otherwise. Double-tap resets the zoom.
- `DEBUG_LOG_ACTIVE` toggles the on-screen debug log.

## Server side

`POST /api/match` is rate limited (`apiMatchLimiter`). The image is embedded with the Voyage multimodal model and matched against the MongoDB vector index; the response contains `candidates` with scores. See the README for the matching pipeline.
