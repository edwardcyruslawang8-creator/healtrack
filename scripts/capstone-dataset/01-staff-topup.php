<?php
/**
 * =====================================================================
 * Capstone dataset — staff top-up (scripts/capstone-dataset/01-staff-topup.php)
 * ---------------------------------------------------------------------
 * CLI-only, --apply/dry-run, idempotent (checks by email before
 * writing). The real `users` collection already has working North
 * Super Health Center staff, but consultation attribution in the
 * Sept-Nov 2026 window is 97% concentrated on just 2 doctors
 * ("Dr. Ramon Villareal", "Jake Sim") — this adds a small number of
 * additional named, real-shaped staff (same field shape as the real
 * `users/{uid}` doc: name/firstName/lastName/role/facility/jobTitle/
 * phone/email/status/createdAt) so later phases can distribute
 * November's activity more realistically. No Firebase Auth account is
 * created (these aren't meant to log in) — Firestore attribution only,
 * tagged isSampleData so they're identifiable/removable.
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/../../config/firebase.php'; // $firestore

$apply = in_array('--apply', $argv, true);

$newStaff = [
    ['firstName' => 'Marites', 'lastName' => 'Panganiban', 'role' => 'doctor', 'jobTitle' => 'Doctor'],
    ['firstName' => 'Noel', 'lastName' => 'Abrigo', 'role' => 'doctor', 'jobTitle' => 'Doctor'],
    ['firstName' => 'Grace', 'lastName' => 'Villamor', 'role' => 'healthcare_staff', 'jobTitle' => 'Healthcare Staff'],
    ['firstName' => 'Ronald', 'lastName' => 'Macatangay', 'role' => 'healthcare_staff', 'jobTitle' => 'Healthcare Staff'],
];

$existingEmails = [];
foreach ($firestore->listDocuments('users') as $doc) {
    $email = strtolower(trim((string) ($doc['fields']['email'] ?? '')));
    if ($email !== '') {
        $existingEmails[$email] = true;
    }
}

$plan = [];
foreach ($newStaff as $s) {
    $email = strtolower($s['firstName']) . '.' . strtolower($s['lastName']) . '@northsuperhealth.com';
    if (isset($existingEmails[$email])) {
        printf("SKIP (already exists) %s %s <%s>\n", $s['firstName'], $s['lastName'], $email);
        continue;
    }
    $plan[] = $s + ['email' => $email];
    printf("%-6s %s %s | %s | %s\n", $apply ? 'APPLY' : 'PLAN', $s['firstName'], $s['lastName'], $s['jobTitle'], $email);
}

echo "\n" . count($plan) . " staff doc(s) to create.\n";
if (!$apply || $plan === []) {
    echo $apply ? "Nothing to do.\n" : "Dry run — nothing written. Re-run with --apply to save.\n";
    exit(0);
}

$ok = 0;
foreach ($plan as $s) {
    $fullName = ($s['role'] === 'doctor' ? 'Dr. ' : '') . $s['firstName'] . ' ' . $s['lastName'];
    $doc = [
        'firstName' => $s['firstName'],
        'lastName' => $s['lastName'],
        'name' => $fullName,
        'role' => $s['role'],
        'jobTitle' => $s['jobTitle'],
        'facility' => 'North Super Health Center',
        'status' => 'active',
        'phone' => '0917 ' . random_int(100, 999) . ' ' . random_int(1000, 9999),
        'email' => $s['email'],
        'createdAt' => date('c', strtotime('2026-08-15')),
        'failedLoginAttempts' => 0,
        'lockedUntil' => null,
        'notificationsReadIds' => [],
        'notificationsDismissedIds' => [],
        'isSampleData' => true,
        'dataSource' => 'capstone-2026',
    ];
    if ($firestore->addDocument('users', $doc)) {
        $ok++;
        echo "OK    $fullName\n";
    } else {
        echo "FAILED $fullName\n";
    }
}
echo "Created $ok of " . count($plan) . ".\n";
