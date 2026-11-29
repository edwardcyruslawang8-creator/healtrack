<?php
/**
 * =====================================================================
 * Shared data layer — Patients
 * ---------------------------------------------------------------------
 * Pure Firestore-query functions for the real "patients" collection —
 * no role-awareness at all. Every role's page-data file (subadmin/,
 * medical-staff/, ...) calls these instead of each running its own
 * copy of the same listDocuments()/getDocument() + array_map/usort
 * chain. A patient looks the same to every role, so the query for one
 * only needs to exist once.
 *
 * Callers still own anything role-specific: which fields a page shows,
 * $_GET-driven search/filter/pagination, and how "not found" is
 * displayed.
 * =====================================================================
 */

require_once __DIR__ . '/../../config/firebase.php'; // $firestore

if (!function_exists('hc_format_patient_address')) {
    /**
     * A patient's full display address — street/purok line, then
     * "Brgy. <barangay>", then city — built from the separate
     * address/barangay/city fields the Add Patient modal saves. Every
     * address display and every patient search (Quick Search, Patient
     * Management) goes through this, so typing a barangay name finds
     * that barangay's patients.
     *
     * The barangay/city are skipped if either already appears in the
     * free-text address line (case-insensitive substring check) — a
     * real, confirmed gap this closes: the CURRENT Add Patient form
     * tells staff not to repeat barangay/city in the address line
     * (includes/medical-staff/add_patient_modal.php's own help text),
     * but older records typed the full address into that one field
     * anyway, so this always doubled it ("...Lipa City, Batangas, Brgy.
     * Balintawak, Lipa City"). Still appends both normally for the
     * common, correctly-split case — this only skips what's already
     * there, never drops a part that isn't, so patient search by
     * barangay name is unaffected either way.
     */
    function hc_format_patient_address(array $f): string
    {
        $address = trim((string) ($f['address'] ?? ''));
        $barangay = trim((string) ($f['barangay'] ?? ''));
        $city = trim((string) ($f['city'] ?? ''));

        $parts = array_filter([
            $address,
            ($barangay !== '' && stripos($address, $barangay) === false) ? 'Brgy. ' . $barangay : '',
            ($city !== '' && stripos($address, $city) === false) ? $city : '',
        ], fn ($part) => $part !== '');

        return $parts ? implode(', ', $parts) : '—';
    }
}

if (!function_exists('hc_get_patient_raw_fields')) {
    /**
     * The raw, unformatted doc fields an edit form needs (as typed,
     * before hc_get_patient_profile()'s own display formatting —
     * joined address, computed age, "(no name)" fallback, etc.) —
     * kept separate from that function so its existing, depended-on
     * return shape stays untouched. Used by
     * includes/shared/edit_patient_modal.php via each role's
     * patient_profile.php to pre-fill the Edit Patient form.
     */
    function hc_get_patient_raw_fields(string $id): ?array
    {
        global $firestore;

        if ($id === '') {
            return null;
        }

        $doc = $firestore->getDocument('patients', $id);
        if ($doc === null) {
            return null;
        }

        return [
            'firstName' => (string) ($doc['firstName'] ?? ''),
            'middleName' => (string) ($doc['middleName'] ?? ''),
            'lastName' => (string) ($doc['lastName'] ?? ''),
            'phone' => (string) ($doc['contact'] ?? ''),
            'civilStatus' => (string) ($doc['civilStatus'] ?? ''),
            'occupation' => (string) ($doc['occupation'] ?? ''),
            'address' => (string) ($doc['address'] ?? ''),
            'barangay' => (string) ($doc['barangay'] ?? ''),
            'city' => (string) ($doc['city'] ?? ''),
        ];
    }
}

if (!function_exists('hc_calculate_age')) {
    /**
     * Live age in whole years from a real 'Y-m-d' birthDate — computed
     * fresh every time this is called, not trusted from a stored 'age'
     * field. api/create-patient.php only ever wrote that field ONCE, at
     * registration — nothing refreshed it afterward, so a patient
     * registered at 17 would silently keep showing "17" years later.
     * Every real age read in this app goes through this now. Blank/
     * unparseable birthDate returns 0, the same honest-default
     * fallback the old stored field already used.
     */
    function hc_calculate_age(string $birthDateRaw): int
    {
        $ts = $birthDateRaw !== '' ? strtotime($birthDateRaw) : false;
        if ($ts === false) {
            return 0;
        }

        return (int) date_diff(date_create('@' . $ts), date_create('@' . time()))->y;
    }
}

if (!function_exists('hc_map_patient_summary_doc')) {
    /**
     * One raw patients/{id} doc -> the list-row shape Patient Management
     * pages need — used by hc_get_all_patients_summary() below.
     *
     * @return array{id: string, name: string, age: int, gender: string, contact: string, address: string, barangay: ?string, dateRegisteredRaw: string, dateRegistered: string, initialReasonForVisit: string, birthDate: string, facility: string, primaryPhysician: ?string, intakeVitals: array}
     */
    function hc_map_patient_summary_doc(array $doc): array
    {
        $f = $doc['fields'];

        return [
            'id' => $doc['id'],
            'name' => $f['name'] ?? '(no name)',
            'age' => hc_calculate_age((string) ($f['birthDate'] ?? '')),
            'gender' => $f['gender'] ?? '—',
            'contact' => $f['contact'] ?? '—',
            'address' => hc_format_patient_address($f),
            // The bare barangay on its own (null when not on file) — for
            // per-barangay breakdowns like Facility Analytics' Patients tab.
            'barangay' => trim((string) ($f['barangay'] ?? '')) !== '' ? trim((string) $f['barangay']) : null,
            'dateRegisteredRaw' => $f['dateRegistered'] ?? '',
            'dateRegistered' => isset($f['dateRegistered']) ? date('M j, Y', strtotime($f['dateRegistered'])) : '—',
            'initialReasonForVisit' => $f['initialReasonForVisit'] ?? '—',
            'birthDate' => isset($f['birthDate']) ? date('M j, Y', strtotime($f['birthDate'])) : '—',
            'facility' => $f['facility'] ?? '',
            // Informational only — the name of whoever registered this
            // patient (staff or doctor, api/create-patient.php sets this
            // unconditionally to $_SESSION['name']), not necessarily a
            // real doctor account. Shown on the Overview tab as
            // "Primary Physician"; does not gate who can view this
            // patient's chart.
            'primaryPhysician' => $f['primaryPhysician'] ?? null,
            // Registration-time Vital Signs snapshot (Add Patient
            // modal's Step 2) — used by medical-staff/consultations.php's
            // "Set Consultation" modal to auto-fill vitals ONLY when
            // this patient was registered earlier TODAY, so a same-day
            // walk-in doesn't need vitals taken twice within minutes
            // of each other. An older patient's stale intake reading
            // is never reused for a new visit.
            'intakeVitals' => is_array($f['intakeVitals'] ?? null) ? $f['intakeVitals'] : [],
            // Real "Share My Information" consent captured at registration
            // (Add Patient wizard's own Step — api/create-patient.php sets
            // this from the real $body['consent'] value). true = this
            // patient may be found/viewed from OTHER facilities too (see
            // api/quick-search-patients.php and every patient_profile_*_firestore.php's
            // own facility-match check) — false (the default) keeps this
            // patient strictly confined to their own registering facility,
            // same as every other patient before this field had any real
            // meaning.
            'consentShareInfo' => !empty($f['consentShareInfo']),
        ];
    }
}

if (!function_exists('hc_get_all_patients_summary')) {
    /**
     * Every patients/{id} doc in the list-row shape Patient Management
     * pages need, newest registration first — a full collection read.
     * Every role's Patient Management page calls this and then filters
     * the result to its own signed-in user's real facility (see e.g.
     * includes/medical-staff/patient_management_medstaff_firestore.php)
     * before doing anything else with it — a WHERE facility==X query
     * combined with ORDER BY dateRegistered would need a Firestore
     * composite index this project's service account has no permission
     * to deploy (confirmed live: a 400 FAILED_PRECONDITION asking for
     * one, then a 403 PERMISSION_DENIED attempting to create it), so
     * facility scoping happens in PHP over a full read instead of via a
     * narrower server-side query.
     *
     * @return array<int, array{id: string, name: string, age: int, gender: string, contact: string, address: string, dateRegisteredRaw: string, dateRegistered: string, initialReasonForVisit: string, birthDate: string, facility: string, intakeVitals: array}>
     */
    function hc_get_all_patients_summary(): array
    {
        global $firestore;

        $patients = array_map('hc_map_patient_summary_doc', $firestore->listDocuments('patients'));

        usort($patients, fn ($a, $b) => strcmp($b['dateRegisteredRaw'], $a['dateRegisteredRaw']));

        return $patients;
    }
}

if (!function_exists('hc_get_patient_profile')) {
    /**
     * One patient in the full Patient Profile header-card shape, or
     * null if $id is blank or doesn't match any real patient doc.
     *
     * @return array{id: string, name: string, gender: string, age: int, birthDate: string, phone: string, email: string, address: string, bloodType: string, civilStatus: string, occupation: string, registeredOn: string, lastVisit: string, primaryPhysician: string, facility: string}|null
     */
    function hc_get_patient_profile(string $id): ?array
    {
        global $firestore;

        if ($id === '') {
            return null;
        }

        $doc = $firestore->getDocument('patients', $id);
        if ($doc === null) {
            return null;
        }

        return [
            'id' => $id,
            'name' => $doc['name'] ?? '(no name)',
            'gender' => $doc['gender'] ?? '—',
            'age' => hc_calculate_age((string) ($doc['birthDate'] ?? '')),
            'birthDate' => isset($doc['birthDate']) ? date('M j, Y', strtotime($doc['birthDate'])) : '—',
            'phone' => $doc['contact'] ?? '—',
            // Only ever set for a patient registered as a minor (under
            // 18) — api/create-patient.php requires it in that case,
            // '' otherwise, same "blank hides the row" convention as
            // philhealthPin below.
            'guardianPhone' => (string) ($doc['guardianPhone'] ?? ''),
            'email' => $doc['email'] ?? '—',
            'address' => hc_format_patient_address($doc),
            'bloodType' => $doc['bloodType'] ?? '—',
            'civilStatus' => $doc['civilStatus'] ?? '—',
            'occupation' => $doc['occupation'] ?? '—',
            // Optional PhilHealth Identification Number (00-000000000-0) —
            // '' when not provided, so the profile can hide the row.
            'philhealthPin' => (string) ($doc['philhealthPin'] ?? ''),
            'registeredOn' => isset($doc['dateRegistered']) ? date('M j, Y', strtotime($doc['dateRegistered'])) : '—',
            'lastVisit' => isset($doc['lastVisit']) ? date('M j, Y', strtotime($doc['lastVisit'])) : '—',
            'primaryPhysician' => $doc['primaryPhysician'] ?? '—',
            // Not shown on the profile card itself — callers use this to
            // enforce facility isolation (a patient belongs to exactly
            // one facility; a direct ?id= link must not expose one
            // facility's patient to another facility's staff UNLESS
            // consentShareInfo below is true) before ever rendering the
            // rest of this array.
            'facility' => $doc['facility'] ?? '',
            // Real "Share My Information" consent — see
            // hc_map_patient_summary_doc()'s own comment on this same
            // field for what it actually gates.
            'consentShareInfo' => !empty($doc['consentShareInfo']),
        ];
    }
}

if (!function_exists('hc_not_found_patient_profile')) {
    /** The "Patient Not Found" fallback shape, same keys as hc_get_patient_profile(). */
    function hc_not_found_patient_profile(string $requestedId): array
    {
        return [
            'id' => $requestedId !== '' ? $requestedId : '(none)',
            'name' => 'Patient Not Found', 'gender' => '—', 'age' => 0, 'birthDate' => '—',
            'phone' => '—', 'email' => '—', 'address' => '—', 'bloodType' => '—',
            'civilStatus' => '—', 'occupation' => '—', 'philhealthPin' => '', 'registeredOn' => '—',
            'lastVisit' => '—', 'primaryPhysician' => '—', 'facility' => '',
        ];
    }
}

if (!function_exists('hc_patient_age_group')) {
    /** Shared age-bucketing used by every "Patients by Age Group" widget. */
    function hc_patient_age_group(int $age): string
    {
        return match (true) {
            $age <= 12 => '0-12',
            $age <= 17 => '13-17',
            $age <= 30 => '18-30',
            $age <= 45 => '31-45',
            $age <= 60 => '46-60',
            default => '60+',
        };
    }
}
