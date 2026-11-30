<?php
/**
 * =====================================================================
 * Capstone dataset — removal (scripts/capstone-dataset/99-remove.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply required to actually delete (dry-run by default
 * just prints the plan). Deletes every document across every
 * collection this pipeline touched that carries
 * dataSource: 'capstone-2026', so the whole generated dataset can be
 * withdrawn cleanly after the defense if desired. Does NOT touch the
 * real pre-existing 2016-Oct 2026 data, the 4 new staff accounts added
 * by 01-staff-topup.php (also tagged, so those ARE removed too), or
 * any medicine_batches this pipeline created as restocks (also
 * tagged) — but does NOT reverse the real FEFO stock decrements
 * 03-november-activity.php made against pre-existing inventory
 * batches (those weren't newly created docs, just quantity edits on
 * real batches — restore from storage/capstone_dataset_backups/ if you
 * need that reversed too).
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';

$apply = in_array('--apply', $argv, true);
$DATA_SOURCE = 'capstone-2026';

$collections = [
    'patients', 'consultations', 'medications', 'medication_history',
    'medical_records', 'lab_results', 'xray_results', 'vaccination_records',
    'medicine_batches', 'stock_requests', 'pharmacy_orders', 'audit_logs',
    'patient_documents', 'users', 'allergies', 'medical_conditions',
];

$plan = [];
foreach ($collections as $c) {
    foreach ($firestore->listDocuments($c) as $doc) {
        if (($doc['fields']['dataSource'] ?? '') === $DATA_SOURCE) {
            $plan[] = ['collection' => $c, 'id' => $doc['id']];
        }
    }
}

$byCollection = [];
foreach ($plan as $p) {
    $byCollection[$p['collection']] = ($byCollection[$p['collection']] ?? 0) + 1;
}
echo "Found " . count($plan) . " document(s) tagged dataSource='$DATA_SOURCE':\n";
foreach ($byCollection as $c => $n) {
    printf("  %-22s %d\n", $c, $n);
}

if (!$apply || $plan === []) {
    echo $apply ? "Nothing to do.\n" : "\nDry run — nothing deleted. Re-run with --apply to actually delete.\n";
    exit(0);
}

// Also removes the file on disk for any lab/xray attachment being deleted.
require_once __DIR__ . '/../../includes/shared/document_storage.php';
require_once __DIR__ . '/../../includes/shared/xray_result_storage.php';

$ok = 0;
foreach ($plan as $p) {
    if ($p['collection'] === 'lab_results' || $p['collection'] === 'xray_results') {
        $doc = $firestore->getDocument($p['collection'], $p['id']);
        $stored = $doc['storedFileName'] ?? '';
        if ($stored !== '') {
            $dir = $p['collection'] === 'lab_results' ? hc_document_storage_dir() : hc_xray_result_storage_dir();
            @unlink($dir . '/' . $stored);
        }
    }
    if ($firestore->deleteDocument($p['collection'], $p['id'])) {
        $ok++;
    } else {
        echo "FAILED to delete {$p['collection']}/{$p['id']}\n";
    }
}
echo "Deleted $ok of " . count($plan) . ".\n";
