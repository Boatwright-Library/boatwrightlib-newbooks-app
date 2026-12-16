<?php
/**
 * Settings for the GitHub Actions build (.github/workflows/build-newbooks.yml). No secrets here:
 * the Alma API key comes from the ALMA_API_KEY repository secret, passed in as an environment variable.
 *
 * NB_DATA_DIR is the checkout of the newbooks-data branch, which keeps the last published JSON and the
 * cover cache between runs (so a failed subject keeps yesterday's list).
 */
$root = dirname(__DIR__);
$data = getenv('NB_DATA_DIR') ?: $root . '/build/data';
return [
    'alma_api_key'     => (string)getenv('ALMA_API_KEY'),
    'reports_file'     => $root . '/server/subjects.md',
    'output_dir'       => $data . '/newbooks',
    'cover_cache'      => $data . '/cover-cache.json',
    'log_file'         => 'php://stdout',          // the job log; keys are masked
    'max_items'        => 40,
    'require_isbn'     => false,
    'syndetics_client' => 'urich',
    'record_url'       => 'https://richmond.primo.exlibrisgroup.com/discovery/fulldisplay?docid=alma{MMS}&context=L&vid=01URICH_INST:OneSearch&lang=en',
    'timeout'          => 60,
    'timezone'         => 'America/New_York',
];
