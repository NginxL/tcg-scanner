# Collection CSV export and import

The collection page has an **Export CSV** link and an **Import CSV** form. Together they back up a collection or move
it to another installation that has the same card data loaded. Both only ever touch the collection of the logged-in
user.

## Export

`GET /collection/export.csv` (login required) downloads `collection-YYYY-MM-DD.csv` (date in UTC) as
`text/csv; charset=UTF-8`. The response is streamed: the rows are read in chunks of 500 (one query per chunk, keyset
pagination on the card id) and written as they come, so memory does not grow with the collection.

The file follows RFC 4180: comma separated, a field with a comma, a double quote, a line break or a space is in double
quotes (a quote inside is doubled), lines end in CRLF, one header row. Quoting is done by Symfony's `CsvEncoder`.

| Column | Meaning |
|---|---|
| `find_id` | The card key: card number and rarity, for example `SAMPLE-001 C`. It is the unique key of a card on every installation (`Shared/TcgCard/ValueObject/FindId`; the importers under `src/Import/` create cards by card number and rarity), unlike the database id. The import identifies cards by this column alone. |
| `game` | Name of the game of the card |
| `set` | Name of the set; a card that is in several sets is named after the set with the lowest id |
| `card_number` | Card number |
| `name` | Card name |
| `rarity` | Rarity |
| `quantity` | Number of copies, at least 1 |
| `added_at` | When the card was first added, UTC, ISO 8601 (`2026-03-04T05:06:07Z`) |

Only the order of the rows is not stable across installations (it follows the database id), the content is.

### Spreadsheet formulas

A text cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return would be run as a formula by Excel,
LibreOffice or Google Sheets. The export writes an apostrophe in front of such a cell (`=1+1` becomes `'=1+1`). The
import removes exactly that apostrophe again. A value that already starts with apostrophes followed by such a character
gets one more, so export followed by import returns every value unchanged; an ordinary apostrophe (`'Tis`) is never
touched.

## Import

`POST /collection/import` (login required), a multipart form with the file field `file` and the stateless CSRF token
`_csrf_token` (token id `collection_transfer`: a request from another origin gets 403). The form works without
JavaScript. After the import you are redirected to `/collection` and see the result as flash messages.

- **Set semantics.** For every row the quantity of that card is **set** to the value in the file; the entry is created
  if it is missing. Cards that are not in the file stay as they are. Importing the same file twice changes nothing the
  second time (the result says "unchanged").
- **`added_at`.** An existing entry keeps its date. A new entry takes the date of the file if it is a valid ISO 8601
  date or date and time in the past (`2026-03-04T05:06:07Z`, an offset such as `+02:00`, no zone means UTC, or just
  `2026-03-04`), else the time of the import.
- **Columns.** Only the header names decide the meaning of a column: the order is free, names are case-insensitive,
  unknown columns are ignored. `find_id` and `quantity` are required, `added_at` is optional. The readable columns of
  the export are ignored, so a hand-made file with `find_id,quantity` is enough.
- **Bad rows are skipped, the rest is imported** (one transaction for all valid rows). Each skipped row is reported
  with its row number (as a spreadsheet shows it: the header is row 1) and a fixed reason: `unknown card` (no card with
  that `find_id` on this installation), `quantity is not a whole number from 1 to 1000000`, `column find_id is missing
  or empty` (also a row that is too short), `the card is already in row N` (the first row of a card counts). The page
  shows the counts (added, changed, unchanged, skipped) and the first 20 skipped rows. Nothing from the file is
  repeated in a message.
- **Files that cannot be imported at all** (nothing is written): larger than 2 MB (checked before the file is read),
  more than 20,000 rows, not UTF-8 text (a byte order mark is accepted, a file with NUL bytes or invalid UTF-8 is
  not), empty, or a header without `find_id` or `quantity`. The message starts with "Nothing was imported".
- **Rate limit.** 10 imports per minute and user (`collection_import` in `config/packages/rate_limiter.yaml`).

PHP and Caddy cap uploads at 5 MB (`upload_max_filesize`, `request_body`); the application limit of 2 MB is lower and
gives the clearer message. The importer reads the file with `fgetcsv()` (not `CsvEncoder::decode()`), because the
report needs the row number of every record.

## Code

| Class | Role |
|---|---|
| `Controller/CollectionTransferController` | both routes, CSRF, rate limit, flash messages |
| `User/Collection/CollectionCsvWriter` | rows to CSV text, chunk by chunk |
| `User/Collection/SpreadsheetFormula` | the apostrophe prefix and its removal |
| `User/Collection/CollectionCsvParser` | file to valid entries and skipped rows, file-level limits |
| `User/Collection/CollectionCsvImporter` | entries to cards (by `find_id`) to quantities |
| `CollectionEntryRepository::exportChunks()`, `findCardIdsByFindIds()`, `setQuantities()` | the SQL, keyed by the user id |

`setQuantities()` runs one `INSERT ... ON CONFLICT (user_id, tcg_card_id) DO UPDATE SET quantity = EXCLUDED.quantity
WHERE quantity <> EXCLUDED.quantity` per card in one transaction. A row that is already right is not written (no
statement result), which is how "unchanged" is counted; `xmax = 0` in `RETURNING` tells a created entry from a changed
one.
