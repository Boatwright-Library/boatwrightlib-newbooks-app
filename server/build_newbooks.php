<?php
/**
 * build_newbooks.php — run daily by cron.
 *
 * Fetches the print and electronic Alma Analytics reports for each subject, merges them, adds cover
 * URLs and catalog links, and writes one public JSON file per subject (plus index.json listing the
 * subjects). API keys never leave the server.
 *
 * Files:
 *   subjects.md  the subject list: "## Subject" headings, then "Print: URL" / "Electronic: URL" lines.
 *                No keys; safe to commit. (A URL may carry its own apikey=, but then the file is secret.)
 *   config.php   settings, including the Alma API key (SECRET). On GitHub Actions the key comes from the
 *                ALMA_API_KEY secret instead; see ci/config.ci.php.
 *
 * Usage:  php build_newbooks.php [/path/to/config.php] [--reports=/path/to/subjects.md]
 *         php build_newbooks.php --check     list the subjects found, keys masked; no network, no files written
 * Cron:   15 5 * * * /usr/local/bin/php /home/YOURUSER/newbooks/build_newbooks.php
 */

if (PHP_SAPI !== 'cli') {               // never runnable from a browser
    http_response_code(403);
    exit;
}

// Values that must never appear in a log line or cron email (filled as keys are loaded).
$GLOBALS['NB_SECRETS'] = [];

$checkOnly = false;
$reportsArg = null;
$configPath = __DIR__ . '/config.php';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--check') $checkOnly = true;
    elseif (str_starts_with($arg, '--reports=')) $reportsArg = substr($arg, 10);
    else $configPath = $arg;
}

if (is_file($configPath)) {
    $cfg = require $configPath;
} elseif ($checkOnly) {
    $cfg = [];                           // --check works before config.php exists
} else {
    fwrite(STDERR, "Config not found: $configPath\nCopy config.sample.php to config.php and fill it in.\n");
    exit(1);
}
$cfg += [
    'alma_api_key' => '', 'alma_base' => 'https://api-na.hosted.exlibrisgroup.com',
    'max_items' => 40, 'require_isbn' => false, 'syndetics_client' => '',
    'record_url' => '', 'timeout' => 60, 'log_file' => null, 'output_dir' => '',
    'timezone' => 'America/New_York',
    'reports_file' => __DIR__ . '/subjects.md',
    'check_covers' => true, 'cover_cache' => __DIR__ . '/cover-cache.json',
    // md5 of Syndetics' generic "no cover" icon at SC / MC / LC sizes (checked Dec 2026).
    'syndetics_generic_md5' => ['b13e33c0262a3a1f21dd20b826710cbc', '798f904eabf783405079eaf699414801', '821d0d442dbee0f51f4c803e8e9fc87a'],
];
if ($reportsArg !== null) $cfg['reports_file'] = $reportsArg;
// The shared key may also come from the environment instead of config.php.
if ($cfg['alma_api_key'] === '' && getenv('ALMA_API_KEY')) $cfg['alma_api_key'] = getenv('ALMA_API_KEY');
if ($cfg['alma_api_key'] !== '') $GLOBALS['NB_SECRETS'][] = $cfg['alma_api_key'];
date_default_timezone_set($cfg['timezone']);
if ($checkOnly) $cfg['log_file'] = null;   // --check prints to the screen only

// Where the subject list comes from: inline 'feeds' in config (used by tests), else subjects.md.
$warnings = [];
$source = '';
if (isset($cfg['feeds'])) {
    $source = $configPath;
} elseif (is_file($cfg['reports_file'])) {
    $source = $cfg['reports_file'];
    try {
        [$cfg['feeds'], $warnings] = parseReportsFile($cfg['reports_file']);
    } catch (Throwable $e) {
        logMsg($cfg, 'ERROR ' . $e->getMessage());
        exit(1);
    }
} else {
    logMsg($cfg, "ERROR subject list not found: {$cfg['reports_file']}");
    exit(1);
}
if (!$checkOnly) foreach ($warnings as $w) logMsg($cfg, "WARNING $w");
if (!is_array($cfg['feeds']) || !$cfg['feeds']) {
    logMsg($cfg, "ERROR no subjects found in $source");
    exit(1);
}

if ($checkOnly) exit(printCheck($cfg['feeds'], $source, $warnings, $cfg));

if ($cfg['output_dir'] === '') {
    logMsg($cfg, 'ERROR output_dir is not set in config.php');
    exit(1);
}

$errors = 0;
$index  = [];
$coverCache = loadCoverCache($cfg);

if (!is_dir($cfg['output_dir']) && !mkdir($cfg['output_dir'], 0755, true)) {
    logMsg($cfg, "ERROR cannot create output dir {$cfg['output_dir']}");
    exit(1);
}

foreach ($cfg['feeds'] as $slug => $feed) {
    $slug = preg_replace('/[^a-z0-9_-]/i', '', $slug);
    $byFormat = [];
    $failed = false;

    foreach (['print', 'electronic'] as $format) {
        if (empty($feed[$format])) continue;
        try {
            $rows = fetchReport(reportUrl($feed[$format], $cfg), $cfg);
            $byFormat[$format] = array_values(array_filter(array_map(
                fn($r) => normalizeRow($r, $format, $cfg),
                $rows
            )));
            logMsg($cfg, sprintf('%s/%s: %d rows', $slug, $format, count($rows)));
        } catch (Throwable $e) {
            $failed = true;
            $errors++;
            logMsg($cfg, "ERROR $slug/$format: " . $e->getMessage());
        }
    }

    $outFile = $cfg['output_dir'] . "/$slug.json";

    // If any feed for this subject failed, keep yesterday's file rather than publish half a list.
    if ($failed) {
        logMsg($cfg, "$slug: keeping previous file" . (is_file($outFile) ? '' : ' (none exists yet)'));
        if (is_file($outFile)) $index[$slug] = $feed['label'] ?? $slug;
        continue;
    }

    $items = mergeFormats($byFormat, (int)$cfg['max_items']);
    $items = checkCovers($items, $cfg, $coverCache);

    $payload = [
        'subject'   => $feed['label'] ?? $slug,
        'generated' => date('c'),
        'count'     => count($items),
        'items'     => $items,
    ];
    try {
        writeAtomic($outFile, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $index[$slug] = $feed['label'] ?? $slug;
        logMsg($cfg, "$slug: wrote " . count($items) . ' items');
    } catch (Throwable $e) {
        $errors++;
        logMsg($cfg, "ERROR $slug: " . $e->getMessage());
        if (is_file($outFile)) $index[$slug] = $feed['label'] ?? $slug;
    }
}

try {
    writeAtomic(
        $cfg['output_dir'] . '/index.json',
        json_encode(['generated' => date('c'), 'subjects' => $index], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
} catch (Throwable $e) {
    $errors++;
    logMsg($cfg, 'ERROR index.json: ' . $e->getMessage());
}

saveCoverCache($cfg, $coverCache);
exit($errors ? 1 : 0);


/* ------------------------------------------------------------------ */

/**
 * Turn a feed entry into something fetchReport() can read:
 *   - an Alma Analytics report path ("/shared/University of Richmond 01URICH_INST/Reports/...") → API URL
 *   - a full API URL (kept as-is; the key is sent in a header, so the URL doesn't need apikey=)
 *   - a local XML file, for testing
 */
function reportUrl(string $feed, array $cfg): string
{
    $feed = trim($feed);
    if (preg_match('#^https?://#i', $feed) || is_file($feed)) return $feed;
    return rtrim($cfg['alma_base'], '/') . '/almaws/v1/analytics/reports?' . http_build_query([
        'path' => $feed, 'limit' => 1000, 'col_names' => 'true',
    ], '', '&', PHP_QUERY_RFC3986);
}

/* ------------------------------------------------------------------ */

/**
 * Read the subject list (subjects.md):
 *
 *   ## Africana Studies
 *   Print: https://api-na.hosted.exlibrisgroup.com/almaws/v1/analytics/reports?path=...&apikey=...
 *   Electronic: https://...
 *
 * A "## heading" starts a subject; its slug (file name) comes from the heading: "Art and Art History" -> art-and-art-history.
 * A URL line may start with "Print:" or "Electronic:"; if it doesn't, the format is taken from the end of the report
 * path ("... Print" / "... Electronic"). A single "#" line is a title and is ignored, as is any other text.
 * Returns [feeds, warnings]. Every apikey found is added to the redaction list.
 */
function parseReportsFile(string $path): array
{
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) throw new RuntimeException("Cannot read report list $path");

    $feeds = [];
    $warn = [];
    $slug = null;
    foreach ($lines as $n => $line) {
        $line = trim($line);
        $ln = 'line ' . ($n + 1);
        if ($line === '') continue;

        if (preg_match('/^#{2,}\s*(.+?)\s*#*$/u', $line, $m)) {              // "## Subject"
            $label = $m[1];
            $slug = slugify($label);
            if ($slug === '') { $warn[] = "$ln: heading has no usable name"; $slug = null; continue; }
            if (isset($feeds[$slug])) $warn[] = "$ln: \"$label\" appears twice; its reports are combined";
            $feeds[$slug] = ($feeds[$slug] ?? []) + ['label' => $label];
            continue;
        }
        if ($line[0] === '#') continue;                                       // "# Title"

        if (!preg_match('#https?://[^\s<>"\')]+#i', $line, $m)) continue;     // notes, blank-ish lines
        $url = $m[0];
        if ($slug === null) { $warn[] = "$ln: URL before any ## heading; skipped"; continue; }
        foreach (apiKeysIn($url) as $k) if (!isPlaceholderKey($k)) $GLOBALS['NB_SECRETS'][] = $k;

        $format = null;
        if (preg_match('/^\W*(print|electronic|e-?books?|online)\b/i', $line, $f)) {
            $format = strtolower($f[1]) === 'print' ? 'print' : 'electronic';
        } else {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
            $p = trim((string)($q['path'] ?? ''));
            if (preg_match('/\bprint$/i', $p)) $format = 'print';
            elseif (preg_match('/\b(electronic|e-?books?|online)$/i', $p)) $format = 'electronic';
        }
        if ($format === null) { $warn[] = "$ln: can't tell if this is Print or Electronic (add \"Print:\" or \"Electronic:\"); skipped"; continue; }
        if (isset($feeds[$slug][$format])) $warn[] = "$ln: second $format report for \"{$feeds[$slug]['label']}\"; using this one";
        $feeds[$slug][$format] = $url;
    }

    foreach ($feeds as $s => $f) {
        if (empty($f['print']) && empty($f['electronic'])) {
            $warn[] = "\"{$f['label']}\" has no report URLs; skipped";
            unset($feeds[$s]);
        }
    }
    return [$feeds, $warn];
}

/** "Latin American & Iberian Studies" -> "latin-american-iberian-studies" */
function slugify(string $s): string
{
    $s = strtolower(str_replace('&', ' ', $s));
    if (function_exists('iconv')) $s = (string)@iconv('UTF-8', 'ASCII//TRANSLIT', $s);
    return trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}

/** apikey= values in a URL. */
function apiKeysIn(string $url): array
{
    preg_match_all('/[?&]apikey=([^&#\s]*)/i', $url, $m);
    return array_map('urldecode', $m[1]);
}

/** "XXX", "YOUR_KEY", "" and the like: a scrubbed copy, not a real key. */
function isPlaceholderKey(string $k): bool
{
    return $k === '' || preg_match('/^(x+|your[_-]?key|key|apikey|redacted|\*+|\.+)$/i', $k) === 1;
}

/** --check: show what was found, with keys masked. No network calls, no files written. Returns the exit code. */
function printCheck(array $feeds, string $source, array $warnings, array $cfg): int
{
    $keys = [];
    $problems = 0;
    echo "Report list: $source\n\n";
    foreach ($warnings as $w) echo "WARNING $w\n";
    if ($warnings) echo "\n";
    printf("%-42s %-40s %-10s %-10s\n", 'File (subject.json)', 'Label', 'Print', 'Electronic');
    foreach ($feeds as $slug => $f) {
        $cells = [];
        foreach (['print', 'electronic'] as $fmt) {
            if (empty($f[$fmt])) { $cells[] = '-'; continue; }
            $k = apiKeysIn($f[$fmt]);
            if (!$k && preg_match('#^https?://#i', $f[$fmt])) {
                $cells[] = $cfg['alma_api_key'] !== '' ? 'shared key' : 'NO KEY';
                if ($cfg['alma_api_key'] === '') $problems++;
            } elseif ($k && isPlaceholderKey($k[0])) {
                $cells[] = 'XXX key';
                $problems++;
            } else {
                $cells[] = 'key ok';
                if ($k) $keys[$k[0]] = true;
            }
        }
        printf("%-42s %-40s %-10s %-10s\n", "$slug.json", mb_strimwidth($f['label'] ?? $slug, 0, 40, '…'), $cells[0], $cells[1]);
    }
    printf("\n%d subjects, %d distinct API keys.\n", count($feeds), count($keys));
    if ($problems) echo "$problems report(s) have a placeholder or missing key; those subjects will fail until the real key is in.\n";
    if ($warnings) echo count($warnings) . " warning(s) above.\n";
    return ($problems || $warnings) ? 1 : 0;
}

/**
 * Syndetics answers an unknown ISBN with a generic grey book icon (not a 1x1 image), which the browser can't tell
 * from a real cover. Check each Syndetics URL once from the server and drop it if it's that icon, so the card falls
 * back to Open Library or the text placeholder. Results are cached by ISBN (found: 30 days, missing: 7 days).
 * Network trouble never removes a cover: an unchecked URL is kept as-is.
 */
function checkCovers(array $items, array $cfg, array &$cache): array
{
    if (empty($cfg['check_covers'])) return $items;
    $generic = array_flip($cfg['syndetics_generic_md5']);
    $now = time();
    $fresh = fn($c) => isset($c['s'], $c['t']) && ($now - $c['t']) < ($c['s'] === 'ok' ? 30 : 7) * 86400;

    // Which Syndetics URLs need a (re)check?
    $todo = [];
    foreach ($items as $it) {
        $u = $it['covers'][0] ?? '';
        if ($it['isbn'] && str_contains($u, 'syndetics.com') && !$fresh($cache[$it['isbn']] ?? [])) $todo[$it['isbn']] = $u;
    }

    // Fetch them a few at a time.
    foreach (array_chunk($todo, 8, true) as $batch) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($batch as $isbn => $u) {
            $ch = curl_init($u);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'NewBooksWidget/1.0',
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$isbn] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $status === CURLM_OK);

        foreach ($handles as $isbn => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            if ($code !== 200 || !is_string($body) || $body === '') continue;     // unknown: keep the URL, retry next run
            $size = @getimagesizefromstring($body);
            $missing = isset($generic[md5($body)]) || !$size || $size[0] < 20 || $size[1] < 20;
            $cache[$isbn] = ['s' => $missing ? 'none' : 'ok', 't' => $now];
        }
        curl_multi_close($mh);
    }

    foreach ($items as &$it) {
        if ($it['isbn'] && (($cache[$it['isbn']]['s'] ?? '') === 'none')) {
            $it['covers'] = array_values(array_filter($it['covers'], fn($u) => !str_contains($u, 'syndetics.com')));
        }
    }
    unset($it);
    return $items;
}

function loadCoverCache(array $cfg): array
{
    if (empty($cfg['check_covers']) || !is_file($cfg['cover_cache'])) return [];
    $c = json_decode((string)@file_get_contents($cfg['cover_cache']), true);
    return is_array($c) ? $c : [];
}

function saveCoverCache(array $cfg, array $cache): void
{
    if (empty($cfg['check_covers'])) return;
    $cutoff = time() - 90 * 86400;                                              // forget ISBNs not seen for 90 days
    $cache = array_filter($cache, fn($c) => ($c['t'] ?? 0) > $cutoff);
    try {
        writeAtomic($cfg['cover_cache'], json_encode($cache, JSON_UNESCAPED_SLASHES));
    } catch (Throwable $e) {
        logMsg($cfg, 'WARNING could not save cover cache: ' . $e->getMessage());
    }
}

/**
 * Fetch an Alma Analytics report, following ResumptionToken pages.
 * Returns a list of rows, each an array keyed by column heading ("Author", "MMS Id", "ISBN", ...).
 */
function fetchReport(string $url, array $cfg): array
{
    $rows = [];
    $headings = null;   // Alma only sends the schema on the first page
    $token = null;
    $pageUrl = $url;

    for ($page = 0; $page < 20; $page++) {
        $xml = httpGet($pageUrl, $cfg);

        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('Response was not valid XML');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('rs', 'urn:schemas-microsoft-com:xml-analysis:rowset');
        $xp->registerNamespace('xsd', 'http://www.w3.org/2001/XMLSchema');
        $xp->registerNamespace('saw', 'urn:saw-sql');

        if ($xp->query('//errorsExist[.="true"]')->length) {
            $msg = $xp->evaluate('string(//errorMessage)');
            throw new RuntimeException('Alma error: ' . ($msg ?: 'unknown'));
        }
        if (!$xp->query('//QueryResult')->length) {
            throw new RuntimeException('Unexpected response (no QueryResult)');
        }

        if ($headings === null) {
            $headings = [];
            foreach ($xp->query('//xsd:element[@name]') as $el) {
                $headings[$el->getAttribute('name')] = canonicalHeading($el->getAttributeNS('urn:saw-sql', 'columnHeading'));
            }
        }

        foreach ($xp->query('//rs:Row') as $rowEl) {
            $row = [];
            foreach ($rowEl->childNodes as $c) {
                if ($c->nodeType !== XML_ELEMENT_NODE) continue;
                $key = $headings[$c->localName] ?? $c->localName;
                $row[$key] = fixText($c->textContent);
            }
            $rows[] = $row;
        }

        $token = $token ?? (trim($xp->evaluate('string(//QueryResult/ResumptionToken)')) ?: null);
        $finished = strtolower(trim($xp->evaluate('string(//QueryResult/IsFinished)'))) === 'true';
        if ($finished || !$token) break;
        if (!preg_match('#^https?://#i', $url)) break;   // local test file: no further pages

        $pageUrl = withToken($url, $token);
    }
    return $rows;
}

/** Map Alma's column headings to stable names the rest of the script uses. */
function canonicalHeading(string $h): string
{
    $h = trim($h);
    $l = strtolower($h);
    if (str_contains($l, 'isbn'))                    return 'ISBN';      // your CASE(...) ISBN formula
    if ($l === 'title (complete)' || $l === 'title') return 'Title';
    if ($l === 'mms id')                             return 'MMS';
    if ($l === 'author' || $l === 'author (contributor)') return 'Author';
    if ($l === 'resource type')                      return 'Type';
    if (str_starts_with($l, 'group1'))               return 'Subject';
    if (str_contains($l, 'date'))                    return 'Date';      // e.g. Receiving Date, Portfolio Activation Date
    return $h;
}

/** Turn one Alma row into a widget record, or null to skip it. */
function normalizeRow(array $r, string $format, array $cfg): ?array
{
    $mms = preg_replace('/\D/', '', $r['MMS'] ?? '');
    $rawTitle = $r['Title'] ?? '';
    if ($rawTitle === '' || $mms === '') return null;

    [$title, $subtitle] = cleanTitle($rawTitle);
    $author = cleanAuthor($r['Author'] ?? '');
    if ($author === '') $author = authorFromTitle($rawTitle);
    $isbn = cleanIsbn($r['ISBN'] ?? '');
    if ($cfg['require_isbn'] && !$isbn) return null;

    $covers = [];
    if ($isbn) {
        if ($cfg['syndetics_client'] !== '') {
            $covers[] = 'https://secure.syndetics.com/index.aspx?isbn=' . $isbn . '/MC.GIF&client=' . rawurlencode($cfg['syndetics_client']);
        }
        $covers[] = 'https://covers.openlibrary.org/b/isbn/' . $isbn . '-M.jpg?default=false';
    }

    $item = [
        'title'    => $title,
        'subtitle' => $subtitle,
        'author'   => $author,
        'isbn'     => $isbn,
        'mms'      => $mms,
        'format'   => $format,
        'url'      => $cfg['record_url'] ? str_replace('{MMS}', $mms, $cfg['record_url']) : '',
        'covers'   => $covers,
    ];
    if (!empty($r['Subject'])) $item['area'] = $r['Subject'];
    if (!empty($r['Date']))    $item['date'] = $r['Date'];
    return $item;
}

/** "Wittgenstein : the senses of use / Sandra Laugier ; ..." -> ["Wittgenstein", "The senses of use"] */
function cleanTitle(string $t): array
{
    $t = preg_replace('/\s*\[by\]\s.*$/iu', '', $t);              // "... [by] Francis E. Reilly."
    $t = preg_replace('/\s*\/\s+.*$/u', '', $t);               // drop statement of responsibility
    $t = preg_replace('/\s*\[(electronic resource|e-?book|online resource)\]/iu', '', $t); // drop GMDs
    $t = str_replace(['[', ']'], '', $t);                       // keep supplied text, lose the brackets
    $t = trim(preg_replace('/\s+/u', ' ', $t), " \t./:;,=");
    $parts = preg_split('/\s+:\s+/u', $t, 2);
    $title = trim($parts[0], " .:;,=");
    $sub   = isset($parts[1]) ? trim($parts[1], " .:;,=") : '';
    return [ucfirstU($title), $sub === '' ? '' : ucfirstU($sub)];
}

/** "Negri, Antonio, 1933-2023 author" -> "Antonio Negri" */
function cleanAuthor(string $a): string
{
    $a = preg_replace('#<p>.*?</p>#isu', '', $a);                                 // "<p>Name, University of X</p>" affiliations
    $a = strip_tags($a);
    if (preg_match('/\)\s*\(|\(\d{4}\s*:/u', $a)) {                               // conference heading, e.g. "Journées X Brussels, Belgium) (2009 :; Caumières, Philippe"
        $a = str_contains($a, ';') ? substr($a, strrpos($a, ';') + 1) : '';
    }
    $a = preg_replace('/\([^)]*\)/u', '', $a);                                    // (Philosopher), (ed.), (Paul Christopher)
    $a = preg_replace('/\b(approximately|active)\s*/iu', '', $a);
    $a = preg_replace('/,?\s*\b(author|auteur|autor|autora|verfasser|editor|editors|translator|compiler|contributor|issuing body|corporate author|illustrator)\b\.?/iu', '', $a);
    $a = preg_replace('/,?\s*\b\d{3,4}\s*-\s*(\d{3,4})?\.?/u', '', $a);           // life dates
    $a = preg_replace('/;.*$/u', '', $a);                                          // keep first name only
    $a = trim(preg_replace('/\s+/u', ' ', $a), " ,.;:");
    if (preg_match('/^([^,]+),\s*([^,]+)$/u', $a, $m)) {                          // "Last, First" -> "First Last"
        $first = trim($m[2]);
        if (preg_match('/\b\p{Lu}$/u', $first)) $first .= '.';                   // "G" -> "G."
        $a = $first . ' ' . trim($m[1]);
    }
    return $a;
}

/** No author column? Use the statement of responsibility: "... / edited by Anthony Julius, Malcolm Quinn" -> "Anthony Julius" */
function authorFromTitle(string $t): string
{
    if (!preg_match('#\s/\s*(.+)$#u', $t, $m)) return '';
    $r = preg_replace('/\[[^\]]*\]|\([^)]*\)/u', '', $m[1]);                    // [and four others], (red.), (Hg.)
    $r = preg_split('/\s*;\s*/u', $r)[0];
    $r = preg_replace('/^(edited|compiled|selected|translated)\s+(and\s+\w+\s+)?by\s+|^(hrsg\.|herausgegeben)\s+von\s+|^sous la direction de\s+|^ed\.\s+by\s+|^by\s+/iu', '', trim($r));
    $r = preg_split('/\s*(,|\band\b|&|\bund\b|\bet\b|\by\b|\be\b)\s*/u', $r)[0];
    $r = trim($r, " .,;:");
    return (mb_strlen($r) > 2 && mb_strlen($r) < 60) ? $r : '';
}

function cleanIsbn(string $s): string
{
    if (preg_match('/97[89][\d-]{10,14}/', $s, $m)) {
        $isbn = str_replace('-', '', $m[0]);
        if (strlen($isbn) === 13) return $isbn;
    }
    if (preg_match('/\b\d{9}[\dXx]\b/', $s, $m)) return strtoupper($m[0]);
    return '';
}

/**
 * Combine print and electronic lists. Titles held in both formats become one card with both formats.
 * If the reports include a date column, newest first; otherwise print and electronic alternate.
 */
function mergeFormats(array $byFormat, int $max): array
{
    $seen = [];
    $merged = [];
    $add = function (array $item) use (&$seen, &$merged) {
        // Match on ISBN, or on title+author when one copy has no ISBN.
        $keys = array_filter([
            $item['isbn'] ? 'isbn:' . $item['isbn'] : null,
            'ta:' . mb_strtolower(preg_replace('/\W+/u', '', $item['title'] . $item['subtitle'] . surname($item['author']))),
        ]);
        $hit = null;
        foreach ($keys as $k) if (isset($seen[$k])) { $hit = $seen[$k]; break; }
        if ($hit !== null) {
            $i = $hit;
            if (!$merged[$i]['isbn'] && $item['isbn']) {          // borrow the ISBN/covers if we lacked them
                $merged[$i]['isbn'] = $item['isbn'];
                $merged[$i]['covers'] = $item['covers'];
            }
            if (!in_array($item['format'], $merged[$i]['formats'], true)) {
                $merged[$i]['formats'][] = $item['format'];
                $merged[$i]['links'][$item['format']] = $item['url'];
            }
            return;
        }
        $item['formats'] = [$item['format']];
        $item['links'] = [$item['format'] => $item['url']];
        unset($item['format']);
        foreach ($keys as $k) $seen[$k] = count($merged);
        $merged[] = $item;
    };

    $print = $byFormat['print'] ?? [];
    $elec  = $byFormat['electronic'] ?? [];
    $hasDates = $print && $elec
        ? isset($print[0]['date'], $elec[0]['date'])
        : isset(($print ?: $elec)[0]['date']);

    if ($hasDates) {
        $all = array_merge($print, $elec);
        usort($all, fn($a, $b) => strtotime($b['date'] ?? '0') <=> strtotime($a['date'] ?? '0'));
        foreach ($all as $it) $add($it);
    } else {
        // No date column: newer Alma records have higher MMS IDs, so use that as "newest first".
        $byMms = fn($a, $b) => [strlen($b['mms']), $b['mms']] <=> [strlen($a['mms']), $a['mms']];
        usort($print, $byMms);
        usort($elec, $byMms);
        for ($i = 0, $n = max(count($print), count($elec)); $i < $n; $i++) {
            if (isset($print[$i])) $add($print[$i]);
            if (isset($elec[$i]))  $add($elec[$i]);
        }
    }
    return array_slice($merged, 0, $max);
}

function httpGet(string $url, array $cfg): string
{
    if (!preg_match('#^https?://#i', $url)) {           // local file, handy for testing
        $s = @file_get_contents($url);
        if ($s === false) throw new RuntimeException("Cannot read $url");
        return $s;
    }
    // Send the key as a header (Alma accepts "Authorization: apikey ...") so it stays out of URLs and logs.
    $headers = ['Accept: application/xml'];
    foreach (apiKeysIn($url) as $k) {
        if (isPlaceholderKey($k)) throw new RuntimeException('URL has a placeholder API key (XXX); use the real key');
    }
    if (!preg_match('/[?&]apikey=/i', $url)) {
        if ($cfg['alma_api_key'] === '') throw new RuntimeException('No API key: set alma_api_key in config.php (or the ALMA_API_KEY secret/environment variable)');
        $headers[] = 'Authorization: apikey ' . $cfg['alma_api_key'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,     // never forward the key to another host
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => (int)$cfg['timeout'],
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_USERAGENT      => 'NewBooksWidget/1.0',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    if ($body === false) throw new RuntimeException("Request failed: $err");
    if ($code !== 200)   throw new RuntimeException("HTTP $code: " . substr(trim(preg_replace('/\s+/', ' ', strip_tags($body))), 0, 300));
    return $body;
}

/** Build the next-page URL: same apikey/limit, token instead of path. */
function withToken(string $url, string $token): string
{
    $p = parse_url($url);
    parse_str($p['query'] ?? '', $q);
    unset($q['path'], $q['filter']);
    $q['token'] = $token;
    return $p['scheme'] . '://' . $p['host'] . $p['path'] . '?' . http_build_query($q);
}

function writeAtomic(string $file, string $data): void
{
    $tmp = $file . '.tmp' . getmypid();
    if (file_put_contents($tmp, $data) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException("Cannot write $file");
    }
    @chmod($file, 0644);
}

/** Mask API keys in anything written to the log or to cron email. */
function redact(string $s, string $key = ''): string
{
    foreach (array_filter(array_merge([$key], $GLOBALS['NB_SECRETS'] ?? [])) as $k) {
        $s = str_replace([$k, rawurlencode($k)], '***', $s);
    }
    return preg_replace('/(apikey[=\s]+)[^&\s"]+/i', '$1***', $s);
}

function surname(string $author): string
{
    $parts = preg_split('/\s+/u', trim($author));
    return end($parts) ?: '';
}

/**
 * Repair text Alma sometimes sends double-encoded: "criÌtica" -> "crítica".
 * (A decomposed accent's UTF-8 bytes were read as Latin-1.) Also tidies spaces.
 */
function fixText(string $s): string
{
    $s = preg_replace_callback('/[\x{00CC}\x{00CD}][\x{0080}-\x{00BF}]/u', function ($m) {
        $bytes = mb_convert_encoding($m[0], 'ISO-8859-1', 'UTF-8');
        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : $m[0];
    }, $s);
    if (class_exists('Normalizer')) $s = Normalizer::normalize($s, Normalizer::FORM_C);
    $s = str_replace('¯', '', $s);                           // stray macrons from romanization
    return trim(preg_replace('/\s+/u', ' ', $s));
}

function ucfirstU(string $s): string
{
    return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
}

function logMsg(array $cfg, string $msg): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . redact($msg, $cfg['alma_api_key'] ?? '') . "\n";
    $toStdout = ($cfg['log_file'] ?? '') === 'php://stdout';              // CI: everything to the job log, once
    if (str_contains($msg, 'ERROR') && !$toStdout) fwrite(STDERR, $line);
    if ($toStdout) fwrite(STDOUT, $line);
    elseif (!empty($cfg['log_file'])) @file_put_contents($cfg['log_file'], $line, FILE_APPEND);
}
