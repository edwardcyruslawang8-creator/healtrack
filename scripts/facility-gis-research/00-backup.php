<?php
/**
 * =====================================================================
 * Facility GIS research — backup (scripts/facility-gis-research/00-backup.php)
 * ---------------------------------------------------------------------
 * CLI-only. Dumps the real "facilities" collection to timestamped JSON
 * before 01-add-verified-facilities.php writes to it — same convention
 * as scripts/capstone-dataset/00-backup.php.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';

$outDir = __DIR__ . '/../../storage/facility_gis_backups';
if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}

$docs = [];
foreach ($firestore->listDocuments('facilities') as $doc) {
    $docs[$doc['id']] = $doc['fields'];
}

$outFile = $outDir . '/facilities-' . date('Ymd-His') . '.json';
file_put_contents($outFile, json_encode($docs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

echo 'Backed up ' . count($docs) . " facilities doc(s) to $outFile\n";
