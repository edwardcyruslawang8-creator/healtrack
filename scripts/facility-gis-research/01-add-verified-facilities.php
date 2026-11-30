<?php
/**
 * =====================================================================
 * GIS Mapping — add verified external healthcare facilities
 * (scripts/facility-gis-research/01-add-verified-facilities.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent (setDocument on a fixed slug id
 * — re-running just re-applies the same fields, never duplicates).
 *
 * Adds the 5 newly-verified external healthcare facilities from
 * DATA_SOURCES.md (same directory) to the real "facilities" collection,
 * and backfills the new classification/ownership/verification fields
 * onto the 2 existing facilities (North Super Health Center, Talisay
 * Healthcare Facility) without touching their name/lat/lng/status/
 * isIntegrated/patients/records/staff/dateAdded — those stay exactly
 * as the real admin UI (api/create-facility.php) set them.
 *
 * Every added/updated facility writes a matching audit_logs entry.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';

$apply = in_array('--apply', $argv, true);

// Real admin account to attribute this import to (CLI has no $_SESSION
// for write_audit_log() to read, so audit_logs docs are written
// directly here, same convention as scripts/capstone-dataset/*.php).
$ACTOR_UID = 's5x0Tab3R3SK1iYemQCfnLysZ992';
$ACTOR_NAME = 'Edward';

// New external facilities, verified against real OpenStreetMap
// features and cross-checked against lipa.gov.ph — see DATA_SOURCES.md
// for the exact sources per facility. Every lat/lng here came from an
// actual mapped building/POI, not an address geocode or a barangay
// centroid.
$newFacilities = [
    'lipa-city-hospital-system-i-ospital-ng-lipa' => [
        'name' => 'Lipa City Hospital System I (Ospital ng Lipa)',
        'type' => 'Government Hospital',
        'location' => 'Arturo Tanco Drive (347 Balintawak Road), Brgy. Balintawak, Lipa City',
        'icon' => 'bi-building',
        'lat' => 13.9570636, 'lng' => 121.1622586,
        'barangay' => 'Balintawak',
        'classification' => 'Government Hospital',
        'ownership' => 'City Government of Lipa',
        'services' => null,
        'contact' => null,
        'operatingHours' => null,
        'accessRestrictions' => null,
        'verificationStatus' => 'verified',
        'sourceUrl' => 'https://lipa.gov.ph/community-institutions/ ; OpenStreetMap way 409054174 / node 12659499127',
        'verifiedOn' => '2026-11-30',
    ],
    'lipa-city-hospital-system-ii' => [
        'name' => 'Lipa City Hospital System II (formerly District Hospital, Granja)',
        'type' => 'Government Hospital',
        'location' => 'J.P. Laurel Street, Mabini Homes, Poblacion Barangay 7, Lipa City',
        'icon' => 'bi-building',
        'lat' => 13.9334562, 'lng' => 121.1591627,
        'barangay' => 'Poblacion Barangay 7',
        'classification' => 'Government Hospital',
        'ownership' => 'City Government of Lipa',
        'services' => null,
        'contact' => null,
        'operatingHours' => null,
        'accessRestrictions' => null,
        'verificationStatus' => 'verified',
        'sourceUrl' => 'https://lipa.gov.ph/community-institutions/ ; OpenStreetMap way 670419488',
        'verifiedOn' => '2026-11-30',
    ],
    'fernando-air-base-hospital' => [
        'name' => 'Fernando Air Base Hospital',
        'type' => 'Government Hospital',
        'location' => 'Fernando Air Base Road, Barangay 12, Lipa City',
        'icon' => 'bi-building',
        'lat' => 13.9468882, 'lng' => 121.1271911,
        'barangay' => 'Barangay 12',
        'classification' => 'Government Hospital',
        'ownership' => 'Philippine Air Force',
        'services' => null,
        'contact' => '(043) 784-9999',
        'operatingHours' => null,
        'accessRestrictions' => 'Located inside Fernando Air Base (Philippine Air Force installation) — civilian/public access is restricted.',
        'verificationStatus' => 'verified',
        'sourceUrl' => 'https://lipa.gov.ph/community-institutions/ ; OpenStreetMap way 958589477 / node 12679780157',
        'verifiedOn' => '2026-11-30',
    ],
    'barangay-marawoy-health-center' => [
        'name' => 'Barangay Marawoy Health Center',
        'type' => 'Barangay Health Station',
        'location' => 'Manila-Batangas Bypass Road, Barangay Marawoy, Lipa City',
        'icon' => 'bi-house-heart-fill',
        'lat' => 13.9694135, 'lng' => 121.1579584,
        'barangay' => 'Marawoy',
        'classification' => 'Barangay Health Station',
        'ownership' => 'Barangay Marawoy / City Government of Lipa',
        'services' => null,
        'contact' => null,
        'operatingHours' => null,
        'accessRestrictions' => null,
        'verificationStatus' => 'verified',
        'sourceUrl' => 'OpenStreetMap node 12961192411',
        'verifiedOn' => '2026-11-30',
    ],
    'lipa-animal-bite-center-social-hygiene-clinic' => [
        'name' => 'Lipa Animal Bite Center / Social Hygiene Clinic',
        'type' => 'Animal Bite Treatment Center',
        'location' => 'Barangay Marauoy (Lipa City Hall Compound), Lipa City',
        'icon' => 'bi-shield-plus',
        'lat' => 13.9573064, 'lng' => 121.1639104,
        'barangay' => 'Marauoy',
        'classification' => 'Animal Bite Treatment Center / HIV & Social Hygiene Facility',
        'ownership' => 'City Government of Lipa',
        'services' => null,
        'contact' => null,
        'operatingHours' => null,
        'accessRestrictions' => null,
        'verificationStatus' => 'verified',
        'sourceUrl' => 'OpenStreetMap way 719554031 — see DATA_SOURCES.md note on why this also stands in for "Klinika Lipa"',
        'verifiedOn' => '2026-11-30',
    ],
];

// Metadata-only backfill for the 2 existing facilities — never touches
// name/lat/lng/status/isIntegrated/patients/records/staff/dateAdded.
$existingUpdates = [
    'north-super-health-center' => [
        'classification' => 'Super Health Center',
        'ownership' => 'City Government of Lipa',
        'isExternal' => false,
        'barangay' => 'Marauoy',
        'services' => null,
        'contact' => null,
        'operatingHours' => null,
        'accessRestrictions' => null,
        'verificationStatus' => 'verified',
        'sourceUrl' => 'Confirmed on-site; cross-checked against OpenStreetMap "Lipa City Hall" (same compound, way 55557212)',
        'verifiedOn' => '2026-11-30',
    ],
    'talisay-healthcare-facility' => [
        'classification' => null,
        'ownership' => null,
        'isExternal' => true,
        'barangay' => 'Talisay',
        'services' => null,
        'contact' => null,
        'operatingHours' => null,
        'accessRestrictions' => null,
        'verificationStatus' => 'unverified',
        'sourceUrl' => 'Not one of the 19 researched facilities; added previously via the real admin Add Facility flow. Coordinates land on a real residential road in Barangay Talisay per OSM reverse-geocode, consistent with its stored address — left as-is.',
        'verifiedOn' => null,
    ],
];

echo "Plan:\n";
echo '  New facilities to add: ' . count($newFacilities) . "\n";
foreach ($newFacilities as $slug => $f) {
    $exists = $firestore->getDocument('facilities', $slug) !== null;
    echo '    - ' . $f['name'] . ($exists ? ' (already exists — will update in place)' : ' (new)') . "\n";
}
echo '  Existing facilities to backfill metadata on: ' . count($existingUpdates) . "\n";

if (!$apply) {
    echo "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$created = 0;
$updated = 0;

foreach ($newFacilities as $slug => $f) {
    $existing = $firestore->getDocument('facilities', $slug);
    $isNew = $existing === null;
    $doc = array_merge($existing ?? [
        'patients' => 0, 'records' => 0, 'staff' => 0,
        'isIntegrated' => false, 'status' => 'active',
        'dateAdded' => date('c'),
    ], $f, ['isExternal' => true]);
    if ($firestore->setDocument('facilities', $slug, $doc)) {
        $isNew ? $created++ : $updated++;
        $firestore->addDocument('audit_logs', [
            'actorUid' => $ACTOR_UID, 'actorName' => $ACTOR_NAME, 'actorRole' => 'Admin',
            'action' => $isNew ? 'created' : 'updated', 'module' => 'Facility Management',
            'details' => ($isNew ? 'Added verified external healthcare facility "' : 'Updated verified external healthcare facility "') . $f['name'] . '" (' . $f['classification'] . ', ' . $f['lat'] . ', ' . $f['lng'] . ').',
            'status' => 'success', 'timestamp' => date('c'),
        ]);
    }
}

foreach ($existingUpdates as $slug => $meta) {
    $existing = $firestore->getDocument('facilities', $slug);
    if ($existing === null) {
        echo "  SKIP $slug — not found in facilities collection.\n";
        continue;
    }
    $doc = array_merge($existing, $meta);
    if ($firestore->setDocument('facilities', $slug, $doc)) {
        $updated++;
        $firestore->addDocument('audit_logs', [
            'actorUid' => $ACTOR_UID, 'actorName' => $ACTOR_NAME, 'actorRole' => 'Admin',
            'action' => 'updated', 'module' => 'Facility Management',
            'details' => 'Backfilled verification metadata for "' . ($existing['name'] ?? $slug) . '" (verificationStatus: ' . $meta['verificationStatus'] . ').',
            'status' => 'success', 'timestamp' => date('c'),
        ]);
    }
}

echo "Done. Created: $created, Updated: $updated.\n";
