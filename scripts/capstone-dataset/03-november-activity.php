<?php
/**
 * =====================================================================
 * Capstone dataset — November 2026 activity
 * (scripts/capstone-dataset/03-november-activity.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent via a deterministic marker:
 * skips entirely if any consultation already carries
 * dataSource='capstone-2026' (this script's own tag), so re-running
 * --apply never duplicates. Fills the real gap found in Phase 0's
 * audit: November 2026 has only ~17 scattered consultations (vs.
 * ~8/day through October) and zero vaccination records, while Sept/Oct
 * already have rich, credible activity.
 *
 * For each new completed historical visit this writes, in the same
 * shape the real app writes (api/create-consultation.php +
 * api/complete-consultation.php + api/create-patient.php), using real
 * shared functions wherever they don't need an HTTP session:
 *   - hc_build_prescribed_medication_fields() for duration/endDate
 *   - hc_decrement_medicine_stock_fefo() for real FEFO stock depletion
 *   - hc_build_lab_result_report_html() + hc_render_lab_result_report_pdf()
 *     for real lab PDF attachments (same functions used in production)
 *   - a small local dompdf template for x-ray report PDFs (this app has
 *     no x-ray-report-generation function of its own yet)
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php'; // $firestore
require_once __DIR__ . '/../../includes/firestore/patients.php';
require_once __DIR__ . '/../../includes/firestore/medications.php'; // hc_build_prescribed_medication_fields(), hc_record_medication_history()
require_once __DIR__ . '/../../includes/firestore/medicine_batches.php'; // hc_decrement_medicine_stock_fefo()
require_once __DIR__ . '/../../includes/shared/lab_test_names.php';
require_once __DIR__ . '/../../includes/shared/lab_result_report.php';
require_once __DIR__ . '/../../includes/shared/lab_result_attachment.php'; // hc_render_lab_result_report_pdf()
require_once __DIR__ . '/../../includes/shared/document_storage.php';
require_once __DIR__ . '/../../includes/shared/xray_result_storage.php';
require_once __DIR__ . '/../../vendor/autoload.php'; // Dompdf

$apply = in_array('--apply', $argv, true);
$DATA_SOURCE = 'capstone-2026';

// --- Idempotency guard -------------------------------------------------
foreach ($firestore->listDocuments('consultations') as $doc) {
    if (($doc['fields']['dataSource'] ?? '') === $DATA_SOURCE) {
        echo "Already run once (found a consultation tagged dataSource='$DATA_SOURCE'). Nothing to do.\n";
        echo "(Use scripts/capstone-dataset/99-remove.php first if you want to regenerate.)\n";
        exit(0);
    }
}

// --- Reference data -----------------------------------------------------
$barangays = ['Balintawak', 'Bugtong', 'Bulacnin', 'Dagatan', 'Inosluban', 'Lumbang', 'Marawoy', 'Plaridel', 'Pusil', 'San Lucas', 'Talisay'];
// Rough real-world weighting (larger barangays get more patients) — see DATA_SOURCES.md
$barangayWeights = ['Balintawak' => 10, 'Bugtong' => 5, 'Bulacnin' => 5, 'Dagatan' => 3, 'Inosluban' => 6, 'Lumbang' => 5, 'Marawoy' => 8, 'Plaridel' => 6, 'Pusil' => 4, 'San Lucas' => 5, 'Talisay' => 7];
$dengueBarangays = ['Marawoy', 'Balintawak']; // the 2 cluster barangays for the dengue scenario (already present in Sept/Oct data)

$doctors = [];
$healthcareStaff = [];
$pharmacists = [];
$medTechs = [];
$radTechs = [];
foreach ($firestore->listDocuments('users') as $doc) {
    $f = $doc['fields'];
    if (($f['facility'] ?? '') !== 'North Super Health Center' || ($f['status'] ?? '') !== 'active') {
        continue;
    }
    $entry = ['uid' => $doc['id'], 'name' => $f['name'] ?? '', 'email' => $f['email'] ?? ''];
    switch ($f['role'] ?? '') {
        case 'doctor': $doctors[] = $entry; break;
        case 'healthcare_staff': $healthcareStaff[] = $entry; break;
        case 'pharmacist': $pharmacists[] = $entry; break;
        case 'medical_technician': $medTechs[] = $entry; break;
        case 'radio_technologist': $radTechs[] = $entry; break;
    }
}
if ($doctors === [] || $healthcareStaff === [] || $pharmacists === [] || $medTechs === [] || $radTechs === []) {
    exit("Missing required staff roles at North Super Health Center — run 01-staff-topup.php first.\n");
}

// Medicines: name -> [id, category, currentStock]
$medicinesByName = [];
foreach ($firestore->listDocuments('medicines') as $doc) {
    $f = $doc['fields'];
    if (!empty($f['archived']) || ($f['type'] ?? '') !== 'medicine') continue;
    $medicinesByName[$f['name']] = ['id' => $doc['id'], 'category' => $f['category'] ?? 'Uncategorized', 'stock' => (int) ($f['currentStock'] ?? 0)];
}

// Returning-patient pool (existing real patients, registered before Nov, North facility)
$returningPool = [];
$chronicCandidates = [];
foreach ($firestore->listDocuments('patients') as $doc) {
    $f = $doc['fields'];
    if (($f['facility'] ?? '') !== 'North Super Health Center') continue;
    $regTs = strtotime((string) ($f['dateRegistered'] ?? ''));
    if ($regTs === false || $regTs >= strtotime('2026-11-01')) continue;
    $age = hc_calculate_age((string) ($f['birthDate'] ?? ''));
    $entry = ['id' => $doc['id'], 'name' => $f['name'] ?? '', 'age' => $age, 'barangay' => $f['barangay'] ?? '', 'birthDate' => $f['birthDate'] ?? ''];
    $returningPool[] = $entry;
    if ($age >= 35) {
        $chronicCandidates[] = $entry;
    }
}
shuffle($returningPool);
shuffle($chronicCandidates);
$chronicCohort = array_slice($chronicCandidates, 0, 28); // ~25-30 chronic patients, Scenario 5

// --- Diagnosis templates -------------------------------------------------
// category drives lab/xray routing + medicine choice. weight(day) functions
// below adjust how often each is picked per day to build the seasonal story.
$diagnoses = [
    'URTI' => ['label' => 'Upper respiratory tract infection, viral', 'med' => 'Paracetamol 500mg Tablet', 'dose' => '500mg', 'freq' => 'Every 4-6 hours as needed', 'dur' => '5 days', 'lab' => null, 'xray' => null],
    'ILI' => ['label' => 'Influenza-like illness', 'med' => 'Paracetamol 500mg Tablet', 'dose' => '500mg', 'freq' => 'Every 4-6 hours as needed', 'dur' => '5 days', 'lab' => null, 'xray' => null],
    'Pneumonia' => ['label' => 'Pneumonia, community-acquired', 'med' => 'Amoxicillin 500mg capsule', 'dose' => '500mg', 'freq' => '3 times a day', 'dur' => '7 days', 'lab' => 'CBC (Complete Blood Count)', 'xray' => 'Chest X-ray'],
    'Dengue' => ['label' => 'Dengue fever, probable', 'med' => 'Paracetamol 500mg Tablet', 'dose' => '500mg', 'freq' => 'Every 4-6 hours as needed', 'dur' => '5 days', 'lab' => 'CBC (Complete Blood Count)', 'xray' => null],
    'HTN' => ['label' => 'Essential hypertension, controlled', 'med' => 'Losartan 50mg Tablet', 'dose' => '50mg', 'freq' => 'Once a day', 'dur' => '30 days', 'lab' => null, 'xray' => null, 'maintenance' => true],
    'DM' => ['label' => 'Type 2 diabetes mellitus, controlled', 'med' => 'Metformin 500mg', 'dose' => '500mg', 'freq' => 'Twice a day', 'dur' => '30 days', 'lab' => 'Fasting Blood Sugar (FBS)', 'xray' => null, 'maintenance' => true],
    'AGE' => ['label' => 'Acute gastroenteritis', 'med' => 'Oral Rehydration Salt', 'dose' => '1 sachet', 'freq' => 'After every loose stool', 'dur' => '3 days', 'lab' => null, 'xray' => null],
    'Dermatitis' => ['label' => 'Contact dermatitis', 'med' => 'Cetirizine Tablet', 'dose' => '10mg', 'freq' => 'Once a day', 'dur' => '7 days', 'lab' => null, 'xray' => null],
    'Headache' => ['label' => 'Tension headache', 'med' => 'Mefenamic 500mg Capsule', 'dose' => '500mg', 'freq' => 'Every 8 hours as needed', 'dur' => '3 days', 'lab' => null, 'xray' => null],
    'LBP' => ['label' => 'Lumbar muscle strain', 'med' => 'Ibuprofen Tablet', 'dose' => '400mg', 'freq' => 'Every 8 hours as needed', 'dur' => '5 days', 'lab' => null, 'xray' => 'Spine X-ray'],
];

function weightedPick(array $weights) {
    $total = array_sum($weights);
    $r = mt_rand(1, (int) ($total * 1000)) / 1000;
    foreach ($weights as $key => $w) {
        if ($r <= $w) return $key;
        $r -= $w;
    }
    return array_key_last($weights);
}

/** The day's disease mix — dengue tapering off, respiratory rising, chronic steady. See DATA_SOURCES.md. */
function dayDiagnosisWeights(int $dayOfMonth): array
{
    $dengueWeight = max(1, 14 - $dayOfMonth * 0.4); // tapers from ~14 to ~2 across November
    $respWeight = 6 + $dayOfMonth * 0.5; // rises from ~6 to ~20 across November
    return [
        'URTI' => $respWeight * 0.4, 'ILI' => $respWeight * 0.35, 'Pneumonia' => $respWeight * 0.1,
        'Dengue' => $dengueWeight,
        'HTN' => 10, 'DM' => 8, 'AGE' => 6, 'Dermatitis' => 6, 'Headache' => 7, 'LBP' => 6,
    ];
}

// --- Helpers --------------------------------------------------------------
function nextConsultationCode(array &$usedCodes): string
{
    static $seq = null;
    if ($seq === null) {
        $seq = 1;
        foreach ($usedCodes as $c) {
            if (preg_match('/CONS-2026-(\d+)/', $c, $m)) $seq = max($seq, (int) $m[1] + 1);
        }
    }
    $code = sprintf('CONS-2026-%04d', $seq++);
    $usedCodes[] = $code;
    return $code;
}

function randomVitals(int $age, bool $isHtn): array
{
    $sys = $isHtn ? mt_rand(130, 150) : mt_rand(100, 125);
    $dia = $isHtn ? mt_rand(85, 95) : mt_rand(65, 82);
    $temp = mt_rand(365, 375) / 10;
    return [
        'temperature' => (string) $temp,
        'bloodPressureSystolic' => (string) $sys,
        'bloodPressureDiastolic' => (string) $dia,
        'heartRate' => (string) mt_rand(65, 95),
        'weight' => (string) mt_rand($age < 18 ? 15 : 45, $age < 18 ? 45 : 85),
        'height' => (string) mt_rand($age < 18 ? 90 : 150, $age < 18 ? 150 : 175),
        'bmi' => '',
    ];
}

function writeAudit(string $actorUid, string $actorName, string $actorRole, string $action, string $module, string $details, string $timestamp): void
{
    global $firestore;
    $firestore->addDocument('audit_logs', [
        'actorUid' => $actorUid, 'actorName' => $actorName, 'actorRole' => $actorRole,
        'action' => $action, 'module' => $module, 'details' => $details, 'status' => 'success',
        'timestamp' => $timestamp,
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
}

function renderXrayReportPdf(string $patientName, string $examName, string $bodyPart, array $findings, string $impression, string $date, string $technologist): string
{
    $rows = implode('', array_map(fn ($f) => '<li>' . htmlspecialchars($f) . '</li>', $findings));
    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
        . 'body{font-family:Arial,Helvetica,sans-serif;color:#111;max-width:720px;margin:32px auto;padding:0 24px;}'
        . '.hdr{text-align:center;margin-bottom:22px;}.hdr h1{font-size:20px;font-weight:800;margin:0 0 2px;}.hdr h2{font-size:13px;font-weight:600;margin:0;}'
        . 'table{width:100%;border-collapse:collapse;margin-bottom:22px;}td{border:1px solid #111;padding:8px 10px;font-size:13px;}td span{display:block;font-size:10px;color:#444;margin-bottom:6px;}'
        . '.title{text-align:center;margin-bottom:18px;font-size:16px;font-weight:800;text-decoration:underline;}'
        . 'h3{font-size:13px;margin:0 0 6px;}ul{margin:0 0 18px;padding-left:20px;font-size:12.5px;}.imp{font-size:13px;margin-bottom:40px;}.sign{text-align:right;font-size:12.5px;}'
        . '.sign .line{display:inline-block;width:240px;border-top:1px solid #111;padding-top:4px;}'
        . '</style></head><body>'
        . '<div class="hdr"><h1>LIPA CITY HEALTH OFFICE</h1><h2>RADIOLOGY DEPARTMENT</h2></div>'
        . '<table><tr><td style="width:65%;"><span>Patient</span>' . htmlspecialchars($patientName) . '</td><td><span>Date</span>' . htmlspecialchars($date) . '</td></tr></table>'
        . '<div class="title">' . htmlspecialchars(strtoupper($examName)) . '</div>'
        . '<h3>Findings</h3><ul>' . $rows . '</ul>'
        . '<div class="imp"><strong>Impression:</strong> ' . htmlspecialchars($impression) . '</div>'
        . '<div class="sign"><span class="line">' . htmlspecialchars($technologist) . ' — Radiologic Technologist</span></div>'
        . '</body></html>';

    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    return $dompdf->output();
}

// --- Build the day-by-day plan ---------------------------------------------
$plan = [];
$usedCodes = [];
for ($day = 1; $day <= 30; $day++) {
    $date = sprintf('2026-11-%02d', $day);
    $dow = (int) date('N', strtotime($date)); // 1=Mon..7=Sun
    $baseCount = $dow >= 6 ? mt_rand(2, 4) : mt_rand(5, 9); // weekday vs weekend
    for ($i = 0; $i < $baseCount; $i++) {
        $plan[] = ['date' => $date, 'day' => $day];
    }
}
// ~30% of this plan uses a chronic-cohort returning patient (Scenario 5); the rest mix new/returning.
echo "Planned " . count($plan) . " November consultations (" . (30) . " days).\n";

if (!$apply) {
    echo "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$firstNames = ['Maria', 'Jose', 'Juan', 'Ana', 'Pedro', 'Rosa', 'Antonio', 'Carmen', 'Francisco', 'Luz', 'Manuel', 'Elena', 'Ricardo', 'Teresa', 'Eduardo', 'Josefina', 'Roberto', 'Corazon', 'Miguel', 'Angelica'];
$lastNames = ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Garcia', 'Mendoza', 'Torres', 'Flores', 'Ramos', 'Aquino', 'Castillo', 'Dizon', 'Fernandez', 'Pascual', 'Villanueva'];

$created = ['consultations' => 0, 'patients' => 0, 'medications' => 0, 'lab_results' => 0, 'xray_results' => 0, 'audit_logs' => 0];

foreach ($plan as $item) {
    $date = $item['date'];
    $day = $item['day'];
    $weights = dayDiagnosisWeights($day);
    $dxKey = weightedPick($weights);
    $dx = $diagnoses[$dxKey];

    $useChronic = ($dxKey === 'HTN' || $dxKey === 'DM') && $chronicCohort !== [] && mt_rand(1, 100) <= 70;
    $isNewPatient = !$useChronic && mt_rand(1, 100) <= 30;

    if ($useChronic) {
        $patient = $chronicCohort[array_rand($chronicCohort)];
        $patientId = $patient['id'];
        $patientName = $patient['name'];
        $age = $patient['age'];
    } elseif (!$isNewPatient && $returningPool !== []) {
        $patient = $returningPool[array_rand($returningPool)];
        $patientId = $patient['id'];
        $patientName = $patient['name'];
        $age = $patient['age'];
    } else {
        // New patient, registered same day as this visit.
        $age = mt_rand(1, 85);
        $birthDate = date('Y-m-d', strtotime("$date -{$age} years -" . mt_rand(0, 300) . ' days'));
        $gender = mt_rand(0, 1) ? 'Male' : 'Female';
        $first = $firstNames[array_rand($firstNames)];
        $last = $lastNames[array_rand($lastNames)];
        $patientName = "$first $last";
        $barangay = ($dxKey === 'Dengue' && mt_rand(1, 100) <= 70) ? $dengueBarangays[array_rand($dengueBarangays)] : weightedPick($barangayWeights);
        $staff = $healthcareStaff[array_rand($healthcareStaff)];
        $patientId = $firestore->addDocument('patients', [
            'name' => $patientName, 'firstName' => $first, 'middleName' => null, 'lastName' => $last,
            'birthDate' => $birthDate, 'age' => $age, 'gender' => $gender,
            'civilStatus' => $age < 18 ? 'Single' : (mt_rand(1, 100) <= 60 ? 'Married' : 'Single'),
            'occupation' => $age < 18 ? null : ['Farmer', 'Vendor', 'Driver', 'Teacher', 'Laborer', 'Housewife', 'Office Worker'][array_rand(['Farmer', 'Vendor', 'Driver', 'Teacher', 'Laborer', 'Housewife', 'Office Worker'])],
            'philhealthPin' => null, 'contact' => '09' . mt_rand(100000000, 999999999), 'guardianPhone' => $age < 18 ? '09' . mt_rand(100000000, 999999999) : null,
            'email' => null, 'address' => 'Purok ' . mt_rand(1, 7), 'barangay' => $barangay, 'city' => 'Lipa City',
            'facility' => 'North Super Health Center', 'bloodType' => null, 'consentShareInfo' => true,
            'primaryPhysician' => null, 'dateRegistered' => date('c', strtotime($date . ' ' . sprintf('%02d:%02d', mt_rand(8, 16), mt_rand(0, 59)))),
            'registeredBy' => $staff['uid'], 'lastVisit' => $date,
            'intakeVitals' => ['dateTimeTaken' => $date, 'bloodPressureSystolic' => '', 'bloodPressureDiastolic' => '', 'heartRate' => '', 'temperature' => '', 'weight' => '', 'height' => '', 'bmi' => ''],
            'visitType' => 'walk_in', 'initialReasonForVisit' => $dx['label'], 'associatedSymptoms' => null, 'medicationNotes' => null,
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
        $created['patients']++;
        writeAudit($staff['uid'], $staff['name'], 'Healthcare Staff', 'created', 'Patient Management', "Registered new patient \"$patientName\".", date('c', strtotime("$date 09:00")));
        $created['audit_logs']++;
    }

    $doctor = $doctors[array_rand($doctors)];
    $hour = mt_rand(8, 16);
    $minute = mt_rand(0, 59);
    $dateTime = "$date " . sprintf('%02d:%02d', $hour, $minute);
    $code = nextConsultationCode($usedCodes);
    $vitals = randomVitals($age, $dxKey === 'HTN');

    $labTests = $dx['lab'] !== null ? [$dx['lab']] : [];
    $xrayExams = $dx['xray'] !== null ? [$dx['xray']] : [];
    $nextRouting = $labTests !== [] ? 'laboratory' : ($xrayExams !== [] ? 'xray' : 'pharmacy');

    $medications = [[
        'type' => 'medication', 'name' => $dx['med'], 'dosage' => $dx['dose'], 'quantity' => '1 box',
        'frequency' => $dx['freq'], 'duration' => $dx['dur'], 'route' => 'Oral', 'instructions' => '',
    ]];

    $consultId = $firestore->addDocument('consultations', [
        'consultationCode' => $code, 'patientId' => $patientId, 'patientName' => $patientName,
        'consultationType' => mt_rand(1, 100) <= 85 ? 'walk_in' : 'follow_up',
        'dateTime' => $dateTime, 'assignedPersonnel' => $doctor['name'],
        'chiefComplaint' => $dx['label'], 'priority' => $age >= 60 ? 'senior' : null,
        'nextFollowUp' => !empty($dx['maintenance']) ? date('Y-m-d', strtotime("$date +30 days")) : null,
        'notes' => null, 'vitals' => $vitals, 'status' => 'completed', 'createdAt' => date('c', strtotime($dateTime)),
        'createdBy' => $doctor['uid'], 'endedAt' => date('c', strtotime("$dateTime +20 minutes")),
        'historyOfPresentIllness' => null, 'reviewOfSymptoms' => null, 'diagnosis' => $dx['label'],
        'prescriptionHtml' => null, 'medications' => $medications, 'nextRouting' => $nextRouting,
        'needsFollowUp' => !empty($dx['maintenance']), 'labTests' => $labTests, 'xrayExams' => $xrayExams, 'doctorNotes' => null,
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
    $created['consultations']++;
    writeAudit($doctor['uid'], $doctor['name'], 'Doctor', 'created', 'Consultations', "Completed consultation $code for $patientName.", date('c', strtotime($dateTime)));
    $created['audit_logs']++;

    // medical_records
    $firestore->addDocument('medical_records', [
        'patientId' => $patientId, 'type' => 'consultation', 'title' => 'Consultation — ' . $dx['label'],
        'date' => $date, 'time' => date('g:i A', strtotime($dateTime)), 'provider' => $doctor['name'],
        'facility' => 'North Super Health Center', 'chiefComplaint' => $dx['label'], 'diagnosis' => $dx['label'], 'vitals' => $vitals,
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);

    // Patient lastVisit refresh
    $patientDoc = $firestore->getDocument('patients', $patientId);
    if ($patientDoc !== null) {
        $firestore->setDocument('patients', $patientId, array_merge($patientDoc, ['lastVisit' => $date]));
    }

    // Medication + real FEFO stock decrement + pharmacy_orders + audit
    if (isset($medicinesByName[$dx['med']])) {
        $med = $medicinesByName[$dx['med']];
        $durationFields = hc_build_prescribed_medication_fields($date, $dx['dur']);
        $medId = $firestore->addDocument('medications', [
            'patientId' => $patientId, 'name' => $dx['med'], 'category' => $med['category'], 'dosage' => $dx['dose'],
            'quantity' => null, 'frequency' => $dx['freq'], 'route' => 'Oral', 'indication' => $dx['label'],
            'startDate' => $date, 'endDate' => $durationFields['endDate'], 'endDateNote' => null,
            'duration' => $durationFields['duration'], 'durationDays' => $durationFields['durationDays'],
            'isMaintenance' => $durationFields['isMaintenance'], 'prescribedBy' => $doctor['name'], 'notes' => null,
            'status' => 'active', 'consultationId' => $consultId, 'consultationCode' => $code,
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
        $created['medications']++;
        hc_record_medication_history($patientId, 'Prescribed', $dx['med'] . ' ' . $dx['dose'] . ' — ' . $dx['freq'], 'blue', $medId);

        $pharmacist = $pharmacists[array_rand($pharmacists)];
        $qty = mt_rand(10, 30);
        if ($med['stock'] >= $qty) {
            hc_decrement_medicine_stock_fefo($med['id'], $qty);
            $medicinesByName[$dx['med']]['stock'] -= $qty;
        }
        $firestore->addDocument('pharmacy_orders', [
            'patientId' => $patientId, 'patientName' => $patientName, 'consultationId' => $consultId,
            'medicineId' => $med['id'], 'medicineName' => $dx['med'], 'quantity' => $qty, 'status' => 'dispensed',
            'orderedAt' => date('c', strtotime($dateTime)), 'dispensedAt' => date('c', strtotime("$dateTime +1 hour")),
            'dispensedBy' => $pharmacist['name'], 'source' => 'prescription',
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
        writeAudit($pharmacist['uid'], $pharmacist['name'], 'Pharmacist', 'updated', 'Prescription Queue', "Dispensed {$dx['med']} x{$qty} for $patientName.", date('c', strtotime("$dateTime +1 hour")));
        $created['audit_logs']++;
    }

    // Lab result (completed, with real PDF attachment)
    foreach ($labTests as $testName) {
        $medTech = $medTechs[array_rand($medTechs)];
        $isAbnormal = $dxKey === 'Dengue' || $dxKey === 'Pneumonia' ? mt_rand(1, 100) <= 60 : mt_rand(1, 100) <= 15;
        $resultGroups = $testName === 'CBC (Complete Blood Count)' ? [
            'group1_name' => 'Hematology',
            'group1_rows' => [
                ['test' => 'Hemoglobin', 'result' => $isAbnormal ? '11.8' : '14.2', 'unit' => 'g/dL', 'range' => '13.5-17.5', 'interpretation' => $isAbnormal ? 'Low' : 'Normal'],
                ['test' => 'WBC Count', 'result' => $isAbnormal ? '3.2' : '7.5', 'unit' => 'x10^9/L', 'range' => '4.0-11.0', 'interpretation' => $isAbnormal ? 'Low' : 'Normal'],
                ['test' => 'Platelet Count', 'result' => $isAbnormal ? '95' : '280', 'unit' => 'x10^9/L', 'range' => '150-400', 'interpretation' => $isAbnormal ? 'Low' : 'Normal'],
            ],
        ] : [
            'group1_name' => 'Clinical Chemistry',
            'group1_rows' => [['test' => $testName, 'result' => $isAbnormal ? '145' : '95', 'unit' => 'mg/dL', 'range' => '70-110', 'interpretation' => $isAbnormal ? 'High' : 'Normal']],
        ];
        $interpretation = $isAbnormal ? 'Findings consistent with ' . $dx['label'] . '; correlate clinically.' : 'Within normal limits.';
        $patientForPdf = hc_get_patient_profile($patientId);
        $html = hc_build_lab_result_report_html($patientForPdf ?? ['name' => $patientName], ['testName' => $testName, 'interpretation' => $interpretation, 'resultGroups' => $resultGroups], $medTech['name']);
        $pdf = hc_render_lab_result_report_pdf($html);
        $storedFileName = bin2hex(random_bytes(16)) . '.pdf';
        file_put_contents(hc_document_storage_dir() . '/' . $storedFileName, $pdf);
        $sizeBytes = filesize(hc_document_storage_dir() . '/' . $storedFileName);
        $downloadName = hc_lab_test_display_name($testName) . ' Report - ' . $patientName . '.pdf';

        $firestore->addDocument('lab_results', [
            'patientId' => $patientId, 'testName' => $testName, 'testType' => 'Laboratory',
            'orderedBy' => $doctor['name'], 'orderedDate' => $date, 'orderedTime' => date('g:i A', strtotime($dateTime)),
            'completedDate' => $date, 'completedTime' => date('g:i A', strtotime("$dateTime +2 hours")),
            'facility' => 'North Super Health Center', 'status' => 'completed', 'specimenType' => 'Blood',
            'remarks' => null, 'clinicalNotes' => "Ordered during consultation $code.", 'sourceConsultationId' => $consultId,
            'attachedFileName' => $downloadName, 'attachedFileSize' => hc_format_file_size($sizeBytes), 'storedFileName' => $storedFileName,
            'resultBadgeLabel' => $isAbnormal ? 'Abnormal' : 'Normal', 'resultBadgeColor' => $isAbnormal ? '#D93025' : '#1E8E3E',
            'interpretation' => $interpretation, 'resultGroups' => $resultGroups,
            'assignedToUid' => $medTech['uid'], 'assignedToName' => $medTech['name'],
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
        $firestore->addDocument('patient_documents', [
            'patientId' => $patientId, 'name' => $downloadName, 'fileType' => 'pdf', 'category' => 'laboratory_result',
            'description' => hc_lab_test_display_name($testName) . ' laboratory report, automatically filed when the result was completed.',
            'uploadedBy' => $medTech['name'], 'uploadDate' => $date, 'uploadTime' => date('g:i A', strtotime("$dateTime +2 hours")),
            'storedFileName' => $storedFileName, 'sizeBytes' => $sizeBytes,
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
        $created['lab_results']++;
        writeAudit($medTech['uid'], $medTech['name'], 'Medical Technologist', 'updated', 'Laboratory & X-ray', "Completed $testName for $patientName.", date('c', strtotime("$dateTime +2 hours")));
        $created['audit_logs']++;
    }

    // X-ray result (completed, with real PDF report attachment)
    foreach ($xrayExams as $examName) {
        $radTech = $radTechs[array_rand($radTechs)];
        $isAbnormal = $dxKey === 'Pneumonia' ? mt_rand(1, 100) <= 70 : mt_rand(1, 100) <= 10;
        $bodyPart = $examName === 'Chest X-ray' ? 'Chest' : 'Spine';
        $findings = $isAbnormal
            ? ['Increased bronchovascular markings noted.', 'Patchy infiltrates in the lower lung fields.']
            : ['No significant abnormality noted.', 'Heart size and lung fields are within normal limits.'];
        $impression = $isAbnormal ? 'Findings consistent with ' . $dx['label'] . '.' : 'Unremarkable study.';
        $pdf = renderXrayReportPdf($patientName, $examName, $bodyPart, $findings, $impression, $date, $radTech['name']);
        $storedFileName = bin2hex(random_bytes(16)) . '.pdf';
        file_put_contents(hc_xray_result_storage_dir() . '/' . $storedFileName, $pdf);
        $sizeBytes = filesize(hc_xray_result_storage_dir() . '/' . $storedFileName);
        $downloadName = $examName . ' Report - ' . $patientName . '.pdf';

        $firestore->addDocument('xray_results', [
            'patientId' => $patientId, 'examName' => $examName, 'bodyPart' => $bodyPart,
            'orderedBy' => $doctor['name'], 'orderedDate' => $date, 'orderedTime' => date('g:i A', strtotime($dateTime)),
            'completedDate' => $date, 'completedTime' => date('g:i A', strtotime("$dateTime +90 minutes")),
            'facility' => 'North Super Health Center', 'status' => 'completed', 'sourceConsultationId' => $consultId,
            'findings' => $findings, 'impression' => $impression,
            'attachedFileName' => $downloadName, 'attachedFileSize' => hc_format_file_size($sizeBytes), 'storedFileName' => $storedFileName,
            'completedByUid' => $radTech['uid'], 'completedByName' => $radTech['name'],
            'assignedToUid' => $radTech['uid'], 'assignedToName' => $radTech['name'],
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
        $firestore->addDocument('patient_documents', [
            'patientId' => $patientId, 'name' => $downloadName, 'fileType' => 'pdf', 'category' => 'imaging',
            'description' => $examName . ', automatically filed when the result was completed.',
            'uploadedBy' => $radTech['name'], 'uploadDate' => $date, 'uploadTime' => date('g:i A', strtotime("$dateTime +90 minutes")),
            'storedFileName' => $storedFileName, 'sizeBytes' => $sizeBytes,
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);
        $created['xray_results']++;
        writeAudit($radTech['uid'], $radTech['name'], 'Radiologic Technologist', 'updated', 'Laboratory & X-ray', "Completed $examName for $patientName.", date('c', strtotime("$dateTime +90 minutes")));
        $created['audit_logs']++;
    }
}

// A small set of December 1st scheduled (pending) follow-ups for the chronic cohort only.
$decCount = 0;
foreach (array_slice($chronicCohort, 0, 12) as $patient) {
    $doctor = $doctors[array_rand($doctors)];
    $code = nextConsultationCode($usedCodes);
    $dateTime = '2026-12-01 ' . sprintf('%02d:%02d', mt_rand(8, 16), mt_rand(0, 59));
    $firestore->addDocument('consultations', [
        'consultationCode' => $code, 'patientId' => $patient['id'], 'patientName' => $patient['name'],
        'consultationType' => 'follow_up', 'dateTime' => $dateTime, 'assignedPersonnel' => $doctor['name'],
        'chiefComplaint' => 'Scheduled chronic-disease follow-up', 'priority' => null, 'nextFollowUp' => null,
        'notes' => null, 'vitals' => ['temperature' => '', 'bloodPressureSystolic' => '', 'bloodPressureDiastolic' => '', 'heartRate' => '', 'weight' => '', 'height' => '', 'bmi' => ''],
        'status' => 'pending', 'createdAt' => date('c', strtotime('2026-11-28')), 'createdBy' => $doctor['uid'],
        'isSampleData' => true, 'dataSource' => 'capstone-2026',
    ]);
    $decCount++;
}

echo "\nCreated:\n";
foreach ($created as $k => $v) echo "  $k: $v\n";
echo "  consultations (Dec 1, scheduled/pending): $decCount\n";
