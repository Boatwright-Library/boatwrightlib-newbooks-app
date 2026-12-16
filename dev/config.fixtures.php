<?php
/** Offline test: same as config.dev.php, but reads the sample XML in dev/fixtures/ instead of Alma. */
$cfg = require __DIR__ . '/config.dev.php';
$cfg['feeds'] = [
    'sample' => [
        'label'      => 'Sample Subject',
        'print'      => __DIR__ . '/fixtures/sample-print.xml',
        'electronic' => __DIR__ . '/fixtures/sample-electronic.xml',
    ],
];
return $cfg;
