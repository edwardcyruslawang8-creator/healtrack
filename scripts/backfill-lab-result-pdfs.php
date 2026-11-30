<?php
/**
 * =====================================================================
 * Lab result report HTML -> PDF backfill (scripts/backfill-lab-result-pdfs.php)
 * ---------------------------------------------------------------------
 * CLI-only, one-off. Before this, includes/shared/lab_result_attachment.php
 * auto-filed every completed lab test's report as a real .html file (no
 * PDF library was available on this server at the time — see that
 * file's own header comment, now updated). Every lab_results/{id} doc
 * whose storedFileName still ends in .html gets its report REBUILT from
 * that same doc's own stored fields (testName/resultGroups/
 * interpretation — independent of whatever happened to the old physical
 * file, so this works even for a doc whose old file is already missing
 * from disk) and rendered to a real PDF via vendor/dompdf/dompdf, same
 * as the live completion path now does. Updates both real places the
 * old .html file was referenced from: the lab_results/{id} doc itself
 * (attachedFileName/attachedFileSize/storedFileName) and its matching
 * "patient_documents" entry (found by the OLD storedFileName — also
 * where the original performer's name is recovered from, via its
 * uploadedBy field, since that was never saved on the lab_results doc
 * itself). The old .html file (if it still exists on disk) is deleted
 * once its replacement is written. Docs already carrying a .pdf
 * storedFileName are skipped, so re-running is safe.
 *
 * Dry run (default):     php scripts/backfill-lab-result-pdfs.php
 * Apply changes:          php scripts/backfill-lab-result-pdfs.php --apply
 * Apply, first N only:    php scripts/backfill-lab-result-pdfs.php --apply --limit=5
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../config/firebase.php'; // $firestore
require_once __DIR__ . '/../includes/shared/lab_result_report.php'; // hc_build_lab_result_report_html()
require_once __DIR__ . '/../includes/shared/lab_result_attachment.php'; // hc_render_lab_result_report_pdf()
require_once __DIR__ . '/../includes/shared/document_storage.php'; // hc_document_storage_dir()
require_once __DIR__ . '/../includes/shared/xray_result_storage.php'; // hc_format_file_size()
require_once __DIR__ . '/../includes/firestore/patients.php'; // hc_get_patient_profile()
require_once __DIR__ . '/../includes/shared/lab_test_names.php'; // hc_lab_test_display_name()

$apply = in_array('--apply', $argv, true);
$limit = null;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m) === 1) {
        $limit = (int) $m[1];
    }
}

// Index patient_documents by storedFileName once, so each lab_results
// doc's matching entry (and the original performer's name on it) is a
// simple lookup rather than a per-doc Firestore query.
$patientDocsByStoredFileName = [];
foreach ($firestore->listDocuments('patient_documents') as $doc) {
    $stored = (string) ($doc['fields']['storedFileName'] ?? '');
    if ($stored !== '') {
        $patientDocsByStoredFileName[$stored] = $doc;
    }
}

$plan = [];
foreach ($firestore->listDocuments('lab_results') as $doc) {
    $f = $doc['fields'];
    $oldStoredFileName = (string) ($f['storedFileName'] ?? '');
    if (!str_ends_with(strtolower($oldStoredFileName), '.html')) {
        continue;
    }

    $patientId = (string) ($f['patientId'] ?? '');
    $patient = hc_get_patient_profile($patientId);
    $patientName = $patient['name'] ?? (string) ($f['patientName'] ?? 'Unknown Patient');

    $matchingDocEntry = $patientDocsByStoredFileName[$oldStoredFileName] ?? null;
    $performedBy = $matchingDocEntry !== null ? (string) ($matchingDocEntry['fields']['uploadedBy'] ?? 'Medical Technologist') : 'Medical Technologist';

    $testName = hc_lab_test_display_name($f['testName'] ?? 'Laboratory Test');

    printf(
        "%-6s %-34s patient %-24s old file %s%s\n",
        $apply ? 'APPLY' : 'PLAN',
        mb_strimwidth($testName, 0, 34),
        mb_strimwidth($patientName, 0, 24),
        $oldStoredFileName,
        $matchingDocEntry === null ? '  [no matching patient_documents entry found — performedBy defaulted]' : ''
    );

    $plan[] = [
        'labResultDoc' => $doc,
        'patient' => $patient ?? ['name' => $patientName],
        'performedBy' => $performedBy,
        'testName' => $testName,
        'patientName' => $patientName,
        'oldStoredFileName' => $oldStoredFileName,
        'patientDocEntryId' => $matchingDocEntry['id'] ?? null,
    ];
}

echo "\n" . count($plan) . " lab result PDF(s) to regenerate.\n";
if (!$apply || $plan === []) {
    echo $apply ? "Nothing to do.\n" : "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$backupDir = __DIR__ . '/../storage/lab_result_pdf_backfill_backups';
if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true)) {
    exit("Could not create $backupDir — aborting before any write.\n");
}
$backupFile = $backupDir . '/lab-results-before-pdf-backfill-' . date('Ymd-His') . '.json';
file_put_contents($backupFile, json_encode(array_map(fn ($p) => $p['labResultDoc'], $plan), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "Backup written to $backupFile\n";

if ($limit !== null) {
    $plan = array_slice($plan, 0, $limit);
    echo "Limited to the first {$limit} of this run.\n";
}

$ok = 0;
foreach ($plan as $p) {
    $docId = $p['labResultDoc']['id'];
    $fields = $p['labResultDoc']['fields'];

    try {
        $html = hc_build_lab_result_report_html($p['patient'], $fields, $p['performedBy']);
        $pdf = hc_render_lab_result_report_pdf($html);
    } catch (\Throwable $e) {
        echo "FAILED to render {$docId}: " . $e->getMessage() . "\n";
        continue;
    }

    $newStoredFileName = bin2hex(random_bytes(16)) . '.pdf';
    $destination = hc_document_storage_dir() . '/' . $newStoredFileName;
    if (file_put_contents($destination, $pdf) === false) {
        echo "FAILED to write file for {$docId}\n";
        continue;
    }

    $sizeBytes = (int) filesize($destination);
    $downloadName = $p['testName'] . ' Report - ' . $p['patientName'] . '.pdf';

    $labSaved = $firestore->setDocument('lab_results', $docId, array_merge($fields, [
        'attachedFileName' => $downloadName,
        'attachedFileSize' => hc_format_file_size($sizeBytes),
        'storedFileName' => $newStoredFileName,
    ]));

    $docEntrySaved = true;
    if ($p['patientDocEntryId'] !== null) {
        $existingDocEntry = $firestore->getDocument('patient_documents', $p['patientDocEntryId']);
        if ($existingDocEntry !== null) {
            $docEntrySaved = $firestore->setDocument('patient_documents', $p['patientDocEntryId'], array_merge($existingDocEntry, [
                'name' => $downloadName,
                'fileType' => 'pdf',
                'storedFileName' => $newStoredFileName,
                'sizeBytes' => $sizeBytes,
            ]));
        }
    }

    if (!$labSaved || !$docEntrySaved) {
        echo "FAILED to update Firestore for {$docId}\n";
        @unlink($destination);
        continue;
    }

    // Old file is on THIS server's own local disk only (never shared
    // between environments) — deleted only once its replacement is
    // confirmed written and both Firestore docs are updated.
    $oldPath = hc_document_storage_dir() . '/' . $p['oldStoredFileName'];
    if (is_file($oldPath)) {
        @unlink($oldPath);
    }

    $ok++;
    echo "OK    {$docId} -> {$newStoredFileName} (" . hc_format_file_size($sizeBytes) . ")\n";
}

echo "Regenerated $ok of " . count($plan) . ".\n";
