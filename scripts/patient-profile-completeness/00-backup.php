<?php
/**
 * =====================================================================
 * Patient profile completeness — backup
 * (scripts/patient-profile-completeness/00-backup.php)
 * ---------------------------------------------------------------------
 * CLI-only. Dumps every collection 01-fill-gaps.php touches — across
 * ALL 1,557 patients, not just the 41 capstone ones — before it writes
 * anything. Same convention as scripts/capstone-dataset/00-backup.php.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';

$outDir = __DIR__ . '/../../storage/patient_completeness_backups';
if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}

$collections = ['patients', 'medical_conditions', 'surgical_history', 'family_history', 'allergies', 'vaccination_records'];
$stamp = date('Ymd-His');
foreach ($collections as $coll) {
    $docs = [];
    foreach ($firestore->listDocuments($coll) as $doc) {
        $docs[$doc['id']] = $doc['fields'];
    }
    file_put_contents("$outDir/$coll-$stamp.json", json_encode($docs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo "Backed up " . count($docs) . " $coll doc(s)\n";
}
