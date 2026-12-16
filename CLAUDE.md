# New Books Widget — University of Richmond Libraries

A carousel of newly acquired print and electronic books, with covers, for embedding on library web pages
(mainly LibGuides CMS). Data comes from Alma Analytics reports. A daily job turns them into static JSON, so the
Alma API key never reaches the browser. Default host: **GitHub Actions + GitHub Pages**; Bluehost cron still works.

## Architecture

```
Alma Analytics API (one key; 36 subjects × print + electronic reports)
        │  daily: GitHub Actions (.github/workflows/build-newbooks.yml)  — or cron on Bluehost
        ▼
server/build_newbooks.php  ──reads──  server/subjects.md  (keyless report URLs; committed)
        │                    └─key──  ALMA_API_KEY secret/env (CI: ci/config.ci.php) or config.php alma_api_key
        │  writes (atomic) into the newbooks-data branch checkout (last good JSON + cover-cache.json)
        ▼
scripts/ci-build.sh → site/newbooks/<subject>.json + index.json + newbooks-widget.js → GitHub Pages
        │  fetch()  (Pages sends Access-Control-Allow-Origin: *)
        ▼
public/newbooks/newbooks-widget.js  →  LibGuides Media/Widget: <div class="newbooks" data-src="…/finance.json">
        │  cover images
        ▼
Syndetics (client=urich, generic icon filtered server-side)  →  Open Library  →  coloured text placeholder
```

## Files

| Path | Purpose |
|---|---|
| `server/subjects.md` | `## Subject` + `Print: URL` / `Electronic: URL`, **no apikey**. Parsed by `parseReportsFile()`. Heading → slug → file name. |
| `server/build_newbooks.php` | Fetch, clean, merge, check covers, write JSON. CLI only (403 from web). |
| `server/config.sample.php` | Self-hosting template for `config.php` (key + settings). Never commit `config.php`. |
| `server/.htaccess` | `Require all denied` (self-hosting backstop). |
| `public/newbooks/newbooks-widget.js` | Self-contained widget, CSS injected, no dependencies. |
| `public/newbooks/.htaccess` | Self-hosting only: CORS, 1h JSON cache, no listing. |
| `.github/workflows/build-newbooks.yml` | Daily 10:15 UTC + manual + on push to code/subjects. Job `build`: checks secret, checks out `newbooks-data` (orphan on first run), runs `ci-build.sh`, commits data, uploads Pages artifact. Job `deploy` (needs build): deploy-pages, then fails if any subject failed. deploy-pages must be in a separate job or it can't find the artifact. First real run: 36 subjects, ~10 min. |
| `ci/config.ci.php` | CI settings; key from `ALMA_API_KEY` env; data dir from `NB_DATA_DIR`; logs to stdout. |
| `scripts/ci-build.sh DATA SITE [CONFIG]` | Build + assemble site. Exit 0 ok, 1 some subjects failed (still publish), 2 don't publish (no index.json or key-like string / the key itself found in site). |
| `scripts/package.sh` | Bluehost zips; includes subjects.md; refuses keys/config.php/reports*.md. |
| `.githooks/pre-commit` | Blocks config.php, reports*.md, "API CALLS" files, key-like strings. Enable: `git config core.hooksPath .githooks`. |
| `alma-reports/#API CALLS.md` | **Gitignored.** User's scrubbed list (keys = `XXX`); subjects.md was generated from it. |
| `dev/` | `config.dev.php` (real run, key from `~/.newbooks-secrets/alma_api_key`), `config.fixtures.php` + `fixtures/*.xml` (offline), `preview.html`. |
| `demo/demo.html` | Widget with inline sample JSON. |

## Known values (not secret)

- Primo VE record link: `https://richmond.primo.exlibrisgroup.com/discovery/fulldisplay?docid=alma{MMS}&context=L&vid=01URICH_INST:OneSearch&lang=en` (tested, works)
- Syndetics client ID: `urich` (tested, returns covers). Do **not** use `primo`; that's Ex Libris's shared ID for Primo itself.
- Syndetics URL format: `https://secure.syndetics.com/index.aspx?isbn={ISBN}/MC.GIF&client=urich` (SC/MC/LC = small/medium/large). Returns a 1×1 image when there's no cover.
- Open Library fallback: `https://covers.openlibrary.org/b/isbn/{ISBN}-M.jpg?default=false` (404 when missing; poor coverage for new/non-English titles).

## Secrets

All 72 reports use the **same** Alma key. It lives only in the GitHub secret `ALMA_API_KEY` (or `config.php` when
self-hosting; locally `~/.newbooks-secrets/alma_api_key`).
- **Never read or print `~/.newbooks-secrets/*`, a real `config.php`, or any unscrubbed report list.** When checking
  a file for keys, grep with masked output first (length/prefix only).
- Keyless URLs get `Authorization: apikey <key>`. URLs that carry `apikey=` are sent as-is (still supported: those
  keys go into `$GLOBALS['NB_SECRETS']`). `isPlaceholderKey()` treats `XXX`/`YOUR_KEY` as scrubbed and `httpGet()`
  refuses them. `CURLOPT_FOLLOWLOCATION` is off for Alma so the key never goes to another host.
- `redact()` (every `logMsg()`) masks the key, `NB_SECRETS`, and any `apikey=` value. GitHub also masks secrets.
- No IP restriction possible on GitHub runners → key should be Analytics read-only.
- `php build_newbooks.php --check [--reports=FILE]`: slug/label/key status ("shared key", "NO KEY", "XXX key"),
  no network, no writes, works without config.php.

## Alma Analytics report format

- XML: `report > QueryResult > ResultXml > rowset` (namespace `urn:schemas-microsoft-com:xml-analysis:rowset`).
- Column names are `Column0…N`; the real headings are in the `xsd:schema` (`saw-sql:columnHeading`), which Alma
  sends **only on the first page**. The script maps by heading via `canonicalHeading()`, so the column order can
  differ between reports.
  - Any heading containing "isbn" → `ISBN` (theirs is a long CASE formula that returns one 978 ISBN or `NO ISBN Valid`)
  - `Title (Complete)` → `Title`; `MMS Id` → `MMS`; `Author`; `Resource Type` → `Type`
  - Heading starting with `Group1` → `Subject` (print says "Group1 (Holdings)", electronic says "Group1")
  - Any heading containing "date" → `Date` (used for sorting if present)
- Pagination: `IsFinished=false` plus `ResumptionToken`. The next page is requested with the same URL minus
  `path`/`filter`, plus `token=` (`withToken()`). Local test files never paginate.
- Sample sizes seen: print 4 rows, electronic 500 rows (alphabetical, not by date).

## Data cleaning (in build_newbooks.php) — all driven by real records

- `fixText()`: repairs double-encoded decomposed accents (`criÌtica` → `crítica`, `BartosÌ` → `Bartoš`) by
  re-reading `Ì`/`Í` + C1 char as UTF-8 bytes, then NFC-normalises (uses `Normalizer` if the intl extension is
  available). Strips stray `¯`.
- `cleanTitle()`: drops the statement of responsibility (` / …` and `[by] …`) and GMDs like `[electronic resource]`;
  keeps other bracket text; splits title/subtitle on ` : `.
- `cleanAuthor()`: removes `<p>affiliation</p>`, parentheticals, relator terms (author/auteur/autor/Verfasser/editor/…),
  life dates; handles conference headings (`… Belgium) (2009 :; Caumières, Philippe` → takes the part after `;`);
  flips `Last, First` and restores initials (`G` → `G.`).
- `authorFromTitle()`: when the Author column is empty (common for edited volumes), takes the first name after
  `edited by` / `hrsg. von` / `sous la direction de` in the title's responsibility statement.
- Known unfixable: some publisher records (e.g. transcript Verlag) append the authors to the title with no ` / `;
  these display as-is.

## Merge and ordering (`mergeFormats()`)

- Dedup keys: `isbn:<isbn>` **and** `ta:<lowercased title+subtitle+author surname, non-word chars removed>`. This
  catches the same book across print/electronic, and duplicate ebook records with no ISBN or different headings.
  A merged record gets `formats: ["print","electronic"]` and `links` per format; it borrows the ISBN/covers if it
  lacked them.
- Ordering: if a `Date` column exists → newest first across both formats. Otherwise → sort each format by MMS ID
  descending (higher = newer bib record; compare by length, then string) and interleave print/electronic.
  The MMS ordering misses ebooks recently activated on old bib records, so **adding date columns to the reports is
  the preferred fix** (Portfolio Activation Date for electronic, Receiving Date for print), ideally with a recent-date
  filter.
- `max_items` (default 40) is applied after the merge.
- If any feed for a subject fails, the previous `<subject>.json` is kept (never publish half a list). Exit code 1 on
  any error, so cron emails.

## Cover check (`checkCovers()`)

- For an unknown ISBN, Syndetics returns a **generic grey book icon** (HTTP 200, JPEG, 71×100 / 143×200 / 286×400 at
  SC/MC/LC), not the 1×1 the widget filters, and the browser can't read cross-origin pixels to tell. So the build
  script fetches each item's Syndetics URL once, and if the bytes' md5 is in `syndetics_generic_md5` (or the image is
  <20px) it removes the Syndetics URL; the card falls back to Open Library, then the placeholder.
- Cache: `cover-cache.json` (private dir; dev: `build/`), by ISBN, `ok` 30 days / `none` 7 days, pruned at 90 days.
  Runs after the merge, so only `max_items` per subject are checked; batches of 8 with curl_multi.
- Fails open: any non-200/network error leaves the URL in and is retried next run. `check_covers => false` disables it.
- If Syndetics changes its icon, the md5 list goes stale and grey icons reappear: re-fetch an unknown ISBN
  (e.g. 9780226000000) at SC/MC/LC and update the hashes.

## JSON output shape

```json
{ "subject": "Africana Studies", "generated": "ISO-8601", "count": 40,
  "items": [ { "title": "", "subtitle": "", "author": "", "isbn": "", "mms": "", "url": "",
               "covers": ["syndetics…", "openlibrary…"], "area": "Philosophy (General)",
               "formats": ["print","electronic"], "links": {"print": "…", "electronic": "…"} } ] }
```

## Widget (newbooks-widget.js)

- Auto-inits every `.newbooks[data-src]`; `window.NewBooksWidget.init()` re-scans.
- Options: `data-src` (URL or `#id` of a JSON `<script>`), `data-heading`, `data-format` (all|print|electronic),
  `data-limit`, `data-hide-missing="true"`, `data-autoplay` (seconds; adds a pause button; disabled under
  prefers-reduced-motion), `data-more-url`.
- Theming: CSS vars on `.newbooks` — `--nbw-accent`, `--nbw-card-width`, `--nbw-gap`, `--nbw-text`, `--nbw-muted`.
- CSS scroll-snap track, prev/next buttons, keyboard-focusable track, link text includes "(opens in new tab)".
- **Bugs already fixed — don't reintroduce:**
  1. Cover `<img>` must be **in the DOM** before its src loads. `loading="lazy"` on a detached `new Image()` never
     fetches. The img is appended inside `.nbw-cover`, hidden under the placeholder until onload.
  2. Treat images < 20px as "no cover" (Syndetics 1×1), then try the next URL.
  3. `.nbw-item` needs `min-width:0; max-width:var(--nbw-card-width)`, or a long `nowrap` author stretches the card.
  4. `.nbw-link` needs `position:relative`, or the absolutely positioned `.nbw-sr` text escapes the scroll track and
     makes the page scroll sideways.
  5. The header comment writes `<\/script>` so the file can be pasted inline (e.g. LibGuides).

## Bluehost deployment

- Shared hosting with cPanel; Terminal (SSH) under Advanced. The home folder is often `/home1/…` or `/home2/…`;
  check with `echo $HOME`.
- Needs PHP ≥ 8.0 CLI (uses `str_contains`, arrow functions) plus the curl, dom and mbstring extensions; intl optional.
  If `php -v` is 7.x, use `/opt/cpanel/ea-php8x/root/usr/bin/php`.
- Deploy: `./scripts/package.sh`, upload the private zip to `$HOME` and the public zip to `public_html`, extract.
  Then create config.php with `alma_api_key` (subjects.md comes in the zip).
- Cron (cPanel → Cron Jobs, once daily, set Cron Email):
  `/usr/local/bin/php /homeN/USER/newbooks/build_newbooks.php`
- Manual test: `php ~/newbooks/build_newbooks.php && cat ~/newbooks/newbooks.log`
- If Alma returns 401/403: check the API key's IP restrictions in the Ex Libris Developer Network; add Bluehost's
  shared IP.
- If covers work in demo.html but not on the live page: ask Syndetics to authorize that page's domain.
- `.htaccess` allows any origin (`*`); tighten it to the library site's origin when known.
- Cache-busting after a widget update: `newbooks-widget.js?v=2`.

## Testing locally

PHP 8.6 is installed via Homebrew on this Mac. Dev files (no secrets, committed):
- `dev/config.dev.php`: real run with subjects.md and the key in `~/.newbooks-secrets/alma_api_key` (user runs this one), writes `build/out/`.
- `dev/config.fixtures.php` + `dev/fixtures/*.xml`: offline run with sample Alma XML (merge, accents, author-from-title, no-ISBN).
- `dev/preview.html`: subject picker over `build/out/index.json`. Serve with `php -S localhost:8000 -t .`
  (`.claude/launch.json` → `newbooks-preview`), open `/dev/preview.html`.
- Syndetics serves covers to localhost (and to plain server requests, no referer needed).
- Homebrew PHP needed `brew postinstall openssl@4` to create its cert.pem link; without it PHP HTTPS fails locally.


```bash
# Parse the scrubbed list (no network, keys masked):
php server/build_newbooks.php --check "--reports=alma-reports/#API CALLS.md"
# Feeds can be local XML file paths (no pagination for files). Set 'feeds' => [...] in the test config
# to override subjects.md.
# CI build locally: scripts/ci-build.sh build/data build/site <config>
cp server/config.sample.php /tmp/config.php   # edit: output_dir => /tmp/out, feeds => local XML samples
php server/build_newbooks.php /tmp/config.php; echo "exit=$?"
php -r '$d=json_decode(file_get_contents("/tmp/out/africana.json"),true); foreach($d["items"] as $i) echo implode("+",$i["formats"])," | ",$i["title"]," | ",$i["author"],"\n";'
node --check public/newbooks/newbooks-widget.js
./scripts/package.sh && unzip -l build/newbooks-private.zip   # must not contain config.php
```
To preview: paste the generated JSON into `demo/demo.html`'s `<script type="application/json" id="demo-data">` and open
it in a normal browser. Claude's in-app file preview blocks outside images, so covers won't show there.

## Open items

- [ ] Add date columns (+ recent-date filter) to both Analytics reports, then confirm the date sort.
- [ ] The "Africana Studies" samples contain philosophy (B–BD) titles; check that report's subject filter.
- [ ] About ⅓ of ebook rows have no valid ISBN, so they show placeholders. Decide: `require_isbn => true` or `data-hide-missing`.
- [ ] Ask Syndetics to authorize the production domain(s).
- [ ] Tighten `Access-Control-Allow-Origin` once the embed domain is known.
- [x] Subject list: 36 subjects in server/subjects.md (keyless, limit=1000).
- [x] Live on GitHub Pages (Dec 16 2026): repo Boatwright-Library/boatwrightlib-newbooks-app (public, org secret
      ALMA_API_KEY shared with it). Site: https://boatwright-library.github.io/boatwrightlib-newbooks-app/newbooks/<slug>.json
      First full run ~10 min; with cover cache ~8 min (mostly Alma Analytics time). All 36 subjects, 40 items each.
- [ ] Reports have no date column yet → MMS-ID ordering. Adding dates + a recent-date filter also speeds up runs.
- Pushing: the local git CLI has no GitHub credentials; the user pushes with GitHub Desktop.
