<!-- =============================================================
     EDIT PATIENT MODAL — demographic fields only
     -------------------------------------------------------------
     Required by every role's patient_profile.php (subadmin/doctor/
     medical-staff), only in the real (non-restricted, consent-granted)
     branch — triggered by the "Edit" button next to the patient's name
     in .ppf-identity. Driven by assets/js/edit-patient.js, posting to
     api/update-patient.php.

     Reuses the exact .apm-*/.req CSS classes
     assets/css/add_patient_modal.css already defines for the Add
     Patient wizard (includes/medical-staff/add_patient_modal.php) — no
     new stylesheet needed, just that one linked in the including
     page's <head>. Unlike that multi-step wizard, this is a single
     short form (no stepper): only the fields this app actually lets
     staff correct after registration (name, phone, civil status,
     occupation, address/barangay/city) — not birth date, sex, vitals,
     or anything from the intake history/medications/consent steps.

     Expects two variables already set by the including page:
       $patient            — hc_get_patient_profile()'s shape (needs ['id'])
       $patientRawFields   — hc_get_patient_raw_fields($patient['id'])'s shape, or null
     ============================================================= -->
<?php $epf = $patientRawFields ?? []; ?>
<div class="modal fade apm-modal" id="editPatientModal" tabindex="-1" aria-labelledby="editPatientModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="editPatientModalLabel">Edit Patient Information</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div id="editPatientError" class="alert alert-danger py-2 px-3 small d-none mt-3" role="alert"></div>

        <form id="editPatientForm" novalidate>
          <input type="hidden" id="epmPatientId" value="<?= htmlspecialchars($patient['id']) ?>">

          <div class="apm-section">
            <h6 class="apm-section-title">Personal Information</h6>
            <!-- Name fields start locked — only unlocked once Civil
                 Status below is actually changed (see
                 assets/js/edit-patient.js's syncNameLock()). Re-checked
                 server-side too in api/update-patient.php, since
                 disabled/readonly is trivially bypassable client-side. -->
            <p class="apm-field-help" id="epmNameLockNote"><i class="bi bi-lock-fill"></i> Name can only be changed together with Civil Status — change Civil Status below to unlock it.</p>
            <div class="apm-grid apm-grid-3">
              <div class="apm-field">
                <label for="epmFirstName">First Name<span class="req">*</span></label>
                <input type="text" class="form-control" id="epmFirstName" value="<?= htmlspecialchars($epf['firstName'] ?? '') ?>" required disabled>
                <div class="invalid-feedback">Required.</div>
              </div>
              <div class="apm-field">
                <label for="epmMiddleName">Middle Name</label>
                <input type="text" class="form-control" id="epmMiddleName" value="<?= htmlspecialchars($epf['middleName'] ?? '') ?>" disabled>
              </div>
              <div class="apm-field">
                <label for="epmLastName">Last Name<span class="req">*</span></label>
                <input type="text" class="form-control" id="epmLastName" value="<?= htmlspecialchars($epf['lastName'] ?? '') ?>" required disabled>
                <div class="invalid-feedback">Required.</div>
              </div>
            </div>
            <div class="apm-grid apm-grid-2">
              <div class="apm-field">
                <label for="epmCivilStatus">Civil Status<span class="req">*</span></label>
                <select class="form-select" data-styled-select id="epmCivilStatus" required>
                  <option value="" disabled>Select civil status</option>
                  <?php foreach (['Single', 'Married', 'Widowed', 'Separated'] as $cs): ?>
                  <option value="<?= $cs ?>" <?= ($epf['civilStatus'] ?? '') === $cs ? 'selected' : '' ?>><?= $cs ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="invalid-feedback">Required.</div>
              </div>
              <div class="apm-field">
                <label for="epmOccupation">Occupation</label>
                <input type="text" class="form-control" id="epmOccupation" value="<?= htmlspecialchars($epf['occupation'] ?? '') ?>">
              </div>
            </div>
          </div>

          <div class="apm-section">
            <h6 class="apm-section-title">Contact Information</h6>
            <div class="apm-field">
              <label for="epmPhone">Phone Number<span class="req">*</span></label>
              <input type="text" class="form-control" id="epmPhone" value="<?= htmlspecialchars($epf['phone'] ?? '') ?>" required>
              <div class="invalid-feedback">Required.</div>
            </div>
          </div>

          <div class="apm-section">
            <h6 class="apm-section-title">Address Information</h6>
            <div class="apm-field mb-3">
              <label for="epmAddress">Address<span class="req">*</span></label>
              <textarea class="form-control" id="epmAddress" rows="2" placeholder="e.g. 123 Rizal St., Purok 4" required><?= htmlspecialchars($epf['address'] ?? '') ?></textarea>
              <div class="apm-field-help">House/building number, street, and purok/subdivision only — Barangay and City/Municipality are entered separately below, don't repeat them here.</div>
              <div class="invalid-feedback">Required.</div>
            </div>
            <div class="apm-grid apm-grid-2">
              <div class="apm-field">
                <label for="epmBarangay">Barangay<span class="req">*</span></label>
                <select class="form-select" data-styled-select id="epmBarangay" required>
                  <option value="" disabled>Select barangay</option>
                  <?php foreach (['Balintawak', 'Bugtong', 'Bulacnin', 'Dagatan', 'Inosluban', 'Lumbang', 'Marawoy', 'Plaridel', 'Pusil', 'San Lucas', 'Talisay'] as $bgy): ?>
                  <option value="<?= $bgy ?>" <?= ($epf['barangay'] ?? '') === $bgy ? 'selected' : '' ?>><?= $bgy ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="invalid-feedback">Required.</div>
              </div>
              <div class="apm-field">
                <label for="epmCity">City / Municipality<span class="req">*</span></label>
                <input type="text" class="form-control" id="epmCity" value="<?= htmlspecialchars($epf['city'] ?? '') ?>" required>
                <div class="invalid-feedback">Required.</div>
              </div>
            </div>
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="apm-btn-cancel" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="apm-btn-submit" id="epmSubmitBtn"><i class="bi bi-check-lg"></i> Save Changes</button>
      </div>
    </div>
  </div>
</div>
