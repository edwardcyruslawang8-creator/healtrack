<?php
/**
 * =====================================================================
 * Capstone dataset — November vaccination top-up
 * (scripts/capstone-dataset/04-vaccination-topup.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent (skips if already run — checks
 * for any vaccination_records doc tagged dataSource='capstone-2026').
 * Phase 0's audit found vaccination_records drops from 184 (Sept) to
 * 29 (Oct) to ZERO (Nov) — this fills November with a steady baseline
 * plus one visible "vaccination drive" week (Scenario 4), using the
 * exact field shape api/add-vaccination-record.php writes and only
 * real vaccine names already in the `medicines` inventory.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';
require_once __DIR__ . '/../../includes/firestore/patients.php'; // hc_calculate_age()

$apply = in_array('--apply', $argv, true);
$DATA_SOURCE = 'capstone-2026';

foreach ($firestore->listDocuments('vaccination_records') as $doc) {
    if (($doc['fields']['dataSource'] ?? '') === $DATA_SOURCE) {
        echo "Already run once. Nothing to do.\n";
        exit(0);
    }
}

$staff = null;
foreach ($firestore->listDocuments('users') as $doc) {
    $f = $doc['fields'];
    if (($f['role'] ?? '') === 'healthcare_staff' && ($f['status'] ?? '') === 'active' && ($f['facility'] ?? '') === 'North Super Health Center') {
        $staff[] = ['uid' => $doc['id'], 'name' => $f['name'] ?? ''];
    }
}
if (empty($staff)) exit("No active healthcare_staff found at North Super Health Center.\n");

$patients = [];
foreach ($firestore->listDocuments('patients') as $doc) {
    $f = $doc['fields'];
    if (($f['facility'] ?? '') !== 'North Super Health Center') continue;
    $regTs = strtotime((string) ($f['dateRegistered'] ?? ''));
    if ($regTs === false || $regTs > strtotime('2026-11-30')) continue;
    $age = hc_calculate_age((string) ($f['birthDate'] ?? ''));
    $patients[] = ['id' => $doc['id'], 'name' => $f['name'] ?? '', 'age' => $age, 'birthDate' => $f['birthDate'] ?? '', 'dateRegistered' => $f['dateRegistered'] ?? ''];
}

$pediatric = array_values(array_filter($patients, fn ($p) => $p['age'] < 12));
$adultSenior = array_values(array_filter($patients, fn ($p) => $p['age'] >= 18));
if ($pediatric === [] || $adultSenior === []) exit("Not enough patients in the needed age ranges.\n");

// name => [type key, dose label, min age]
$vaccines = [
    'Pentavalent Vaccine (DPT-HepB-Hib)' => ['pentavalent', '0.5mL IM', 0],
    'Measles, Mumps and Rubella (MMR) Vaccine' => ['measles', '0.5mL SC', 1],
    'Measles-Rubella (MR) Vaccine' => ['measles', '0.5mL SC', 1],
    'Pneumococcal Conjugate Vaccine (PCV13)' => ['pneumococcal', '0.5mL IM', 0],
    'BCG Vaccine' => ['bcg', '0.05mL ID', 0],
];
$adultVaccines = [
    'Influenza Vaccine' => ['influenza', '0.5mL IM', 18],
    'Pneumococcal Polysaccharide Vaccine (PPSV23)' => ['pneumococcal', '0.5mL IM', 50],
    'Tetanus-Diphtheria (Td) Vaccine' => ['tetanus_diphtheria', '0.5mL IM', 18],
    'Hepatitis B Vaccine' => ['hepatitis_b', '1mL IM', 18],
];

function buildPlan(array $pediatric, array $adultSenior, array $vaccines, array $adultVaccines): array
{
    $plan = [];
    // Baseline: ~2-4 per day across November
    for ($day = 1; $day <= 30; $day++) {
        $isDriveWeek = $day >= 10 && $day <= 14;
        $count = $isDriveWeek ? mt_rand(8, 14) : mt_rand(1, 3);
        for ($i = 0; $i < $count; $i++) {
            $usePediatric = mt_rand(1, 100) <= 55;
            if ($usePediatric && $pediatric !== []) {
                $patient = $pediatric[array_rand($pediatric)];
                $vaccineName = array_rand($vaccines);
                [$typeKey, $dose] = $vaccines[$vaccineName];
            } elseif ($adultSenior !== []) {
                $patient = $adultSenior[array_rand($adultSenior)];
                $vaccineName = array_rand($adultVaccines);
                [$typeKey, $dose] = $adultVaccines[$vaccineName];
            } else {
                continue;
            }
            $plan[] = ['day' => $day, 'patient' => $patient, 'vaccineName' => $vaccineName, 'type' => $typeKey, 'dose' => $dose, 'isDrive' => $isDriveWeek];
        }
    }
    return $plan;
}

$plan = buildPlan($pediatric, $adultSenior, $vaccines, $adultVaccines);
$driveCount = count(array_filter($plan, fn ($p) => $p['isDrive']));
echo "Planned " . count($plan) . " vaccination records for November ($driveCount during the Nov 10-14 drive week).\n";

if (!$apply) {
    echo "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$ok = 0;
foreach ($plan as $item) {
    $patient = $item['patient'];
    $dateAdministered = sprintf('2026-11-%02d', $item['day']);
    // Never before birth or registration — the real validation rule.
    if (strtotime($dateAdministered) < strtotime($patient['birthDate']) || strtotime($dateAdministered) < strtotime($patient['dateRegistered'])) {
        continue;
    }
    $s = $staff[array_rand($staff)];
    $newId = $firestore->addDocument('vaccination_records', [
        'patientId' => $patient['id'], 'recordType' => 'administered_here', 'name' => $item['vaccineName'],
        'type' => $item['type'], 'description' => '—', 'status' => 'completed', 'dateAdministered' => $dateAdministered,
        'dose' => $item['dose'], 'manufacturer' => '—', 'lotNumber' => '—', 'expiryDate' => null,
        'givenBy' => $s['name'], 'facility' => 'North Super Health Center', 'route' => '—', 'site' => '—',
        'notes' => $item['isDrive'] ? 'Administered during the community vaccination drive.' : '—',
        'nextDoseDue' => null, 'recordedOn' => $dateAdministered, 'recordedAt' => date('c', strtotime($dateAdministered . ' 10:00')),
        'recordedBy' => $s['name'], 'recordedByUid' => $s['uid'],
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
    if ($newId !== null) {
        $ok++;
        $firestore->addDocument('audit_logs', [
            'actorUid' => $s['uid'], 'actorName' => $s['name'], 'actorRole' => 'Healthcare Staff',
            'action' => 'created', 'module' => 'Consultations',
            'details' => 'Recorded ' . $item['vaccineName'] . ' vaccination for ' . $patient['name'] . '.',
            'status' => 'success', 'timestamp' => date('c', strtotime($dateAdministered . ' 10:00')),
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
    }
}
echo "Created $ok vaccination_records (+ matching audit_logs).\n";
