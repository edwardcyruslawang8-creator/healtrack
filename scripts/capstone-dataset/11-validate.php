<?php
/**
 * =====================================================================
 * Capstone dataset — validation (scripts/capstone-dataset/11-validate.php)
 * ---------------------------------------------------------------------
 * CLI-only, read-only. Checks the integrity rules from the original
 * request's own §14 against everything this pipeline touched.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';
require_once __DIR__ . '/../../includes/shared/document_storage.php';
require_once __DIR__ . '/../../includes/shared/xray_result_storage.php';

$errors = [];
$checked = [];

function tag(array $f): bool { return ($f['dataSource'] ?? '') === 'capstone-2026'; }

// Load patients once (for orphan checks + birthdate checks)
$patients = [];
foreach ($firestore->listDocuments('patients') as $doc) {
    $patients[$doc['id']] = $doc['fields'];
}
echo "Loaded " . count($patients) . " patients.\n";

// 1. Consultations: patient exists, dateTime >= patient dateRegistered, no future-dated completed consult
$n = 0; $badDate = 0; $orphan = 0; $future = 0;
foreach ($firestore->listDocuments('consultations') as $doc) {
    $f = $doc['fields'];
    if (!tag($f)) continue;
    $n++;
    $pid = $f['patientId'] ?? '';
    if (!isset($patients[$pid])) { $orphan++; $errors[] = "Consultation {$doc['id']} has no matching patient ($pid)"; continue; }
    $consultTs = strtotime((string) ($f['dateTime'] ?? ''));
    $regTs = strtotime((string) ($patients[$pid]['dateRegistered'] ?? ''));
    if ($consultTs !== false && $regTs !== false && $consultTs < $regTs - 86400) { $badDate++; $errors[] = "Consultation {$doc['id']} dated before patient registration"; }
    if (($f['status'] ?? '') === 'completed' && $consultTs !== false && $consultTs > time()) { $future++; $errors[] = "Consultation {$doc['id']} is completed but dated in the future"; }
}
$checked['consultations'] = $n;
echo "Consultations checked: $n (orphaned patient refs: $orphan, bad dates: $badDate, future completed: $future)\n";

// 2. Medicines: currentStock never negative (whole collection, not just new)
$negStock = 0;
foreach ($firestore->listDocuments('medicines') as $doc) {
    if ((int) ($doc['fields']['currentStock'] ?? 0) < 0) { $negStock++; $errors[] = "Medicine {$doc['id']} has negative currentStock"; }
}
echo "Medicines with negative stock: $negStock\n";

// 3. Medicine batches: quantity never negative
$negBatch = 0;
foreach ($firestore->listDocuments('medicine_batches') as $doc) {
    if ((int) ($doc['fields']['quantity'] ?? 0) < 0) { $negBatch++; $errors[] = "Batch {$doc['id']} has negative quantity"; }
}
echo "Medicine batches with negative quantity: $negBatch\n";

// 4. Lab/xray attachments: file presence for generated docs
$labMissing = 0; $labN = 0;
foreach ($firestore->listDocuments('lab_results') as $doc) {
    $f = $doc['fields'];
    if (!tag($f)) continue;
    $labN++;
    $p = hc_document_storage_dir() . '/' . ($f['storedFileName'] ?? '');
    if (!is_file($p)) { $labMissing++; $errors[] = "lab_results {$doc['id']} missing file"; }
}
$xrayMissing = 0; $xrayN = 0;
foreach ($firestore->listDocuments('xray_results') as $doc) {
    $f = $doc['fields'];
    if (!tag($f)) continue;
    $xrayN++;
    $p = hc_xray_result_storage_dir() . '/' . ($f['storedFileName'] ?? '');
    if (!is_file($p)) { $xrayMissing++; $errors[] = "xray_results {$doc['id']} missing file"; }
}
echo "Generated lab_results: $labN (missing files: $labMissing); xray_results: $xrayN (missing files: $xrayMissing)\n";

// 5. Vaccination records: date not before birthDate/dateRegistered
$vaxBad = 0; $vaxN = 0;
foreach ($firestore->listDocuments('vaccination_records') as $doc) {
    $f = $doc['fields'];
    if (!tag($f)) continue;
    $vaxN++;
    $pid = $f['patientId'] ?? '';
    if (!isset($patients[$pid])) { $vaxBad++; continue; }
    $vaxTs = strtotime((string) ($f['dateAdministered'] ?? ''));
    $birthTs = strtotime((string) ($patients[$pid]['birthDate'] ?? ''));
    $regTs = strtotime((string) ($patients[$pid]['dateRegistered'] ?? ''));
    if ($vaxTs !== false && (($birthTs !== false && $vaxTs < $birthTs) || ($regTs !== false && $vaxTs < $regTs - 86400))) {
        $vaxBad++; $errors[] = "vaccination_records {$doc['id']} dated before birth/registration";
    }
}
echo "Generated vaccination_records: $vaxN (date violations: $vaxBad)\n";

// 6. Stock requests: rejected/pending never followed by a batch citing them as source
$badRestock = 0; $srN = 0;
$batchesBySourceReq = [];
foreach ($firestore->listDocuments('medicine_batches') as $doc) {
    $srId = $doc['fields']['sourceRequestId'] ?? null;
    if ($srId !== null) $batchesBySourceReq[$srId][] = $doc['id'];
}
foreach ($firestore->listDocuments('stock_requests') as $doc) {
    $f = $doc['fields'];
    if (!tag($f)) continue;
    $srN++;
    if ($f['status'] !== 'approved' && isset($batchesBySourceReq[$doc['id']])) {
        $badRestock++; $errors[] = "stock_requests {$doc['id']} is {$f['status']} but has a restock batch";
    }
}
echo "Generated stock_requests: $srN (non-approved requests with a restock: $badRestock)\n";

// 7. Re-run idempotency: each gap-fill script should now report "already run"
echo "\n--- Idempotency re-check (should all say 'already run'/'nothing to do') ---\n";
foreach (['03-november-activity.php', '04-vaccination-topup.php', '05-stock-requests.php'] as $script) {
    $out = shell_exec('php ' . escapeshellarg(__DIR__ . '/' . $script) . ' 2>&1');
    $firstLine = strtok((string) $out, "\n");
    echo "$script: $firstLine\n";
}

echo "\n=== SUMMARY ===\n";
echo "Total issues found: " . count($errors) . "\n";
if ($errors) {
    foreach (array_slice($errors, 0, 30) as $e) echo "  - $e\n";
    if (count($errors) > 30) echo "  ... and " . (count($errors) - 30) . " more\n";
} else {
    echo "All checks passed.\n";
}
