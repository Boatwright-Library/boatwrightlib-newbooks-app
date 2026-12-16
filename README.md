# New Books widget (Alma Analytics → GitHub Pages → LibGuides)

A carousel of newly acquired print and electronic books, with covers, for LibGuides and other library pages.
A daily job reads Alma Analytics reports and publishes one static JSON file per subject. The widget reads those
files, so **the Alma API key never reaches the browser**.

The daily job normally runs on **GitHub Actions** and publishes to **GitHub Pages**. The same script also runs on
any PHP host with cron (e.g. Bluehost); see [Hosting on Bluehost instead](#hosting-on-bluehost-instead).

## What's in this repo

```
server/
  subjects.md          the subject list: "## Subject", then Print/Electronic report URLs (NO keys)
  build_newbooks.php   the build: fetch reports, clean, merge, check covers, write JSON
  config.sample.php    settings template, for self-hosting only
public/newbooks/
  newbooks-widget.js   the carousel (no dependencies)
.github/workflows/build-newbooks.yml   the daily GitHub Actions job
ci/config.ci.php       settings for that job (no secrets)
scripts/ci-build.sh    build + assemble the Pages site (used by the job; runnable locally)
scripts/package.sh     upload zips for self-hosting
dev/                   local test config, sample reports, preview page
demo/demo.html         the widget with inline sample data
```

## Keeping the API key safe

There is one Alma API key (Analytics, read-only). It is stored in exactly one place:
the **`ALMA_API_KEY` repository secret** on GitHub (or `config.php` if self-hosting).

- **Not in the subject list.** `subjects.md` has report URLs without `apikey=`. The script sends the key in an
  `Authorization` header, so it doesn't appear in URLs.
- **Not in logs.** GitHub hides secret values in job logs, and the script masks the key too.
- **Not in the published site.** `ci-build.sh` refuses to publish if the key, or anything that looks like a key,
  shows up in the output.
- **Not in git.** `config.php`, `reports*.md` and `alma-reports/` are in `.gitignore`, and the
  `.githooks/pre-commit` hook refuses commits containing them or anything key-like.
  Turn the hook on once per clone: `git config core.hooksPath .githooks`

GitHub's servers don't have fixed IP addresses, so the key can't be limited to one IP. Make sure it's an
**Analytics read-only** key, so that even a leaked key can only read reports.
If the key is ever exposed, **generate a new one in the Ex Libris Developer Network** and update the secret.

## Setup on GitHub (one time)

1. **Push this repo to GitHub**, ideally under a library or UR organization rather than a personal account.
   On the free plan, GitHub Pages needs the repo to be **public**. That's fine: nothing in it is secret.
2. **Add the key:** repo **Settings → Secrets and variables → Actions → New repository secret**.
   Name: `ALMA_API_KEY`. Value: the key. (You can't view it again afterwards, only replace it.)
3. **Turn on Pages:** **Settings → Pages → Build and deployment → Source: GitHub Actions**.
4. **Run it:** **Actions → Build new books → Run workflow**. It takes a few minutes the first time
   (each cover is checked once). The run summary shows the site address, which looks like
   `https://<owner>.github.io/<repo>/`. Check `https://<owner>.github.io/<repo>/newbooks/index.json`.

After that it runs every morning (about 5:15 a.m. Eastern; GitHub sometimes starts scheduled jobs a little late),
and again whenever you push a change to the code or the subject list.

**If something fails**, GitHub emails you (Settings → Notifications on your account controls this). Open the run in
the **Actions** tab: the **Build** step shows which subject failed and why. Failed subjects keep their previous
list, so the widgets never go blank.

**Where the data lives between runs:** the `newbooks-data` branch holds the last published JSON and the cover
cache. The job creates and updates it; don't edit it by hand.

**Inactivity:** in a public repo, GitHub pauses scheduled jobs after 60 days with no repository activity, and emails
you first. The daily data commit usually keeps it active; if it ever pauses, click **Enable workflow** in the
Actions tab.

## Embedding in LibGuides

Use a **Media / Widget** asset (Add / Reorder → Media / Widget → Embed Code), not a Rich Text box, which may
strip the script:

```html
<div class="newbooks"
     data-src="https://<owner>.github.io/<repo>/newbooks/finance.json"
     data-heading="New in Finance"></div>
<script src="https://<owner>.github.io/<repo>/newbooks/newbooks-widget.js" defer></script>
```

Change the file name (`finance.json`) for each guide. `php server/build_newbooks.php --check` lists every file
name. Each asset is saved to the Asset library, so other guides can **Reuse Existing Content** instead of pasting
again. Ask Syndetics to authorize your LibGuides domain so covers appear.

### Widget options (data- attributes)
| Attribute | Example | Effect |
|---|---|---|
| `data-format` | `electronic` | Only print or only ebooks |
| `data-limit` | `20` | Cap the number of books |
| `data-hide-missing` | `true` | Drop books with no cover found |
| `data-autoplay` | `6` | Auto-advance every 6 s (adds a pause button; off for reduced-motion users) |
| `data-more-url` | `https://…` | "See all new books" link |
| `data-heading-level` | `3` or `none` | Heading level (default 2). Use `3` under a LibGuides box title, or `none` to drop the visible heading (the list keeps its name for screen readers) |
| `data-new-tab` | `false` | Open books in the same tab (default: new tab, marked with an icon and screen-reader text) |

Colors: `.newbooks { --nbw-accent: #003a70; --nbw-card-width: 140px; }` in your own CSS.

## The subject list (server/subjects.md)

```
## Art and Art History

Print: https://api-na.hosted.exlibrisgroup.com/almaws/v1/analytics/reports?path=...Art%20Print&limit=1000&col_names=true

Electronic: https://api-na.hosted.exlibrisgroup.com/almaws/v1/analytics/reports?path=...Art%20Electronic&limit=1000&col_names=true
```
- Each `##` heading is one carousel. Its file name comes from the heading: "Art and Art History" →
  `art-and-art-history.json`. The heading is also the widget's default title.
- **Leave `apikey=` off the URLs.** Copy a report URL from Alma and delete the `&apikey=…` part.
- `Print:` / `Electronic:` labels are optional if the report path ends in "Print" or "Electronic".
- **Adding a subject:** add a section, commit, push. The job runs on the push and the new file appears.
  Renaming a heading changes its file name, so update any embed that uses the old one.

## Testing on your own computer

Needs PHP 8+ (`brew install php` on a Mac).
```bash
php server/build_newbooks.php --check                       # parse subjects.md (no network)
php server/build_newbooks.php dev/config.fixtures.php       # offline build from sample reports
php -S localhost:8000 -t .                                  # then open http://localhost:8000/dev/preview.html
```
For a real run, put the key on one line in `~/.newbooks-secrets/alma_api_key` (`chmod 600`; outside the repo), then
`php server/build_newbooks.php dev/config.dev.php`. Output goes to `build/out/`.
If your key is restricted to an IP address, Alma will refuse requests from your computer.

## Hosting on Bluehost instead

1. `./scripts/package.sh` makes `build/newbooks-private.zip` and `build/newbooks-public.zip` (no keys in either).
2. cPanel → File Manager: extract the private zip in your **home folder** (→ `~/newbooks/`, outside `public_html`)
   and the public zip **inside `public_html`** (→ `~/public_html/newbooks/`).
3. cPanel → Terminal:
   ```bash
   cd ~/newbooks && cp config.sample.php config.php && chmod 600 config.php
   nano config.php     # alma_api_key, and output_dir = <echo $HOME>/public_html/newbooks
   php build_newbooks.php --check && php build_newbooks.php; echo "exit=$?"
   ```
4. cPanel → Cron Jobs, daily: `15 5 * * * /usr/local/bin/php /home/<you>/newbooks/build_newbooks.php`,
   with your email in "Cron Email" (the script prints only errors).

Here the key *can* be limited to Bluehost's IP. Re-uploading the zips never overwrites `config.php`.

## Troubleshooting
| Symptom | Fix |
|---|---|
| `Add the ALMA_API_KEY repository secret` | Step 2 of the GitHub setup. |
| `HTTP 400/401/403 ... UNAUTHORIZED` | Wrong key, a key without Analytics read access, or (self-hosting) an IP restriction. |
| `Alma error: ... path` | The report path doesn't match Analytics exactly (spaces and capitals count). |
| `--check` warning "can't tell if this is Print or Electronic" | Start the line with `Print:` or `Electronic:`. |
| Covers show in the preview but not on LibGuides | Ask Syndetics to authorize the LibGuides domain. |
| Widget says "unavailable" | Open the JSON URL directly. A 404 means the job hasn't published that subject yet. |

## Alma report tips
- **Add a date column** (Physical Items → Receiving Date for print, Portfolio → Activation Date for electronic).
  Any column whose heading contains "Date" is used to sort newest first. Without one, the script uses the MMS ID as a
  stand-in, which misses ebooks recently activated on old bib records.
- Columns are found by **heading**, not position. The script needs Title (Complete), MMS Id, and an ISBN column;
  Author and Group1 are optional.
- About a third of the ebook rows have no valid ISBN, so they get a text placeholder. To drop them, add
  `data-hide-missing="true"` to the widget.

## License
GPL-3.0. See `LICENSE`.
