<?php
/**
 * New Books widget: private settings.
 *
 * For hosting on your own server (e.g. Bluehost). On GitHub Actions you don't need this file: the key is the
 * ALMA_API_KEY repository secret and the settings are in ci/config.ci.php.
 *
 * 1. Copy this file to config.php in the same folder, fill in alma_api_key and output_dir.
 * 2. chmod 600 config.php
 *
 * config.php is SECRET. It lives outside public_html (e.g. /home/YOURUSER/newbooks/), is listed in .gitignore,
 * and is never in the upload zips. Never email it or paste it into a ticket.
 */
return [

    // Alma API key (Analytics, read-only). One key runs every report in subjects.md.
    // Leave '' to read it from the ALMA_API_KEY environment variable instead.
    'alma_api_key' => '',

    // The subject list (no keys). Check it any time with: php build_newbooks.php --check
    'reports_file' => __DIR__ . '/subjects.md',

    // Alma API gateway for your region (North America shown).
    'alma_base' => 'https://api-na.hosted.exlibrisgroup.com',

    // Where the generated JSON files go. This folder IS public (the widget reads from it).
    // Check your home folder with `echo $HOME` in the Bluehost Terminal; it may be /home1/... or /home2/...
    'output_dir' => '/home/YOURUSER/public_html/newbooks',

    // How many titles to keep per subject (print + electronic combined).
    'max_items' => 40,

    // Drop titles with no ISBN (they can never get a cover). false = keep them with a text placeholder.
    'require_isbn' => false,

    // Syndetics client ID. Leave '' to use Open Library covers only.
    'syndetics_client' => 'urich',

    // Primo VE full-record link. {MMS} is replaced with each title's MMS ID.
    'record_url' => 'https://richmond.primo.exlibrisgroup.com/discovery/fulldisplay?docid=alma{MMS}&context=L&vid=01URICH_INST:OneSearch&lang=en',

    // Check each Syndetics cover once and drop Syndetics' generic grey "no cover" icon, so those books fall back to
    // Open Library or a text placeholder. Results are cached in cover-cache.json (private, not secret).
    'check_covers' => true,

    // Seconds to wait for Alma before giving up on a request.
    'timeout' => 60,

    // Time zone for the "generated" timestamp and the log.
    'timezone' => 'America/New_York',

    // Log file (outside public_html). Errors also go to stderr, so cron can email them to you.
    // API keys are masked in the log.
    'log_file' => __DIR__ . '/newbooks.log',
];
