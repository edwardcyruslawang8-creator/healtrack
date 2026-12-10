<?php
/**
 * =====================================================================
 * Recommendation Evidence (api/get-recommendation-evidence.php)
 * ---------------------------------------------------------------------
 * GET ?alertId=  — feeds the "View Evidence" modal
 * (assets/js/recommendation-evidence.js) on the Predictive & Prescriptive
 * recommendation cards. Read-only. See
 * includes/shared/recommendation_evidence.php for what is returned.
 *
 * Access mirrors api/get-risk-alert-history.php:
 *   - admin:    any facility's alerts
 *   - subadmin: only alerts of their OWN facility
 * Each source record's "where to find it" path names the patient (staff
 * only) so the record can be looked up and checked.
 * =====================================================================
 */

session_start();

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/firebase.php';
require_once __DIR__ . '/../includes/shared/facility_resolver.php';       // hc_resolve_own_facility_id(), $facilities
require_once __DIR__ . '/../includes/shared/recommendation_evidence.php'; // hc_reco_evidence()

header('Content-Type: application/json');

$role = $_SESSION['role'] ?? null;
if (!in_array($role, ['admin', 'subadmin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Not authorized.']);
    exit;
}

$alertId = trim((string) ($_GET['alertId'] ?? ''));
if ($alertId === '' || !preg_match('/^[A-Za-z0-9_]+$/', $alertId)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Missing or invalid alert id.']);
    exit;
}

$alert = $firestore->getDocument(HC_RISK_ALERTS_COLLECTION, $alertId);
if ($alert === null) {
    http_response_code($firestore->lastRequestFailed ? 503 : 404);
    echo json_encode(['success' => false, 'error' => $firestore->lastRequestFailed ? 'Could not load this recommendation right now.' : 'Recommendation not found.']);
    exit;
}

if ($role === 'subadmin') {
    $ownId = hc_resolve_own_facility_id();
    $ownName = null;
    foreach ($facilities as $f) {
        if ($ownId !== null && $f['id'] === $ownId) {
            $ownName = $f['name'];
            break;
        }
    }
    if ($ownName === null || ($alert['facility'] ?? '') !== $ownName) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Not authorized for this facility.']);
        exit;
    }
}

// Report-page links in the sources panel only for a sub-admin: those are
// sub-admin pages.
$evidence = hc_reco_evidence($alert, $role === 'subadmin');
if (isset($evidence['error'])) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $evidence['error']]);
    exit;
}

echo json_encode(['success' => true] + $evidence);
