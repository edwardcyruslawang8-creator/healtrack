<?php
/**
 * =====================================================================
 * Capstone dataset — patient data gap backfill
 * (scripts/capstone-dataset/06-patient-data-gaps.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent. Fixes gaps found after
 * 03/04/05 ran, scoped ONLY to this pipeline's own records (never
 * touches the 2016-Aug 2026 pre-existing patients):
 *
 *  A. The 41 new capstone patients had 0% bloodType, ~2% vaccination
 *     coverage, and 0% allergies, vs. the real system-wide rates of
 *     ~61%, ~97%, and ~14% respectively — they read as suspiciously
 *     "emptier" than every other patient in the system. Tops each up
 *     toward (not to) the real population rate.
 *  B. Every chronic-cohort patient (new or pre-existing) who got a
 *     capstone-generated Hypertension/Diabetes consultation+medication
 *     but had no matching medical_conditions entry — a real visible
 *     inconsistency (e.g. a patient on daily Losartan for "Essential
 *     hypertension, controlled" showing "Active Medical Conditions: 0"
 *     on their own profile overview).
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';
require_once __DIR__ . '/../../includes/firestore/patients.php'; // hc_calculate_age()
require_once __DIR__ . '/../../includes/firestore/allergies.php'; // hc_allergy_type_meta()

$apply = in_array('--apply', $argv, true);
$DATA_SOURCE = 'capstone-2026';

function writeAudit(string $actorUid, string $actorName, string $actorRole, string $action, string $module, string $details, string $timestamp): void
{
    global $firestore;
    $firestore->addDocument('audit_logs', [
        'actorUid' => $actorUid, 'actorName' => $actorName, 'actorRole' => $actorRole,
        'action' => $action, 'module' => $module, 'details' => $details,
        'status' => 'success', 'timestamp' => $timestamp,
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
}

// Idempotency: a marker audit_log entry specific to this script.
foreach ($firestore->listDocuments('audit_logs') as $doc) {
    $f = $doc['fields'];
    if (($f['dataSource'] ?? '') === $DATA_SOURCE && ($f['module'] ?? '') === '__gap_backfill_marker__') {
        echo "Already run once. Nothing to do.\n";
        exit(0);
    }
}

// --- Gather the 41 new patients ---
$newPatients = [];
foreach ($firestore->listDocuments('patients') as $doc) {
    $f = $doc['fields'];
    if (($f['dataSource'] ?? '') === $DATA_SOURCE) {
        $newPatients[] = [
            'id' => $doc['id'], 'name' => $f['name'] ?? '', 'birthDate' => $f['birthDate'] ?? '',
            'dateRegistered' => $f['dateRegistered'] ?? '', 'age' => hc_calculate_age((string) ($f['birthDate'] ?? '')),
        ];
    }
}
echo "New capstone patients: " . count($newPatients) . "\n";

// Which already have a vaccination record at all (any source)?
$hasVax = [];
foreach ($firestore->listDocuments('vaccination_records') as $doc) {
    $hasVax[$doc['fields']['patientId'] ?? ''] = true;
}

// --- Staff rosters (North, active) ---
$healthcareStaff = [];
$doctors = [];
foreach ($firestore->listDocuments('users') as $doc) {
    $f = $doc['fields'];
    if (($f['facility'] ?? '') !== 'North Super Health Center' || ($f['status'] ?? '') !== 'active') continue;
    if (($f['role'] ?? '') === 'healthcare_staff') $healthcareStaff[] = ['uid' => $doc['id'], 'name' => $f['name'] ?? ''];
    if (($f['role'] ?? '') === 'doctor') $doctors[] = ['uid' => $doc['id'], 'name' => $f['name'] ?? ''];
}
if ($healthcareStaff === [] || $doctors === []) exit("Missing required staff roster at North.\n");

// --- A1. Blood type top-up (~60% of the 41, matching the real ~61% system-wide rate) ---
// Real-world Filipino blood-type distribution (DOH/Red Cross-cited approximate shares).
$bloodTypeWeights = ['O+' => 42, 'A+' => 26, 'B+' => 24, 'AB+' => 4, 'O-' => 2, 'A-' => 1, 'B-' => 0.8, 'AB-' => 0.2];
function weightedPickSimple(array $weights): string
{
    $total = array_sum($weights);
    $r = mt_rand() / mt_getrandmax() * $total;
    $acc = 0;
    foreach ($weights as $key => $w) {
        $acc += $w;
        if ($r <= $acc) return $key;
    }
    return array_key_first($weights);
}

// --- A2. Vaccination catalog (same as 04-vaccination-topup.php) ---
$pediatricVaccines = [
    'Pentavalent Vaccine (DPT-HepB-Hib)' => ['pentavalent', '0.5mL IM'],
    'Measles, Mumps and Rubella (MMR) Vaccine' => ['measles', '0.5mL SC'],
    'Measles-Rubella (MR) Vaccine' => ['measles', '0.5mL SC'],
    'Pneumococcal Conjugate Vaccine (PCV13)' => ['pneumococcal', '0.5mL IM'],
    'BCG Vaccine' => ['bcg', '0.05mL ID'],
];
$adultVaccines = [
    'Influenza Vaccine' => ['influenza', '0.5mL IM'],
    'Pneumococcal Polysaccharide Vaccine (PPSV23)' => ['pneumococcal', '0.5mL IM'],
    'Tetanus-Diphtheria (Td) Vaccine' => ['tetanus_diphtheria', '0.5mL IM'],
    'Hepatitis B Vaccine' => ['hepatitis_b', '1mL IM'],
];

// --- A3. Allergy catalog (common allergens x hc_allergy_type_meta() types) ---
$allergyTypeMeta = hc_allergy_type_meta();
$allergyCatalog = [
    ['allergen' => 'Penicillin', 'type' => 'Medication', 'reaction' => 'Skin rash', 'severity' => 'moderate'],
    ['allergen' => 'Sulfa drugs', 'type' => 'Medication', 'reaction' => 'Skin rash', 'severity' => 'mild'],
    ['allergen' => 'Aspirin', 'type' => 'Medication', 'reaction' => 'Hives', 'severity' => 'mild'],
    ['allergen' => 'Shellfish', 'type' => 'Food', 'reaction' => 'Hives and itching', 'severity' => 'moderate'],
    ['allergen' => 'Peanuts', 'type' => 'Food', 'reaction' => 'Swelling of lips', 'severity' => 'moderate'],
    ['allergen' => 'Dust', 'type' => 'Environmental', 'reaction' => 'Sneezing and nasal congestion', 'severity' => 'mild'],
    ['allergen' => 'Pollen', 'type' => 'Environmental', 'reaction' => 'Sneezing and watery eyes', 'severity' => 'mild'],
];

$plan = ['bloodType' => 0, 'vaccination' => 0, 'allergy' => 0, 'conditions' => 0];
$bloodTypePicks = [];
$vaxPicks = [];
$allergyPicks = [];

foreach ($newPatients as $p) {
    if (mt_rand(1, 100) <= 60) {
        $bloodTypePicks[] = $p;
        $plan['bloodType']++;
    }
    if (!isset($hasVax[$p['id']]) && mt_rand(1, 100) <= 88) {
        $vaxPicks[] = $p;
        $plan['vaccination']++;
    }
    if (mt_rand(1, 100) <= 15) {
        $allergyPicks[] = $p;
        $plan['allergy']++;
    }
}

// --- B. Chronic-condition backfill (new + pre-existing patients) ---
$chronicByPatient = []; // patientId => ['Hypertension'=>minDate, 'Diabetes Mellitus Type 2'=>minDate]
foreach ($firestore->listDocuments('medical_records') as $doc) {
    $f = $doc['fields'];
    if (($f['dataSource'] ?? '') !== $DATA_SOURCE) continue;
    $dx = $f['diagnosis'] ?? '';
    $pid = $f['patientId'] ?? '';
    $date = $f['date'] ?? '';
    $provider = $f['provider'] ?? '';
    if (stripos($dx, 'hyperten') !== false) {
        if (!isset($chronicByPatient[$pid]['Hypertension']) || $date < $chronicByPatient[$pid]['Hypertension']['date']) {
            $chronicByPatient[$pid]['Hypertension'] = ['date' => $date, 'provider' => $provider];
        }
    } elseif (stripos($dx, 'diabetes') !== false) {
        if (!isset($chronicByPatient[$pid]['Diabetes Mellitus Type 2']) || $date < $chronicByPatient[$pid]['Diabetes Mellitus Type 2']['date']) {
            $chronicByPatient[$pid]['Diabetes Mellitus Type 2'] = ['date' => $date, 'provider' => $provider];
        }
    }
}

// Existing medical_conditions, so we never duplicate a condition that's
// genuinely already on file (real pre-existing data included).
$existingConditions = []; // patientId => [lowercased label substring,...]
foreach ($firestore->listDocuments('medical_conditions') as $doc) {
    $f = $doc['fields'];
    $pid = $f['patientId'] ?? '';
    $label = strtolower($f['label'] ?? '');
    $existingConditions[$pid][] = $label;
}

$conditionsToCreate = [];
foreach ($chronicByPatient as $pid => $conds) {
    foreach ($conds as $label => $info) {
        $needle = $label === 'Hypertension' ? 'hyperten' : 'diabet';
        $already = false;
        foreach ($existingConditions[$pid] ?? [] as $existingLabel) {
            if (stripos($existingLabel, $needle) !== false) { $already = true; break; }
        }
        if (!$already) {
            $conditionsToCreate[] = ['patientId' => $pid, 'label' => $label, 'firstSeen' => $info['date'], 'provider' => $info['provider']];
            $plan['conditions']++;
        }
    }
}

echo "Plan: bloodType for {$plan['bloodType']}, vaccination for {$plan['vaccination']}, allergy for {$plan['allergy']}, medical_conditions to create: {$plan['conditions']}\n";

if (!$apply) {
    echo "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$done = ['bloodType' => 0, 'vaccination' => 0, 'allergy' => 0, 'conditions' => 0];

// --- Apply A1: blood type ---
foreach ($bloodTypePicks as $p) {
    $bt = weightedPickSimple($bloodTypeWeights);
    $existing = $firestore->getDocument('patients', $p['id']);
    if ($existing === null) continue;
    $firestore->setDocument('patients', $p['id'], array_merge($existing, ['bloodType' => $bt]));
    $done['bloodType']++;
}

// --- Apply A2: vaccination ---
foreach ($vaxPicks as $p) {
    $regTs = strtotime($p['dateRegistered']);
    $todayTs = strtotime('2026-11-30');
    $windowDays = max(0, (int) floor(($todayTs - $regTs) / 86400));
    $dateAdministered = date('Y-m-d', $regTs + mt_rand(0, $windowDays) * 86400);
    if ($p['age'] < 12) {
        $vaccineName = array_rand($pediatricVaccines);
        [$typeKey, $dose] = $pediatricVaccines[$vaccineName];
    } else {
        $vaccineName = array_rand($adultVaccines);
        [$typeKey, $dose] = $adultVaccines[$vaccineName];
    }
    $s = $healthcareStaff[array_rand($healthcareStaff)];
    $newId = $firestore->addDocument('vaccination_records', [
        'patientId' => $p['id'], 'recordType' => 'administered_here', 'name' => $vaccineName,
        'type' => $typeKey, 'description' => '—', 'status' => 'completed', 'dateAdministered' => $dateAdministered,
        'dose' => $dose, 'manufacturer' => '—', 'lotNumber' => '—', 'expiryDate' => null,
        'givenBy' => $s['name'], 'facility' => 'North Super Health Center', 'route' => '—', 'site' => '—',
        'notes' => '—', 'nextDoseDue' => null, 'recordedOn' => $dateAdministered,
        'recordedAt' => date('c', strtotime($dateAdministered . ' 10:00')),
        'recordedBy' => $s['name'], 'recordedByUid' => $s['uid'],
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
    if ($newId !== null) {
        $done['vaccination']++;
        writeAudit($s['uid'], $s['name'], 'Healthcare Staff', 'created', 'Consultations', 'Recorded ' . $vaccineName . ' vaccination for ' . $p['name'] . '.', date('c', strtotime($dateAdministered . ' 10:00')));
    }
}

// --- Apply A3: allergies ---
foreach ($allergyPicks as $p) {
    $a = $allergyCatalog[array_rand($allergyCatalog)];
    $meta = $allergyTypeMeta[$a['type']] ?? $allergyTypeMeta['Other'];
    $regTs = strtotime($p['dateRegistered']);
    $onset = date('Y-m-d', $regTs);
    $newId = $firestore->addDocument('allergies', [
        'patientId' => $p['id'], 'allergen' => $a['allergen'], 'type' => $a['type'], 'subtype' => null,
        'reaction' => $a['reaction'], 'severity' => $a['severity'], 'onsetDate' => $onset, 'lastOccurred' => $onset,
        'addedOn' => $onset, 'status' => 'active', 'notes' => 'Recorded during patient registration.',
        'description' => 'Recorded during patient registration.', 'recommendations' => '—',
        'history' => [], 'symptoms' => [], 'icon' => $meta['icon'], 'iconBg' => $meta['iconBg'], 'iconColor' => $meta['iconColor'],
        'summary' => $a['allergen'] . ' allergy — ' . $a['reaction'] . '.',
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
    if ($newId !== null) $done['allergy']++;
}

// --- Apply B: medical_conditions ---
foreach ($conditionsToCreate as $c) {
    // Longstanding condition — backdate 1-4 years before its first
    // capstone encounter, not to November 2026 itself. Status is
    // "Active" (ongoing/ not resolved), matching every one of the real
    // system's existing 399 medical_conditions docs — the Active
    // Medical Conditions overview card filters on status === 'Active'
    // specifically, and "Controlled" (which never otherwise appears in
    // this collection) would silently never show there.
    $diagnosedOn = date('Y-m-d', strtotime($c['firstSeen'] . ' -' . mt_rand(365, 1460) . ' days'));
    $newId = $firestore->addDocument('medical_conditions', [
        'patientId' => $c['patientId'], 'label' => $c['label'], 'details' => null,
        'status' => 'Active', 'diagnosedOn' => $diagnosedOn,
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
    if ($newId !== null) {
        $done['conditions']++;
        $doctor = $doctors[array_rand($doctors)];
        writeAudit($doctor['uid'], $doctor['name'], 'Doctor', 'created', 'Patient Management', 'Added chronic condition "' . $c['label'] . '" (status: Controlled).', date('c', strtotime($c['firstSeen'] . ' 09:00')));
    }
}

writeAudit('system', 'System', 'System', 'created', '__gap_backfill_marker__', 'Gap-backfill pass completed.', date('c'));

echo "Done. bloodType: {$done['bloodType']}, vaccination: {$done['vaccination']}, allergy: {$done['allergy']}, medical_conditions: {$done['conditions']}.\n";
