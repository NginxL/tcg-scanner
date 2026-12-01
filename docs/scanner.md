# Scanner — Technical Documentation

The scanner page (`templates/home/match.html.twig`, served by `MatchController`) identifies cards via vector similarity search (`/api/match`) and runs fully automatically.

---

## match.html.twig — Automatic Vector Scanner

The primary scanner. The entire page is a full-screen camera feed. All logic lives in a single `<script type="module">` block at the bottom of the template — no external JS files or Stimulus controllers are involved.

### High-level flow

```
Camera opens
    → Background learning (3 s)
    → Poll for card presence every 1800 ms
        → Card detected → stabilize (1200 ms)
            → Motion detected → back to idle
            → Stable → send frame to /api/match
                → Score < 0.85 → back to idle
                → Score >= 0.85 → show result + progress bar (2500 ms)
                    → Card removed → back to idle
                    → Progress fills → confirmed ("GESPEICHERT!")
                        → Auto-reset after 3000 ms
```

---

### State machine (XState v5)

The scanner is driven by an XState v5 machine (`scanMachine`). Import is loaded at runtime from `esm.sh` — no build step needed.

```
idle ──SCAN_TICK──► stabilizing ──(1200 ms)──► scanning
 ▲                       │                        │
 │                  CARD_REMOVED               onDone
 │                       │                        │
 └───────────────────────┘                   ┌────┴────┐
 ▲                                    1 candidate  2+ candidates
 │                                           │          │
 │                                      confirming   choosing
 │                                           │          │
 │                                        onDone    CARD_CHOSEN
 │                                           │          │
 │                                       success   confirming
 │                                           │          │
 │                                 CONFIRMED/CARD_REMOVED │
 │                                           │      onDone
 └──────────(3000 ms)──── confirmed ◄────────┘        │
 ▲                                                  success
 │                                                     │
 └─────────────────────────────────────────────────────┘
```

**States:**

| State | Entry action | Transitions out |
|---|---|---|
| `idle` | `resetUI` — hides result panel, resets progress bar, starts background learning | `SCAN_TICK` (sent by card-presence poll) |
| `stabilizing` | Sets status to "STILLHALTEN..." | `CARD_REMOVED` (motion detected) → `idle`; after 1200 ms → `scanning` |
| `scanning` | Sets status to "ABGLEICH...", sets `isScanning = true`, invokes `doScan` actor | `CARD_REMOVED` → `idle`; `onDone` → `choosing` or `confirming`; `onError` → `idle` |
| `choosing` | `showChoices` — renders candidate list in `#ui-layer` | `CARD_CHOSEN` (user taps card) → `confirming`; `CARD_REMOVED` → `idle` |
| `confirming` | Invokes `doConfirm` actor with selected `findId` | `onDone` → `success`; `onError` → `idle` |
| `success` | `showResult` — shows card name/score, starts progress bar animation, vibrates device | `CONFIRMED` (bar reaches 100%) → `confirmed`; `CARD_REMOVED` → `idle` |
| `confirmed` | `showConfirmed` — shows "GESPEICHERT!" | After 3000 ms → `idle`; `CARD_REMOVED` → `idle` |

**Events:**

- `SCAN_TICK` — fired by the card-presence interval when `isCardPresent()` returns `true` and the machine is in `idle`
- `CARD_REMOVED` — fired by the motion-detection interval when frame difference exceeds `MOTION_THRESHOLD`
- `CONFIRMED` — fired internally by the `requestAnimationFrame` progress bar animation when it completes

---

### Configuration constants

All tuneable values are declared near the top of the script block:

| Constant | Default | Purpose |
|---|---|---|
| `CONFIRM_TIME` | 2500 ms | Time the user must hold still after a match before it is saved |
| `SCAN_INTERVAL` | 1800 ms | How often the card-presence poll fires (only in `idle`) |
| `STABILIZE_DELAY` | 1200 ms | Time in `stabilizing` state before sending to API |
| `CONFIRMED_RESET` | 3000 ms | Time before `confirmed` resets to `idle` |
| `MOTION_THRESHOLD` | 0.12 | Fraction of changed pixels (per channel > 30) that counts as motion |
| `CARD_PRESENT_THRESHOLD` | 0.18 | Fraction of pixels that must differ from background for a card to be considered present |
| `MIN_SCORE` | 0.85 | Minimum vector-search score to accept a match |
| `BG_LEARN_DURATION` | 3000 ms | How long background learning runs on startup or reset |
| `BG_LEARN_ALPHA` | 0.1 | EMA weight for background model updates (lower = slower/stabler) |

---

### Background learning

On startup and on every `resetUI` (return to `idle`), the scanner learns what the background looks like so it can detect when a card enters the frame.

```
backgroundModel = running average of pixel values (Float32Array, RGBA × 64×64)

update per frame:
    backgroundModel[i] = backgroundModel[i] × (1 - 0.1) + pixel[i] × 0.1
```

- Runs for `BG_LEARN_DURATION` (3 s) at 100 ms intervals
- During learning: `isLearningBg = true`, card presence and motion checks are suppressed
- After learning: status changes to "KARTE IN DEN RAHMEN LEGEN..."

**`isCardPresent()`** compares the current frame against the learned background using `compareToBackground()`. Returns `true` when the fraction of pixels that differ by more than 25 in any R/G/B channel exceeds `CARD_PRESENT_THRESHOLD` (0.18).

---

### Motion detection

Runs every 300 ms via `setInterval`. Only active in `stabilizing`, `scanning`, `success`, and `confirmed` states — skipped in `idle` to avoid redundant work.

```
compareFrames(lastFrameData, currentFrame)
    → count pixels where |R|, |G|, or |B| differs by > 30
    → ratio = count / totalPixels
    → if ratio > MOTION_THRESHOLD → send CARD_REMOVED
```

`lastFrameData` is cleared on `CARD_REMOVED` so the next comparison starts fresh.

---

### Frame utilities and canvas strategy

Two reusable off-screen canvases are created once and reused for every frame, avoiding GC pressure from repeated `createElement('canvas')` calls:

| Canvas | Size | Purpose |
|---|---|---|
| `offscreenCompare` | 64×64 | Used by `getFramePixels()` for all background/motion comparisons (small = fast) |
| `offscreenCapture` | 800×dynamic | Used by `captureFrame()` only when actually sending to the API |

Both use `OffscreenCanvas` when available, with a `document.createElement('canvas')` fallback.

**Coordinate mapping in `getFramePixels()` and `captureFrame()`:**

The video element is CSS-scaled to fill the viewport, so its layout size differs from its native pixel dimensions. Both functions map from the `#scan-frame` div's screen position back to source video pixels:

```
scaleX = video.videoWidth  / videoRect.width   (layout → native)
scaleY = video.videoHeight / videoRect.height

cropX = (frameRect.left - videoRect.left) × scaleX
cropY = (frameRect.top  - videoRect.top)  × scaleY
cropW = frameRect.width  × scaleX
cropH = frameRect.height × scaleY
```

`captureFrame()` then draws this crop into `offscreenCapture` at 800 px wide (height is proportional), and exports as JPEG at 92% quality via `convertToBlob` / `toBlob`.

---

### Scan frame dimensions (CSS custom properties)

The green scan frame is positioned purely with CSS variables. The frame follows a standard TCG card aspect ratio (63:88 ≈ portrait):

```css
--frame-width:  min(75vw, 340px)
--frame-height: frame-width × (88 / 63)
--frame-top:    50% - frame-height × 0.55   /* slightly above centre */
--frame-left:   50% - frame-width / 2
```

Four `blur-overlay` divs cover the areas outside the frame (top, bottom, left, right) using `backdrop-filter: blur(8px)` to visually focus attention on the frame.

---

### Pinch-to-zoom

Supports both hardware zoom (via `MediaTrackConstraints`) and CSS transform fallback.

**Detection at camera init:**
```js
const capabilities = videoTrack.getCapabilities?.() ?? {};
if (capabilities.zoom) {
    hardwareZoom = true;
    minZoom = capabilities.zoom.min;
    maxZoom = capabilities.zoom.max;
}
```

**On pinch:**
```
touchstart (2 fingers) → record initialPinchDistance + zoomAtPinchStart
touchmove              → scale = currentDistance / initialPinchDistance
                       → applyZoom(zoomAtPinchStart × scale)
```

**`applyZoom(zoom)`:**
1. Clamps to `[minZoom, maxZoom]`
2. Updates `#zoom-indicator` text
3. Briefly adds `.active` class (CSS scale-up pulse, 400 ms)
4. If `hardwareZoom`: `videoTrack.applyConstraints({ advanced: [{ zoom }] })`
5. Fallback: `video.style.transform = scale(zoom)`

**Double-tap** (two taps within 300 ms on `touchend`) resets zoom to 1×.

---

### Camera initialisation

Two `getUserMedia` attempts to maximise device compatibility:

1. `{ facingMode: { exact: "environment" } }` — strict rear camera
2. `{ facingMode: "environment" }` — loose rear camera (some devices need this)

Both requests ask for `width/height: { ideal: 9999 }` to get the highest resolution available.

After stream acquisition:
- Applies `continuous` autofocus if the device supports `focusMode`
- Detects hardware zoom capability
- Calls `startLearningBackground()`
- Starts the card-presence poll (`setInterval`, 1800 ms)
- Starts the motion-detection poll (`setInterval`, 300 ms)

---

### API calls

**Scan** (`doScan` actor):

```
POST /api/match  (multipart/form-data, field: image = JPEG blob ~800px wide)
→ 200: { "candidates": [{ "score": 0.94, "tcgCard": { "name": "...", "findId": "..." } }] }
```

- Returns all candidates scoring above 0.85
- Empty `candidates` array = no match → machine transitions to `idle`
- Single candidate → auto-skips `choosing`, goes to `confirming`
- Multiple candidates → enters `choosing` state (picker UI)

**Confirm** (`doConfirm` actor):

```
POST /api/match/confirm  (JSON body: { "findId": "..." })
→ 200: { "tcgCard": { "name": "...", "findId": "..." } }
```

Adds the chosen card to the authenticated user's collection. The collection write is decoupled from the scan — the client decides which card to confirm.

**Rate limits:** `/api/match` is limited to 20 requests per minute per IP (sliding window).

---

### On-screen debug log

A `#debug-log` overlay renders the last 20 log lines over the video feed. Controlled by the `DEBUG_LOG_ACTIVE` flag (currently `true`).

```js
log(msg, level)   // level: 'default' | 'info' | 'warn' | 'error'
```

Colour-coded by level (green = info, yellow = warn, red = error). Also mirrors to the native browser console. To disable for production, set `DEBUG_LOG_ACTIVE = false`.
