<?php
/**
 * =====================================================================
 * Capstone dataset — stock requests + restocks
 * (scripts/capstone-dataset/05-stock-requests.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent (skips if already run). Phase
 * 0's audit found only 4 stock_requests in the entire Sept-Nov 2026
 * window, while 31 real medicines are currently low/unavailable — this
 * reacts to those REAL low-stock items with a realistic
 * pending/approved/rejected mix, and for most approved ones, a real
 * restock (hc_create_medicine_batch(), same function
 * api/restock-medicine.php uses) a few days later — completing the
 * real two-step replenishment workflow this app actually has (approval
 * alone never increases stock here). A few restocks are deliberately
 * dated to expire soon, for the near-expiration scenario.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';
require_once __DIR__ . '/../../includes/firestore/medicine_batches.php'; // hc_create_medicine_batch()

$apply = in_array('--apply', $argv, true);
$DATA_SOURCE = 'capstone-2026';

foreach ($firestore->listDocuments('stock_requests') as $doc) {
    if (($doc['fields']['dataSource'] ?? '') === $DATA_SOURCE) {
        echo "Already run once. Nothing to do.\n";
        exit(0);
    }
}

$pharmacists = [];
foreach ($firestore->listDocuments('users') as $doc) {
    $f = $doc['fields'];
    if (($f['role'] ?? '') === 'pharmacist' && ($f['status'] ?? '') === 'active' && ($f['facility'] ?? '') === 'North Super Health Center') {
        $pharmacists[] = ['uid' => $doc['id'], 'name' => $f['name'] ?? ''];
    }
}
if (empty($pharmacists)) exit("No active pharmacist found at North Super Health Center.\n");
$pharmacist = $pharmacists[0];
$reviewer = $pharmacists[count($pharmacists) > 1 ? 1 : 0];

$lowItems = [];
foreach ($firestore->listDocuments('medicines') as $doc) {
    $f = $doc['fields'];
    if (!empty($f['archived']) || !in_array($f['status'] ?? '', ['low', 'unavailable'], true)) continue;
    $lowItems[] = ['id' => $doc['id'], 'name' => $f['name'], 'unit' => $f['unit'] ?? 'Unit', 'type' => $f['type'] ?? 'medicine'];
}
echo "Found " . count($lowItems) . " real low/unavailable items to react to.\n";
shuffle($lowItems);
$picked = array_slice($lowItems, 0, min(28, count($lowItems)));

$plan = [];
foreach ($picked as $i => $item) {
    $day = mt_rand(1, 28);
    $month = $i % 3 === 0 ? '09' : ($i % 3 === 1 ? '10' : '11');
    $requestedAt = sprintf('2026-%s-%02d', $month, $day);
    $roll = mt_rand(1, 100);
    $status = $roll <= 60 ? 'approved' : ($roll <= 80 ? 'pending' : 'rejected');
    $qty = mt_rand(50, 300);
    $plan[] = ['item' => $item, 'requestedAt' => $requestedAt, 'status' => $status, 'qty' => $qty];
}
echo count($plan) . " stock requests planned: " . count(array_filter($plan, fn ($p) => $p['status'] === 'approved')) . " approved, "
    . count(array_filter($plan, fn ($p) => $p['status'] === 'pending')) . " pending, "
    . count(array_filter($plan, fn ($p) => $p['status'] === 'rejected')) . " rejected.\n";

if (!$apply) {
    echo "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$restockCount = 0;
foreach ($plan as $p) {
    $item = $p['item'];
    $requestedAtIso = date('c', strtotime($p['requestedAt'] . ' 09:00'));
    $reqId = $firestore->addDocument('stock_requests', [
        'pharmacistName' => $pharmacist['name'], 'pharmacistUid' => $pharmacist['uid'],
        'facility' => 'North Super Health Center', 'status' => $p['status'], 'type' => $item['type'],
        'items' => [['name' => $item['name'], 'qty' => $p['qty'], 'unit' => $item['unit'], 'itemId' => $item['id']]],
        'itemsCount' => 1, 'dateNeeded' => date('Y-m-d', strtotime($p['requestedAt'] . ' +7 days')),
        'requestedAt' => $requestedAtIso,
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
    if ($reqId === null) continue;

    $firestore->addDocument('audit_logs', [
        'actorUid' => $pharmacist['uid'], 'actorName' => $pharmacist['name'], 'actorRole' => 'Pharmacist',
        'action' => 'created', 'module' => 'Stock Requests', 'details' => 'Submitted a stock request for ' . $item['name'] . ' (qty ' . $p['qty'] . ').',
        'status' => 'success', 'timestamp' => $requestedAtIso, 'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);

    if ($p['status'] === 'pending') continue;

    $reviewedAt = date('c', strtotime($p['requestedAt'] . ' +2 days 10:00'));
    $existingReq = $firestore->getDocument('stock_requests', $reqId);
    $firestore->setDocument('stock_requests', $reqId, array_merge($existingReq, [
        'reviewedBy' => $reviewer['name'], 'reviewedByUid' => $reviewer['uid'], 'reviewedAt' => $reviewedAt,
    ]));
    $firestore->addDocument('audit_logs', [
        'actorUid' => $reviewer['uid'], 'actorName' => $reviewer['name'], 'actorRole' => 'Pharmacist',
        'action' => $p['status'], 'module' => 'Stock Requests', 'details' => ucfirst($p['status']) . ' the stock request for ' . $item['name'] . '.',
        'status' => 'success', 'timestamp' => $reviewedAt, 'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);

    if ($p['status'] !== 'approved') continue;

    // Real restock a few days after approval — the actual mechanism
    // that increases stock in this app (not the approval itself).
    $restockDate = date('Y-m-d', strtotime($p['requestedAt'] . ' +5 days'));
    $isNearExpiry = mt_rand(1, 100) <= 15; // a few restocks deliberately expire soon
    $expiryDate = $isNearExpiry
        ? date('Y-m-d', strtotime($restockDate . ' +20 days'))
        : date('Y-m-d', strtotime($restockDate . ' +' . mt_rand(6, 18) . ' months'));
    $batchId = hc_create_medicine_batch($item['id'], $p['qty'], $expiryDate, 'stock_request', $reqId, $pharmacist['uid'], 'SR-' . substr($reqId, 0, 6));
    if ($batchId !== null) {
        $restockCount++;
        $firestore->addDocument('audit_logs', [
            'actorUid' => $pharmacist['uid'], 'actorName' => $pharmacist['name'], 'actorRole' => 'Pharmacist',
            'action' => 'updated', 'module' => 'Medicine & Vaccine Inventory',
            'details' => 'Restocked ' . $item['name'] . ' with ' . $p['qty'] . ' unit(s) (expiry ' . $expiryDate . ').',
            'status' => 'success', 'timestamp' => date('c', strtotime($restockDate . ' 11:00')), 'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
    }
}
echo "Done. Restocks completed: $restockCount.\n";
