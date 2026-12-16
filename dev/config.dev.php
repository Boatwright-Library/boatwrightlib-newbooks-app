<?php
/**
 * Local test config (no secrets; safe to commit).
 *
 *   Real reports:  php server/build_newbooks.php dev/config.dev.php [--check]
 *                  uses server/subjects.md, and the key from ~/.newbooks-secrets/alma_api_key (one line,
 *                  chmod 600; never in the repo) or the ALMA_API_KEY environment variable
 *   Offline:       php server/build_newbooks.php dev/config.fixtures.php
 *
 * Output goes to build/out/ (gitignored). Preview: php -S localhost:8000 -t . then open
 * http://localhost:8000/dev/preview.html
 */
$root = dirname(__DIR__);
$keyFile = getenv('HOME') . '/.newbooks-secrets/alma_api_key';
return [
    'alma_api_key'     => is_readable($keyFile) ? trim((string)file_get_contents($keyFile)) : '',
    'reports_file'     => $root . '/server/subjects.md',
    'output_dir'       => $root . '/build/out',
    'log_file'         => $root . '/build/newbooks.log',
    'cover_cache'      => $root . '/build/cover-cache.json',
    'max_items'        => 40,
    'require_isbn'     => false,
    'syndetics_client' => 'urich',
    'record_url'       => 'https://richmond.primo.exlibrisgroup.com/discovery/fulldisplay?docid=alma{MMS}&context=L&vid=01URICH_INST:OneSearch&lang=en',
    'timeout'          => 60,
];
