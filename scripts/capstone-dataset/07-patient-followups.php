<?php
/**
 * =====================================================================
 * Capstone dataset — follow-up visits for the 41 new patients
 * (scripts/capstone-dataset/07-patient-followups.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent via a dedicated
 * consultations.followupBatch marker (03-november-activity.php's own
 * consultations are never touched/counted by this check, so this can
 * run safely after it).
 *
 * User review found EVERY one of the 41 new patients 03-november-
 * activity.php created had exactly one consultation ever — vs. the
 * real system-wide average of 2.75 (75.5% of the pre-existing 1,516
 * patients have more than one). A brand-new single-visit patient is
 * realistic on its own, but all 41 landing on exactly 1 read as a
 * structural gap, not real variation. This adds a second (and
 * sometimes third) visit for a realistic majority of them, reusing
 * the exact same diagnosis catalog, staff rosters, and real
 * business-logic functions (FEFO stock decrement, real lab/x-ray PDF
 * attachments) 03-november-activity.php already used — see that
 * file's own header comment for what each of those does.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php';
require_once __DIR__ . '/../../includes/firestore/patients.php';
require_once __DIR__ . '/../../includes/firestore/medications.php';
require_once __DIR__ . '/../../includes/firestore/medicine_batches.php';
require_once __DIR__ . '/../../includes/shared/lab_test_names.php';
require_once __DIR__ . '/../../includes/shared/lab_result_report.php';
require_once __DIR__ . '/../../includes/shared/lab_result_attachment.php';
require_once __DIR__ . '/../../includes/shared/document_storage.php';
require_once __DIR__ . '/../../includes/shared/xray_result_storage.php';
require_once __DIR__ . '/../../vendor/autoload.php';

$apply = in_array('--apply', $argv, true);
$DATA_SOURCE = 'capstone-2026';
$FOLLOWUP_MARKER = 'followupBatch1';

foreach ($firestore->listDocuments('consultations') as $doc) {
    if (($doc['fields'][$FOLLOWUP_MARKER] ?? false) === true) {
        echo "Already run once. Nothing to do.\n";
        exit(0);
    }
}

// Same diagnosis catalog as 03-november-activity.php (kept in sync by
// hand — duplicated rather than required as a library, since that
// script isn't written as one).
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
$labelToKey = [];
foreach ($diagnoses as $key => $dx) $labelToKey[$dx['label']] = $key;
$acuteKeys = ['URTI', 'ILI', 'Pneumonia', 'Dengue', 'AGE', 'Dermatitis', 'Headache', 'LBP']; // never re-rolled onto HTN/DM for a patient whose first visit wasn't already chronic

$doctors = []; $healthcareStaff = []; $pharmacists = []; $medTechs = []; $radTechs = [];
foreach ($firestore->listDocuments('users') as $doc) {
    $f = $doc['fields'];
    if (($f['facility'] ?? '') !== 'North Super Health Center' || ($f['status'] ?? '') !== 'active') continue;
    $entry = ['uid' => $doc['id'], 'name' => $f['name'] ?? ''];
    switch ($f['role'] ?? '') {
        case 'doctor': $doctors[] = $entry; break;
        case 'healthcare_staff': $healthcareStaff[] = $entry; break;
        case 'pharmacist': $pharmacists[] = $entry; break;
        case 'medical_technician': $medTechs[] = $entry; break;
        case 'radio_technologist': $radTechs[] = $entry; break;
    }
}
if ($doctors === [] || $pharmacists === [] || $medTechs === [] || $radTechs === []) {
    exit("Missing required staff roles at North Super Health Center.\n");
}

$medicinesByName = [];
foreach ($firestore->listDocuments('medicines') as $doc) {
    $f = $doc['fields'];
    if (!empty($f['archived']) || ($f['type'] ?? '') !== 'medicine') continue;
    $medicinesByName[$f['name']] = ['id' => $doc['id'], 'category' => $f['category'] ?? 'Uncategorized', 'stock' => (int) ($f['currentStock'] ?? 0)];
}

$newPatients = [];
foreach ($firestore->listDocuments('patients') as $doc) {
    $f = $doc['fields'];
    if (($f['dataSource'] ?? '') !== $DATA_SOURCE) continue;
    $newPatients[] = [
        'id' => $doc['id'], 'name' => $f['name'] ?? '', 'age' => hc_calculate_age((string) ($f['birthDate'] ?? '')),
        'dateRegistered' => substr((string) ($f['dateRegistered'] ?? ''), 0, 10),
        'initialReasonForVisit' => $f['initialReasonForVisit'] ?? '',
    ];
}
echo 'New patients found: ' . count($newPatients) . "\n";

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
    return [
        'temperature' => (string) (mt_rand(365, 375) / 10),
        'bloodPressureSystolic' => (string) $sys, 'bloodPressureDiastolic' => (string) $dia,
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
        'timestamp' => $timestamp, 'isSampleData' => true, 'dataSource' => 'capstone-2026',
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

// --- Build the plan: for each patient, 0-2 follow-ups -----------------
$plan = []; // patientId => list of ['date'=>..., 'dxKey'=>..., 'pending'=>bool]
$pendingCount = 0;
foreach ($newPatients as $p) {
    if (mt_rand(1, 100) > 70) continue; // ~30% stay single-visit, matching real variation rather than forcing 100%

    $isChronicStart = isset($labelToKey[$p['initialReasonForVisit']]) && in_array($labelToKey[$p['initialReasonForVisit']], ['HTN', 'DM'], true);
    $numFollowups = mt_rand(1, 100) <= 75 ? 1 : 2;

    $regTs = strtotime($p['dateRegistered']);
    $cursor = $regTs;
    $visits = [];
    for ($i = 0; $i < $numFollowups; $i++) {
        $gapDays = $isChronicStart ? mt_rand(25, 35) : mt_rand(5, 21);
        $cursor = strtotime("+$gapDays days", $cursor);
        $dxKey = $isChronicStart
            ? $labelToKey[$p['initialReasonForVisit']]
            : (mt_rand(1, 100) <= 50 && isset($labelToKey[$p['initialReasonForVisit']]) ? $labelToKey[$p['initialReasonForVisit']] : $acuteKeys[array_rand($acuteKeys)]);

        if ($cursor <= strtotime('2026-11-30')) {
            $visits[] = ['date' => date('Y-m-d', $cursor), 'dxKey' => $dxKey, 'pending' => false];
        } elseif (!$isChronicStart || $i === 0) {
            // Doesn't fit in November — schedule it as a Dec 1 pending
            // follow-up instead (same convention 03-november-activity.php
            // already uses for its chronic-cohort tail), at most once per
            // patient, then stop (no point stacking more past it).
            $visits[] = ['date' => '2026-12-01', 'dxKey' => $dxKey, 'pending' => true];
            $pendingCount++;
            break;
        } else {
            break;
        }
    }
    if ($visits !== []) $plan[$p['id']] = $visits;
}
$totalVisits = array_sum(array_map('count', $plan));
echo 'Patients getting a follow-up: ' . count($plan) . ' / ' . count($newPatients) . "\n";
echo "Total follow-up visits planned: $totalVisits (of which pending/Dec 1: $pendingCount)\n";

if (!$apply) {
    echo "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$usedCodes = [];
foreach ($firestore->listDocuments('consultations') as $doc) {
    $usedCodes[] = $doc['fields']['consultationCode'] ?? '';
}
$byId = [];
foreach ($newPatients as $p) $byId[$p['id']] = $p;

$created = ['consultations' => 0, 'medications' => 0, 'lab_results' => 0, 'xray_results' => 0, 'audit_logs' => 0, 'pending' => 0];

foreach ($plan as $patientId => $visits) {
    $p = $byId[$patientId];
    foreach ($visits as $visit) {
        $dx = $diagnoses[$visit['dxKey']];
        $doctor = $doctors[array_rand($doctors)];
        $code = nextConsultationCode($usedCodes);

        if ($visit['pending']) {
            $dateTime = $visit['date'] . ' ' . sprintf('%02d:%02d', mt_rand(8, 16), mt_rand(0, 59));
            $firestore->addDocument('consultations', [
                'consultationCode' => $code, 'patientId' => $patientId, 'patientName' => $p['name'],
                'consultationType' => 'follow_up', 'dateTime' => $dateTime, 'assignedPersonnel' => $doctor['name'],
                'chiefComplaint' => 'Scheduled follow-up — ' . $dx['label'], 'priority' => null, 'nextFollowUp' => null,
                'notes' => null, 'vitals' => ['temperature' => '', 'bloodPressureSystolic' => '', 'bloodPressureDiastolic' => '', 'heartRate' => '', 'weight' => '', 'height' => '', 'bmi' => ''],
                'status' => 'pending', 'createdAt' => date('c', strtotime('2026-11-28')), 'createdBy' => $doctor['uid'],
                'isSampleData' => true, 'dataSource' => 'capstone-2026', 'followupBatch1' => true,
            ]);
            $created['pending']++;
            continue;
        }

        $date = $visit['date'];
        $dateTime = $date . ' ' . sprintf('%02d:%02d', mt_rand(8, 16), mt_rand(0, 59));
        $vitals = randomVitals($p['age'], $visit['dxKey'] === 'HTN');
        $labTests = $dx['lab'] !== null ? [$dx['lab']] : [];
        $xrayExams = $dx['xray'] !== null ? [$dx['xray']] : [];
        $nextRouting = $labTests !== [] ? 'laboratory' : ($xrayExams !== [] ? 'xray' : 'pharmacy');
        $medications = [['type' => 'medication', 'name' => $dx['med'], 'dosage' => $dx['dose'], 'quantity' => '1 box', 'frequency' => $dx['freq'], 'duration' => $dx['dur'], 'route' => 'Oral', 'instructions' => '']];

        $consultId = $firestore->addDocument('consultations', [
            'consultationCode' => $code, 'patientId' => $patientId, 'patientName' => $p['name'],
            'consultationType' => 'follow_up', 'dateTime' => $dateTime, 'assignedPersonnel' => $doctor['name'],
            'chiefComplaint' => $dx['label'], 'priority' => $p['age'] >= 60 ? 'senior' : null,
            'nextFollowUp' => !empty($dx['maintenance']) ? date('Y-m-d', strtotime("$date +30 days")) : null,
            'notes' => null, 'vitals' => $vitals, 'status' => 'completed', 'createdAt' => date('c', strtotime($dateTime)),
            'createdBy' => $doctor['uid'], 'endedAt' => date('c', strtotime("$dateTime +20 minutes")),
            'historyOfPresentIllness' => null, 'reviewOfSymptoms' => null, 'diagnosis' => $dx['label'],
            'prescriptionHtml' => null, 'medications' => $medications, 'nextRouting' => $nextRouting,
            'needsFollowUp' => !empty($dx['maintenance']), 'labTests' => $labTests, 'xrayExams' => $xrayExams, 'doctorNotes' => null,
            'isSampleData' => true, 'dataSource' => 'capstone-2026', 'followupBatch1' => true,
        ]);
        $created['consultations']++;
        writeAudit($doctor['uid'], $doctor['name'], 'Doctor', 'created', 'Consultations', "Completed follow-up consultation $code for {$p['name']}.", date('c', strtotime($dateTime)));
        $created['audit_logs']++;

        $firestore->addDocument('medical_records', [
            'patientId' => $patientId, 'type' => 'consultation', 'title' => 'Consultation — ' . $dx['label'],
            'date' => $date, 'time' => date('g:i A', strtotime($dateTime)), 'provider' => $doctor['name'],
            'facility' => 'North Super Health Center', 'chiefComplaint' => $dx['label'], 'diagnosis' => $dx['label'], 'vitals' => $vitals,
            'isSampleData' => true, 'dataSource' => 'capstone-2026',
        ]);

        $patientDoc = $firestore->getDocument('patients', $patientId);
        if ($patientDoc !== null && (empty($patientDoc['lastVisit']) || $patientDoc['lastVisit'] < $date)) {
            $firestore->setDocument('patients', $patientId, array_merge($patientDoc, ['lastVisit' => $date]));
        }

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
                'patientId' => $patientId, 'patientName' => $p['name'], 'consultationId' => $consultId,
                'medicineId' => $med['id'], 'medicineName' => $dx['med'], 'quantity' => $qty, 'status' => 'dispensed',
                'orderedAt' => date('c', strtotime($dateTime)), 'dispensedAt' => date('c', strtotime("$dateTime +1 hour")),
                'dispensedBy' => $pharmacist['name'], 'source' => 'prescription',
                'isSampleData' => true, 'dataSource' => 'capstone-2026',
            ]);
            writeAudit($pharmacist['uid'], $pharmacist['name'], 'Pharmacist', 'updated', 'Prescription Queue', "Dispensed {$dx['med']} x{$qty} for {$p['name']}.", date('c', strtotime("$dateTime +1 hour")));
            $created['audit_logs']++;
        }

        foreach ($labTests as $testName) {
            $medTech = $medTechs[array_rand($medTechs)];
            $isAbnormal = $visit['dxKey'] === 'Dengue' || $visit['dxKey'] === 'Pneumonia' ? mt_rand(1, 100) <= 60 : mt_rand(1, 100) <= 15;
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
            $html = hc_build_lab_result_report_html($patientForPdf ?? ['name' => $p['name']], ['testName' => $testName, 'interpretation' => $interpretation, 'resultGroups' => $resultGroups], $medTech['name']);
            $pdf = hc_render_lab_result_report_pdf($html);
            $storedFileName = bin2hex(random_bytes(16)) . '.pdf';
            file_put_contents(hc_document_storage_dir() . '/' . $storedFileName, $pdf);
            $sizeBytes = filesize(hc_document_storage_dir() . '/' . $storedFileName);
            $downloadName = hc_lab_test_display_name($testName) . ' Report - ' . $p['name'] . '.pdf';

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
            writeAudit($medTech['uid'], $medTech['name'], 'Medical Technologist', 'updated', 'Laboratory & X-ray', "Completed $testName for {$p['name']}.", date('c', strtotime("$dateTime +2 hours")));
            $created['audit_logs']++;
        }

        foreach ($xrayExams as $examName) {
            $radTech = $radTechs[array_rand($radTechs)];
            $isAbnormal = $visit['dxKey'] === 'Pneumonia' ? mt_rand(1, 100) <= 70 : mt_rand(1, 100) <= 10;
            $bodyPart = $examName === 'Chest X-ray' ? 'Chest' : 'Spine';
            $findings = $isAbnormal
                ? ['Increased bronchovascular markings noted.', 'Patchy infiltrates in the lower lung fields.']
                : ['No significant abnormality noted.', 'Heart size and lung fields are within normal limits.'];
            $impression = $isAbnormal ? 'Findings consistent with ' . $dx['label'] . '.' : 'Unremarkable study.';
            $pdf = renderXrayReportPdf($p['name'], $examName, $bodyPart, $findings, $impression, $date, $radTech['name']);
            $storedFileName = bin2hex(random_bytes(16)) . '.pdf';
            file_put_contents(hc_xray_result_storage_dir() . '/' . $storedFileName, $pdf);
            $sizeBytes = filesize(hc_xray_result_storage_dir() . '/' . $storedFileName);
            $downloadName = $examName . ' Report - ' . $p['name'] . '.pdf';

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
            writeAudit($radTech['uid'], $radTech['name'], 'Radiologic Technologist', 'updated', 'Laboratory & X-ray', "Completed $examName for {$p['name']}.", date('c', strtotime("$dateTime +90 minutes")));
            $created['audit_logs']++;
        }
    }
}

echo "\nCreated:\n";
foreach ($created as $k => $v) echo "  $k: $v\n";
