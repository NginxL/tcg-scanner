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
| `--max-calls=N` | 300 | refuse to run when the photos would cost more calls than this |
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

### `app:recognition:make-sample-set`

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
  `MATCH_AUTO_SAVE_MARGIN` (0.03), it is saved without a question (*auto-saved*), otherwise the shown candidates are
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
