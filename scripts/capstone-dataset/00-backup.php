<?php
/**
 * =====================================================================
 * Capstone dataset — pre-seed backup (scripts/capstone-dataset/00-backup.php)
 * ---------------------------------------------------------------------
 * CLI-only. Dumps every Firestore collection the capstone-dataset
 * pipeline (scripts/capstone-dataset/*.php) is about to touch to one
 * timestamped JSON file per collection under
 * storage/capstone_dataset_backups/ (gitignored — real patient/staff
 * data), BEFORE any of those scripts writes anything. Run this once,
 * first, with no flags — it's read-only against Firestore.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php'; // $firestore

$collections = [
    'patients', 'consultations', 'medications', 'medication_history',
    'medical_conditions', 'surgical_history', 'family_history', 'allergies',
    'lab_results', 'xray_results', 'vaccination_records',
    'medicines', 'medicine_batches', 'stock_requests', 'pharmacy_orders',
    'audit_logs', 'disease_registry', 'patient_documents', 'users',
];

$backupDir = __DIR__ . '/../../storage/capstone_dataset_backups';
if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true)) {
    exit("Could not create $backupDir — aborting.\n");
}

$stamp = date('Ymd-His');
$manifest = ['createdAt' => date('c'), 'collections' => []];

foreach ($collections as $name) {
    $docs = [];
    foreach ($firestore->listDocuments($name) as $doc) {
        $docs[] = $doc;
    }
    $file = "$backupDir/{$name}-{$stamp}.json";
    file_put_contents($file, json_encode($docs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    $manifest['collections'][$name] = ['count' => count($docs), 'file' => basename($file)];
    printf("%-22s %5d docs -> %s\n", $name, count($docs), basename($file));
}

file_put_contents("$backupDir/manifest-{$stamp}.json", json_encode($manifest, JSON_PRETTY_PRINT));
echo "\nBackup complete. Manifest: $backupDir/manifest-{$stamp}.json\n";
