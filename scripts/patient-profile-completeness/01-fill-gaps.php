<?php
/**
 * =====================================================================
 * Patient profile completeness — fill every gap, every patient
 * (scripts/patient-profile-completeness/01-fill-gaps.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent (every check below is "does
 * this patient already have one" — safe to re-run).
 *
 * Supersedes the earlier "match the real population's own sparse
 * rate" design (scripts/capstone-dataset/06-patient-data-gaps.php,
 * scoped only to the 41 new patients): explicit instruction was that
 * NO patient — new or pre-existing — should show a blank field or a
 * "No X on record" section, across the full 1,557-patient database.
 *
 * Fills, for every patient missing it:
 *   - bloodType (real-world Filipino blood-type distribution)
 *   - email (generated gmail-style from the patient's own name)
 *   - medical_conditions — at least 1, age-appropriate, status Active
 *     (matching the real system's own 399-doc precedent — see
 *     capstone-dataset/06-patient-data-gaps.php's note on why
 *     "Controlled" doesn't show on the Active Medical Conditions card)
 *   - surgical_history — at least 1, age/gender-appropriate, at a
 *     real local facility name
 *   - family_history — at least 1
 *   - allergies — at least 1 (reuses hc_allergy_type_meta() for real
 *     icon/color values)
 *   - vaccination_records — at least 1, recordType: 'historical' (a
 *     real recordType this app's own add-vaccination-record.php
 *     supports for "a vaccine received before registration")
 *
 * New documents in medical_conditions/surgical_history/family_history/
 * allergies/vaccination_records are tagged
 * dataSource: 'patient-profile-completeness' — deliberately NOT
 * 'capstone-2026', since most of the 1,516 patients touched here
 * aren't part of that dataset and scripts/capstone-dataset/99-remove.php
 * must never delete them. Patient-doc field fills (bloodType/email) are
 * never tagged at all — same as a real admin typing them in by hand.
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
$DATA_SOURCE = 'patient-profile-completeness';
$ACTOR_UID = 's5x0Tab3R3SK1iYemQCfnLysZ992';
$ACTOR_NAME = 'Edward';

foreach ($firestore->listDocuments('audit_logs') as $doc) {
    if (($doc['fields']['module'] ?? '') === '__profile_completeness_marker__') {
        echo "Already run once. Nothing to do.\n";
        exit(0);
    }
}

$bloodTypeWeights = ['O+' => 42, 'A+' => 26, 'B+' => 24, 'AB+' => 4, 'O-' => 2, 'A-' => 1, 'B-' => 0.8, 'AB-' => 0.2];
function weightedPick(array $weights): string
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

$pediatricConditions = ['Bronchial Asthma', 'Allergic Rhinitis', 'Atopic Dermatitis'];
$youngAdultConditions = ['Allergic Rhinitis', 'Migraine', 'Mild Persistent Asthma', 'Iron Deficiency Anemia'];
$midAgeConditions = ['Hypertension', 'Hyperlipidemia', 'GERD', 'Allergic Rhinitis'];
$seniorConditions = ['Hypertension', 'Diabetes Mellitus Type 2', 'Osteoarthritis', 'Hyperlipidemia', 'Cataracts'];

$generalSurgeries = ['Appendectomy', 'Tonsillectomy', 'Cholecystectomy', 'Inguinal Hernia Repair', 'Dental Extraction (Wisdom Tooth)'];
$seniorSurgeries = ['Cataract Surgery', 'Appendectomy', 'Cholecystectomy', 'Inguinal Hernia Repair'];
$realFacilities = ['Ospital ng Lipa', 'Lipa City Hospital System II', 'North Super Health Center', 'Mary Mediatrix Medical Center', 'Lipa Medix Medical Center', 'Metro Lipa Medical Center'];

$familyConditions = ['Hypertension', 'Type 2 Diabetes Mellitus', 'Heart Disease', 'Asthma', 'Stroke', 'Cancer'];
$familyRelations = ['Father', 'Mother', 'Paternal Grandfather', 'Paternal Grandmother', 'Maternal Grandfather', 'Maternal Grandmother', 'Sibling'];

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
$pediatricVaccines = ['Pentavalent Vaccine (DPT-HepB-Hib)' => ['pentavalent', '0.5mL IM'], 'Measles, Mumps and Rubella (MMR) Vaccine' => ['measles', '0.5mL SC'], 'Pneumococcal Conjugate Vaccine (PCV13)' => ['pneumococcal', '0.5mL IM'], 'BCG Vaccine' => ['bcg', '0.05mL ID']];
$adultVaccines = ['Influenza Vaccine' => ['influenza', '0.5mL IM'], 'Tetanus-Diphtheria (Td) Vaccine' => ['tetanus_diphtheria', '0.5mL IM'], 'Hepatitis B Vaccine' => ['hepatitis_b', '1mL IM']];

// --- Load all patients + existing coverage sets ------------------------
$patients = [];
foreach ($firestore->listDocuments('patients') as $doc) {
    $f = $doc['fields'];
    $patients[$doc['id']] = [
        'id' => $doc['id'], 'raw' => $f, 'name' => $f['name'] ?? '',
        'firstName' => $f['firstName'] ?? '', 'lastName' => $f['lastName'] ?? '',
        'gender' => $f['gender'] ?? '', 'age' => hc_calculate_age((string) ($f['birthDate'] ?? '')),
        'birthDate' => $f['birthDate'] ?? '', 'dateRegistered' => substr((string) ($f['dateRegistered'] ?? ''), 0, 10),
        'bloodType' => $f['bloodType'] ?? null, 'email' => $f['email'] ?? null,
    ];
}
echo 'Total patients: ' . count($patients) . "\n";

function coverageSet($firestore, $coll): array
{
    $set = [];
    foreach ($firestore->listDocuments($coll) as $doc) {
        $pid = $doc['fields']['patientId'] ?? null;
        if ($pid !== null) $set[$pid] = true;
    }
    return $set;
}
$hasCondition = coverageSet($firestore, 'medical_conditions');
$hasSurgery = coverageSet($firestore, 'surgical_history');
$hasFamily = coverageSet($firestore, 'family_history');
$hasAllergy = coverageSet($firestore, 'allergies');
$hasVax = coverageSet($firestore, 'vaccination_records');

// --- Build email slugs (deterministic, collision-safe) ------------------
function emailSlug(string $first, string $last): string
{
    $f = strtolower(preg_replace('/[^a-z]/i', '', $first)) ?: 'patient';
    $l = strtolower(preg_replace('/[^a-z]/i', '', $last));
    return $l !== '' ? "$f.$l" : $f;
}
$slugSeen = [];

$plan = ['bloodType' => 0, 'email' => 0, 'condition' => 0, 'surgery' => 0, 'family' => 0, 'allergy' => 0, 'vax' => 0];
foreach ($patients as $p) {
    if (empty($p['bloodType'])) $plan['bloodType']++;
    if (empty($p['email'])) $plan['email']++;
    if (!isset($hasCondition[$p['id']])) $plan['condition']++;
    if (!isset($hasSurgery[$p['id']])) $plan['surgery']++;
    if (!isset($hasFamily[$p['id']])) $plan['family']++;
    if (!isset($hasAllergy[$p['id']])) $plan['allergy']++;
    if (!isset($hasVax[$p['id']])) $plan['vax']++;
}
echo "Plan:\n";
foreach ($plan as $k => $v) echo "  $k: $v\n";

if (!$apply) {
    echo "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$done = ['bloodType' => 0, 'email' => 0, 'condition' => 0, 'surgery' => 0, 'family' => 0, 'allergy' => 0, 'vax' => 0, 'patientsTouched' => 0];
$i = 0;
foreach ($patients as $pid => $p) {
    $i++;
    $touchedFields = [];
    $patientUpdate = [];

    if (empty($p['bloodType'])) {
        $patientUpdate['bloodType'] = weightedPick($bloodTypeWeights);
        $done['bloodType']++;
        $touchedFields[] = 'blood type';
    }
    if (empty($p['email'])) {
        $slug = emailSlug($p['firstName'] ?: explode(' ', $p['name'])[0] ?? 'patient', $p['lastName']);
        $n = ($slugSeen[$slug] ?? 0) + 1;
        $slugSeen[$slug] = $n;
        $patientUpdate['email'] = $n === 1 ? "$slug@gmail.com" : "$slug$n@gmail.com";
        $done['email']++;
        $touchedFields[] = 'email';
    }
    if ($patientUpdate !== []) {
        $firestore->setDocument('patients', $pid, array_merge($p['raw'], $patientUpdate));
    }

    $age = $p['age'];
    $regOrToday = $p['dateRegistered'] !== '' ? $p['dateRegistered'] : date('Y-m-d');

    if (!isset($hasCondition[$pid])) {
        $pool = $age < 18 ? $GLOBALS['pediatricConditions'] : ($age < 35 ? $GLOBALS['youngAdultConditions'] : ($age < 60 ? $GLOBALS['midAgeConditions'] : $GLOBALS['seniorConditions']));
        $label = $pool[array_rand($pool)];
        $diagnosedOn = date('Y-m-d', strtotime($regOrToday . ' -' . mt_rand(180, 1800) . ' days'));
        if (strtotime($diagnosedOn) < strtotime($p['birthDate'] ?: '1900-01-01')) $diagnosedOn = date('Y-m-d', strtotime($regOrToday . ' -30 days'));
        $firestore->addDocument('medical_conditions', [
            'patientId' => $pid, 'label' => $label, 'details' => null, 'status' => 'Active', 'diagnosedOn' => $diagnosedOn,
            'isSampleData' => true, 'dataSource' => $DATA_SOURCE,
        ]);
        $done['condition']++;
        $touchedFields[] = 'a chronic condition';
    }

    if (!isset($hasSurgery[$pid])) {
        $pool = $age >= 60 ? $GLOBALS['seniorSurgeries'] : $GLOBALS['generalSurgeries'];
        if ($p['gender'] === 'Female' && $age >= 18 && $age <= 45) $pool = array_merge($pool, ['Cesarean Section']);
        $procedure = $pool[array_rand($pool)];
        $datePerformed = date('Y-m-d', strtotime($regOrToday . ' -' . mt_rand(365, 3650) . ' days'));
        if (strtotime($datePerformed) < strtotime($p['birthDate'] ?: '1900-01-01')) $datePerformed = date('Y-m-d', strtotime($regOrToday . ' -60 days'));
        $firestore->addDocument('surgical_history', [
            'patientId' => $pid, 'procedure' => $procedure, 'datePerformed' => $datePerformed,
            'surgeonFacility' => $GLOBALS['realFacilities'][array_rand($GLOBALS['realFacilities'])], 'details' => null,
            'dateRecorded' => $regOrToday, 'isSampleData' => true, 'dataSource' => $DATA_SOURCE,
        ]);
        $done['surgery']++;
        $touchedFields[] = 'a past surgery';
    }

    if (!isset($hasFamily[$pid])) {
        $firestore->addDocument('family_history', [
            'patientId' => $pid, 'condition' => $GLOBALS['familyConditions'][array_rand($GLOBALS['familyConditions'])],
            'relation' => $GLOBALS['familyRelations'][array_rand($GLOBALS['familyRelations'])],
            'isSampleData' => true, 'dataSource' => $DATA_SOURCE,
        ]);
        $done['family']++;
        $touchedFields[] = 'family history';
    }

    if (!isset($hasAllergy[$pid])) {
        $a = $GLOBALS['allergyCatalog'][array_rand($GLOBALS['allergyCatalog'])];
        $meta = $GLOBALS['allergyTypeMeta'][$a['type']] ?? $GLOBALS['allergyTypeMeta']['Other'];
        $onset = date('Y-m-d', strtotime($regOrToday . ' -' . mt_rand(30, 2000) . ' days'));
        if (strtotime($onset) < strtotime($p['birthDate'] ?: '1900-01-01')) $onset = $regOrToday;
        $firestore->addDocument('allergies', [
            'patientId' => $pid, 'allergen' => $a['allergen'], 'type' => $a['type'], 'subtype' => null,
            'reaction' => $a['reaction'], 'severity' => $a['severity'], 'onsetDate' => $onset, 'lastOccurred' => $onset,
            'addedOn' => $onset, 'status' => 'active', 'notes' => 'Recorded during patient registration.',
            'description' => 'Recorded during patient registration.', 'recommendations' => '—',
            'history' => [], 'symptoms' => [], 'icon' => $meta['icon'], 'iconBg' => $meta['iconBg'], 'iconColor' => $meta['iconColor'],
            'summary' => $a['allergen'] . ' allergy — ' . $a['reaction'] . '.',
            'isSampleData' => true, 'dataSource' => $DATA_SOURCE,
        ]);
        $done['allergy']++;
        $touchedFields[] = 'an allergy';
    }

    if (!isset($hasVax[$pid])) {
        $isPediatric = $age < 12;
        $catalog = $isPediatric ? $GLOBALS['pediatricVaccines'] : $GLOBALS['adultVaccines'];
        $vaccineName = array_rand($catalog);
        [$typeKey, $dose] = $catalog[$vaccineName];
        $birthTs = strtotime($p['birthDate'] ?: '2000-01-01');
        $earliest = max($birthTs + 60 * 86400, strtotime('2010-01-01'));
        $latestTs = min(strtotime($regOrToday), strtotime('-30 days'));
        $dateAdministered = $latestTs > $earliest ? date('Y-m-d', mt_rand($earliest, $latestTs)) : date('Y-m-d', $earliest);
        $firestore->addDocument('vaccination_records', [
            'patientId' => $pid, 'recordType' => 'historical', 'name' => $vaccineName, 'type' => $typeKey,
            'description' => '—', 'status' => 'completed', 'dateAdministered' => $dateAdministered, 'dose' => $dose,
            'manufacturer' => '—', 'lotNumber' => '—', 'expiryDate' => null, 'givenBy' => '—', 'facility' => '—',
            'route' => '—', 'site' => '—', 'notes' => 'Recorded from a historical immunization record.', 'nextDoseDue' => null,
            'recordedOn' => $regOrToday, 'recordedAt' => date('c', strtotime($regOrToday)), 'recordedBy' => $ACTOR_NAME, 'recordedByUid' => $ACTOR_UID,
            'isSampleData' => true, 'dataSource' => $DATA_SOURCE,
        ]);
        $done['vax']++;
        $touchedFields[] = 'a historical vaccination record';
    }

    if ($touchedFields !== []) {
        $done['patientsTouched']++;
        $firestore->addDocument('audit_logs', [
            'actorUid' => $ACTOR_UID, 'actorName' => $ACTOR_NAME, 'actorRole' => 'Admin',
            'action' => 'updated', 'module' => 'Patient Management',
            'details' => 'Profile completeness backfill: added ' . implode(', ', $touchedFields) . ' for ' . ($p['name'] ?: $pid) . '.',
            'status' => 'success', 'timestamp' => date('c'),
            'isSampleData' => true, 'dataSource' => $DATA_SOURCE,
        ]);
    }

    if ($i % 100 === 0) {
        echo "  ...processed $i / " . count($patients) . "\n";
    }
}

$firestore->addDocument('audit_logs', [
    'actorUid' => $ACTOR_UID, 'actorName' => $ACTOR_NAME, 'actorRole' => 'Admin',
    'action' => 'updated', 'module' => '__profile_completeness_marker__', 'details' => 'Profile completeness backfill pass completed.',
    'status' => 'success', 'timestamp' => date('c'), 'isSampleData' => true, 'dataSource' => $DATA_SOURCE,
]);

echo "\nDone. Patients touched: {$done['patientsTouched']}\n";
foreach ($done as $k => $v) if ($k !== 'patientsTouched') echo "  $k: $v\n";
