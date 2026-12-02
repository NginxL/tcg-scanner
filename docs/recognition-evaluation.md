# Measuring the recognition

How often does the scanner find the right card? Two console commands answer that with numbers instead of a feeling:

| Command | What it does | Costs |
|---|---|---|
| `app:recognition:evaluate <folder>` | asks the matcher about every photo in a folder and counts hits, scores and thresholds | one paid Voyage call per photo |
| `app:recognition:make-sample-set <folder>` | draws synthetic "phone photos" of cards that have an embedding | nothing (it downloads card pictures) |

Both run in the `php` container. `make eval-recognition dir=<folder>` and `make sample-set` are short forms (see
[Running them](#running-them)).

## What the numbers mean (and what they do not)

The evaluation uses the same code path as the scan page: the photo is drawn at 800 px width and encoded as JPEG with
quality 0.92 (the numbers of `assets/scan/frames.js`), embedded by Voyage, and searched with `MatchQueryHandler`, the
class behind `POST /api/match`. The differences: the candidates are kept **before** the `MATCH_MIN_SCORE` cut (0.85)
of `MatchCardUseCase`, so you also see what was below the threshold, and the search asks for ten candidates
whatever `MATCH_MAX_CANDIDATES` (the number the web shows, 5 by default) says, so that `--top` up to 10 is meaningful.

What it does not cover: the camera of your phone in the scan frame. The scan page sends the part of the video inside the
frame, so a good test photo shows the card the way it sits in that frame (card filling most of it, a little background).
A photo of a whole table with a card somewhere on it is a harder question than the one the scanner asks.

Prefer real photos. A synthetic set is **optimistic**: the picture that is "photographed" is the picture that was
embedded, so the scanner has seen every card before. Use the synthetic set for a first number, for comparing
settings (difficulty, threshold) and for checking that the pipeline works; use real photos as the reference.

## Taking real photos

A set of 100 to 300 photos tells you much more than 20. Vary what varies in real use:

- **Phone and light.** Daylight by a window, a desk lamp, a dim room, the light behind you (shadow of the phone on the
  card). Turn the flash off, the scan page does not use it.
- **Sleeves and toploaders.** Photograph some cards in a sleeve, some bare. Sleeves add glare and a slight blur.
- **Angles.** Mostly straight on, some tilted by 10 to 20 degrees, some turned by a few degrees.
- **Distance.** Fill the scan frame the way the scan page expects, and a few photos with more background around.
- **Backgrounds.** A mat, a wooden table, a white sheet, a hand holding the card.
- **Cards.** Several different cards, not 100 photos of one. Include cards that look alike (same artwork, other rarity):
  those are where mistakes happen. One card in several photos is fine, it gives the evaluation more to average.

Name the files anything (`IMG_0412.jpg`), keep JPEG, PNG or WebP, and write one line per photo into `manifest.csv`.
Phones store a portrait photo as landscape pixels plus an orientation tag; the command applies that tag, like the
browser does.

## The folder and the manifest

```
photos/
  manifest.csv
  IMG_0412.jpg
  IMG_0413.jpg
```

`manifest.csv` is UTF-8 text with the header `file,find_id`:

```csv
file,find_id
IMG_0412.jpg,SAMPLE-001 SR
IMG_0413.jpg,SAMPLE-002 R
```

`find_id` is the key of the card as in the [CSV export](collection-csv.md) of the collection (column `find_id`); it can
contain spaces and slashes, so quote it when it contains a comma. `file` is relative to the folder. The easiest way to
get the keys: scan or add the cards in the app, export the collection, and copy the `find_id` column. The columns may
come in any order and other columns are ignored.

The command checks the manifest **before** the first paid call and lists every problem at once:

- a file that does not exist, is not a JPEG, PNG or WebP image, is outside the folder, or is too large to decode in the
  memory the process has (scale it down, or run PHP with a higher `memory_limit`; `make eval-recognition` uses 512 MB),
- a card that does not exist in the card store, or that has no embedding yet (`ai:store:vectorize`), so it can never be
  found,
- a file listed twice,
- an empty `file` or `find_id`.

It also checks that the vector index is not empty and that the search index is ready.

## Running them

```bash
# a first number without real photos: 200 cards, one medium-difficulty photo each (default folder var/recognition-sample-set)
make sample-set c="--count=200 --seed=1"
make eval-recognition dir=var/recognition-sample-set

# real photos: put the folder inside the project directory in a place Git ignores, for example backup/recognition-photos
make eval-recognition dir=backup/recognition-photos c="--report=backup/recognition-report.csv"
```

`var/` is a Docker volume of the php container, not a folder on the host; photos from your phone belong in a folder of
the project directory that Git ignores (`backup/` and `files/` are, and neither goes into the production image). The
commands themselves are `php bin/console app:recognition:evaluate <folder>` and
`php bin/console app:recognition:make-sample-set [<folder>]`.

### `app:recognition:evaluate`

| Option | Default | Meaning |
|---|---|---|
| `--limit=N` | all | only the first N photos, in file name order |
| `--top=K` | 5 | also report the share of photos whose right card is among the best K candidates (1 to 10) |
| `--report=FILE` | none | one row per photo, `.csv` or `.json` |
| `--max-calls=N` | 300 | refuse to run when the photos would cost more calls than this (photos in the cache cost none) |
| `--reranker=LIST` | `none` | also ask a second opinion on unclear photos: `ocr`, `llm` or a list such as `ocr,llm`; see below |
| `--embedding-cache=DIR` | `var/evaluation-cache` | keeps the matcher's answer per photo so that a repeated run makes no paid call; see below |
| `--dry-run` | off | check the folder and the manifest, print the number of calls, make none |
| `-n`, `--no-interaction` | off | do not ask for confirmation |

The order is fixed (by file name), so two runs over the same folder ask the same questions, and `--limit` takes the same
photos.

**Cost guard.** The command first prints how many paid calls the run makes (one embedding request per photo), refuses
more than `--max-calls`, and asks `Make N paid calls now?` unless `--no-interaction` is given. At the end it prints how
many calls it really made. The calls do **not** count against the daily cap `VOYAGE_DAILY_LIMIT`: that cap protects
the web app from a runaway scanner, while an evaluation is a deliberate run of the operator (like `ai:store:vectorize`,
which is exempt too). The evaluation asks a `MatchQueryHandler` that has a counting budget in place of
`DailyRecognitionBudget` (`app.evaluation_matcher` in `config/services.yaml`), so the web app's budget is neither used
nor reduced. When three photos in a row fail (Voyage or MongoDB down), the run stops instead of spending the rest.

### Second opinion and the answer cache

**`--reranker=ocr`** (or `llm`, or `ocr,llm`; the values of `MATCH_RERANKER`, but the option decides, not the
environment) asks the second opinion under the rule of the web (`SecondOpinion`): only for a photo whose shown
candidates (above `MATCH_MIN_SCORE`, at most `MATCH_MAX_CANDIDATES`) are not clear, and a pick is saved when
`MATCH_RERANK_AUTO_SAVE` is 1. It needs the card rows in Postgres (the second opinion gets the names and pictures of the
candidates). The output then adds:

- the share of photos whose right card is the best candidate by the vector search alone and after the second opinion
  moved its pick to the front,
- how often it was asked, how often it picked, and how often the pick was right or wrong,
- the auto-save table (the same as above) once more, after the second opinion: a photo that is not clear under X and
  has a pick is saved (right or wrong) instead of offered. The second opinion was asked under the configured score only,
  so rows above it leave out the photos that the configured score already saved.

The report gets the columns `second_opinion_source`, `second_opinion_pick` and `second_opinion_detail` (empty when it was
not asked). A wrong list or a second opinion this installation does not provide stops the command
before any call.

**`--embedding-cache=DIR`** keeps the answer of the matcher (find ids and scores of the ten candidates, no card data and
no picture) for every prepared photo, keyed by the SHA-256 of the prepared JPEG. A photo that is in the cache makes no
paid call, so `make eval-recognition ... c="--reranker=ocr"` after a first run costs nothing, and the second opinions can
be compared on the same answers. The call count, the confirmation and `--max-calls` count only the photos that are not
in the cache. The cache holds card keys and stays on your disk (`var/` is ignored by Git); it does not know the
catalogue, so delete the folder after you embed the cards again, change the embedding model or import the catalogue
anew. An empty answer (an index that is not ready) and a failed photo are not cached.

**What the card number reader reads** (`OcrCardNumberRerankerWithTesseractTest`, real Tesseract 5.5 in the php image,
generated photos of 800 x 1000 pixels: a card-like rectangle on a table, a made-up name and the number printed at the
bottom left, no card artwork). The smallest height of the capital letters that is still read is **6 pixels** (0.6 % of
the photo height), at every tilt tried (0, 3 and 5 degrees either way); at 5 pixels it is read in some tilts only, at 4
not. No photo gave a wrong pick. A photo without a readable number takes about one second (all four views), a readable
one 0.2 to 0.8 seconds. Real photos are blurrier and noisier than these, so the lower limit of a real photo will be
higher: measure it with your own photos (`--reranker=ocr`) before you rely on it.


It picks random cards that have an embedding, downloads the first picture of each, and draws photo variants of it.

| Option | Default | Meaning |
|---|---|---|
| `--count=N` | 200 | number of cards (1 to 2000) |
| `--variants=N` | 1 | photos per card (1 to 10) |
| `--difficulty=` | `medium` | `easy`, `medium` or `hard` |
| `--seed=N` | random, printed | repeats the choice of the cards and every distortion |
| `--game=NAME` | all | only cards of the game with this name |
| `--force` | off | replace the `manifest.csv` of an existing set in the folder |

What a photo gets: a card of 60 to 95 % of the picture width (smaller when harder) on a plain, gradient or blotchy
background, a rotation of a few degrees, a keystone tilt (one edge narrower), a shift of brightness, contrast and
colour, a slight blur, sometimes a soft glare spot, and JPEG compression. `easy` is almost a flat scan, `hard` is a
hurried shot (rotation up to 10 degrees, tilt 12 %, a glare spot in most photos, quality down to 55).

Downloads: only `https` URLs (an `http` URL is refused without a request), no private network address, three redirects
at most (each must stay on `https`), a timeout of 10 s per request and 30 s in total, at most 8 MB per picture. A card
whose picture cannot be fetched or decoded is skipped and listed, and the next card of the shuffled list takes its
place; after 20 failures in a row the command gives up. The command writes the photos and the `manifest.csv` only; the
card pictures are not kept. The file names carry no card name (`sample-0001-v1.jpg`).

The set is for your disk only. **Do not commit it or publish it**: the card pictures belong to their owners.

## Results so far

Measured on 2 December 2026 with `voyage-multimodal-3.5` (Atlas cosine score = (1 + cos) / 2) against a catalogue of
59,913 cards, 57,701 of them with an embedding. Two synthetic sets of the same 200 cards, one photo per card, made with
`--seed=1`, once with `--difficulty=medium` and once with `--difficulty=easy`, evaluated with the settings of the web
page. The photos are drawn from the catalogue pictures, so the numbers are optimistic; real phone photos are the
reference and will follow.

| | medium | easy |
|---|---|---|
| top-1 | 156 / 200 = 78.0 % | 173 / 200 = 86.5 % |
| top-5 | 187 / 200 = 93.5 % | 191 / 200 = 95.5 % |
| right card not in the 10 candidates | 11 | 7 |
| score of the right card, median (Q1-Q3) | 0.920 (0.909-0.929) | 0.929 (0.919-0.940) |
| score of the best wrong card, median (min) | 0.902 (0.835) | 0.906 (0.835) |
| margin top-1 minus top-2 when top-1 is right, median | 0.0215 | 0.0237 |
| margin when top-1 is wrong, maximum | 0.0184 | 0.0149 |

Photos saved without a question (best score at least 0.90 and a margin of at least M), and how many of those were
wrong:

| M | medium | easy |
|---|---|---|
| 0.015 | 102, 1 wrong | 131, 0 wrong |
| 0.020 | 84, 0 wrong | 110, 0 wrong |
| 0.025 | 61, 0 wrong | 82, 0 wrong |
| 0.030 (before) | 45, 0 wrong | 66, 0 wrong |

Why `MATCH_AUTO_SAVE_MARGIN` is 0.025: no wrong card was saved in the 400 photos, and about a third more photos are
saved without a question than with 0.03. 0.02 sits too close to the largest margin of a wrong top-1 answer (0.0184),
and at 0.015 one wrong card is saved. The auto-save score hardly matters between 0.80 and 0.91 (the margin decides);
0.92 and above cut right answers, so `MATCH_AUTO_SAVE_SCORE` stays 0.90. `MATCH_MIN_SCORE` (0.85) and
`MATCH_MAX_CANDIDATES` (5) are unchanged.

Limits:

- A few catalogue cards win wrongly again and again (a "hub" effect of some pictures). Wrong top-1 answers were other
  cards, never the same card number in another rarity.
- "No match" is rare: the best wrong card scores at least 0.835, so almost every photo gets candidates above
  `MATCH_MIN_SCORE`. That is a known limit and is not changed here.
- The sample-set downloader skips pictures that redirect to `http`, so those cards were replaced by others.
- 2,212 cards have no picture (the image URL answers 404 at the source, or the import has none); they have no
  embedding and cannot be recognised.

### Second opinion: reading the card number (`MATCH_RERANKER=ocr`)

Same two sets, embedded once more on 2 December 2026 to fill the embedding cache (Voyage answers are not bit-identical
between runs, so the vector search alone gets one photo more right than in the table above), then evaluated with
`--reranker=ocr` and the default `MATCH_OCR_TIMEOUT` of 3 seconds. The second opinion is asked only for photos the vector
search alone does not save.

| | medium | easy |
|---|---|---|
| top-1, vector search alone | 157 / 200 = 78.5 % | 174 / 200 = 87.0 % |
| top-1, after the second opinion | 167 / 200 = 83.5 % | 182 / 200 = 91.0 % |
| second opinion asked | 138 | 118 |
| it picked a card | 30, all right | 36, all right |
| saved without a question (0.90, margin 0.025) | 61 → 91, 0 wrong | 82 → 118, 0 wrong |

Tesseract reads the number in about a fifth of the photos it is asked about; for the rest it finds no candidate's number
(most) or runs out of its time budget. A longer budget (6 s) picked a few more cards and, before the rule below, one
wrong one: OCR dropped a letter of a longer number (`…-073SSP SSP` read as `…-073Sep-cep-`), so the shorter candidate
`…-073S SR` seemed to match. A number that is the start of another candidate's number now counts only when its own
rarity follows it.

To repeat the run:

```bash
make sample-set dir=var/sample-medium c="--count=200 --seed=1 --difficulty=medium"
make sample-set dir=var/sample-easy c="--count=200 --seed=1 --difficulty=easy"
make eval-recognition dir=var/sample-medium c="--top=5"
make eval-recognition dir=var/sample-easy c="--top=5"
make eval-recognition dir=var/sample-medium c="--reranker=ocr"  # from the embedding cache, no paid call
```

Each evaluation makes 200 paid Voyage calls, unless its photos are already in the embedding cache.

## Reading the output

```
Results: 200 photos answered

 ------------------------------------------ -------- --------
                                             Photos   Share
 ------------------------------------------ -------- --------
  Right card is the best candidate (top-1)   186      93.0 %
  Right card is among the best 3 (top-3)     194      97.0 %
  Right card is among the best 5 (top-5)     196      98.0 %
 ------------------------------------------ -------- --------
```

(The numbers here are made up; the format is real.)

- **top-1** is what the scan page would show first. **top-5** and **top-K** say whether the right card is at least in
  the list. The matcher returns ten candidates; a right card outside them counts as "not among the candidates".
- **Scores** (minimum, quartiles, maximum; quartiles interpolate between ranks, like a spreadsheet's `QUARTILE`):
  the score of the right card, the score of the best wrong card, and the margin between the best and the second
  candidate, split into photos where the best candidate is right and where it is wrong. A healthy picture has the right
  card well above the best wrong card; a small margin on misses means look-alike cards, a low right-card score means
  the photo does not resemble the embedded picture (glare, angle, a card that is far away in the frame).
- **Threshold table.** For `X` from 0.80 to 0.98 it replays what the web does with `X` as the auto-save score
  (`MATCH_AUTO_SAVE_SCORE`): candidates must score *above* `MATCH_MIN_SCORE` (0.85) to be shown at all, at most
  `MATCH_MAX_CANDIDATES` are shown; if the best one scores at least `X` and leads the runner-up by at least
  `MATCH_AUTO_SAVE_MARGIN` (0.025), it is saved without a question (*auto-saved*), otherwise the shown candidates are
  offered to pick from (*offered*, and whether the right card is among them); nothing shown is *no match*. Min score,
  margin and candidate count are those of the environment the command runs in. The column "of which wrong" is the
  number to watch: a wrongly auto-saved card puts a copy of the wrong card into the collection until somebody notices.
  The web app uses `X = 0.90` by default. Raise it until the wrong auto-saves are as rare as you accept, and look at how
  many photos fall into "offered" or "no match" in return.
- Photos without an answer (a Voyage or MongoDB error, an unreadable file) are listed and left out of every rate.

`--report=FILE` writes one row per photo: `file`, `expected`, `top1`, `top1_score`, `rank_of_expected` (empty when the
card is not among the ten candidates), `expected_score`, `top2_score` and `error`. CSV cells that a spreadsheet would
read as a formula get a leading apostrophe (as in the collection export).

**Privacy of the report.** The report contains the find ids of your cards (card numbers and rarities) and the names of
your photo files, and nothing else; it is written to the path you give, on the machine where the command runs, and is
never sent anywhere. Photos and the sample set stay on your disk as well: only the 800 px JPEG of each photo goes to
Voyage for the embedding, as it does when you scan. Keep the report and the photos out of anything you publish if your
collection is private.
