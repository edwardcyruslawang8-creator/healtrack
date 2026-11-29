<?php
/**
 * =====================================================================
 * Update Patient (api/update-patient.php)
 * ---------------------------------------------------------------------
 * Called by assets/js/edit-patient.js (the "Edit" button on every
 * role's patient_profile.php header card —
 * includes/shared/edit_patient_modal.php). Updates only the real
 * demographic fields that modal edits (name parts, phone, civil
 * status, occupation, address/barangay/city) on the existing
 * patients/{id} doc — same read-existing-doc-then-merge-then-
 * setDocument() pattern api/update-profile-settings.php already uses,
 * so vitals, consent, facility, and everything else on the doc
 * survives untouched.
 *
 * Any role that can view a patient profile may edit these fields here
 * (subadmin, healthcare_staff, doctor) — broader than
 * api/create-patient.php's own create-only gate (healthcare_staff/
 * doctor), since correcting an existing patient's on-file details is a
 * different, lower-risk action than registering a brand-new chart.
 *
 * Business rule: the patient's name (first/middle/last) may only be
 * changed in the SAME request as a real Civil Status change — enforced
 * here (the authoritative check) and nudged in the UI by
 * includes/shared/edit_patient_modal.php's disabled name fields /
 * assets/js/edit-patient.js's unlock-on-civil-status-change behavior.
 * =====================================================================
 */

session_start();

require_once __DIR__ . '/../config/firebase.php'; // $firestore
require_once __DIR__ . '/../includes/shared/audit_log_writer.php'; // write_audit_log()

header('Content-Type: application/json');

if (!in_array($_SESSION['role'] ?? null, ['subadmin', 'healthcare_staff', 'doctor'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Not authorized.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true) ?? [];

$patientId = trim((string) ($body['patientId'] ?? ''));
if ($patientId === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Missing patient.']);
    exit;
}

$existing = $firestore->getDocument('patients', $patientId);
if ($existing === null) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Patient not found.']);
    exit;
}

$firstName = trim((string) ($body['firstName'] ?? ''));
$middleName = trim((string) ($body['middleName'] ?? ''));
$lastName = trim((string) ($body['lastName'] ?? ''));
$phone = trim((string) ($body['phone'] ?? ''));
$civilStatus = trim((string) ($body['civilStatus'] ?? ''));
$occupation = trim((string) ($body['occupation'] ?? ''));
$address = trim((string) ($body['address'] ?? ''));
$barangay = trim((string) ($body['barangay'] ?? ''));
$city = trim((string) ($body['city'] ?? ''));

// Same required-field set as api/create-patient.php's Personal
// Information / Address Information sections (minus birth date/sex/
// consent, which this form doesn't touch at all).
if ($firstName === '' || $lastName === '' || $civilStatus === '' || $phone === ''
    || $address === '' || $barangay === '' || $city === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please fill out every required field.']);
    exit;
}

if (!in_array($civilStatus, ['Single', 'Married', 'Widowed', 'Separated'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please select a valid civil status.']);
    exit;
}

// Same real 11 barangays this facility covers — see
// includes/medical-staff/add_patient_modal.php's own header comment.
if (!in_array($barangay, ['Balintawak', 'Bugtong', 'Bulacnin', 'Dagatan', 'Inosluban', 'Lumbang', 'Marawoy', 'Plaridel', 'Pusil', 'San Lucas', 'Talisay'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please select a valid barangay.']);
    exit;
}

// The patient's name may only change alongside a real Civil Status
// change (business rule) — re-checked here as the authoritative check,
// since includes/shared/edit_patient_modal.php's disabled name fields/
// assets/js/edit-patient.js's unlock-on-civil-status-change logic is
// only a UI nudge, trivially bypassable client-side (devtools, a
// hand-crafted fetch call).
$existingFirstName = trim((string) ($existing['firstName'] ?? ''));
$existingMiddleName = trim((string) ($existing['middleName'] ?? ''));
$existingLastName = trim((string) ($existing['lastName'] ?? ''));
$existingCivilStatus = trim((string) ($existing['civilStatus'] ?? ''));

$nameChanged = $firstName !== $existingFirstName || $middleName !== $existingMiddleName || $lastName !== $existingLastName;
$civilStatusChanged = $civilStatus !== $existingCivilStatus;

if ($nameChanged && !$civilStatusChanged) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'The patient\'s name can only be changed together with Civil Status — please also change Civil Status, or leave Name as-is.']);
    exit;
}

$fullName = trim(preg_replace('/\s+/', ' ', $firstName . ' ' . $middleName . ' ' . $lastName));

$changes = [
    'firstName' => $firstName,
    'middleName' => $middleName !== '' ? $middleName : null,
    'lastName' => $lastName,
    'name' => $fullName,
    'contact' => $phone,
    'civilStatus' => $civilStatus,
    'occupation' => $occupation !== '' ? $occupation : null,
    'address' => $address,
    'barangay' => $barangay,
    'city' => $city,
];

$updated = array_merge($existing, $changes);
$saved = $firestore->setDocument('patients', $patientId, $updated);

if (!$saved) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not save these changes. Please try again.']);
    exit;
}

write_audit_log('updated', 'Patient Management', 'Updated patient info for "' . $fullName . '".');

echo json_encode(['success' => true]);
