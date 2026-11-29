/* =============================================================
   EDIT PATIENT MODAL JS (includes/shared/edit_patient_modal.php)
   ---------------------------------------------------------------
   Loaded on every role's patient_profile.php (subadmin/doctor/
   medical-staff), alongside styled-select.js (the modal's Civil
   Status/Barangay <select> fields use the same data-styled-select
   enhancement the Add Patient wizard already relies on). The modal's
   fields are pre-filled server-side (PHP), so this file only needs to
   handle validation + the actual save — no client-side fetch to
   populate it.
   ============================================================= */
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('editPatientForm');
    const modalEl = document.getElementById('editPatientModal');
    const errorBox = document.getElementById('editPatientError');
    const submitBtn = document.getElementById('epmSubmitBtn');

    if (!form || !modalEl || !submitBtn) return;

    function showError(message) {
        errorBox.textContent = message;
        errorBox.classList.remove('d-none');
    }
    function hideError() {
        errorBox.classList.add('d-none');
        errorBox.textContent = '';
    }
    function setLoading(isLoading) {
        submitBtn.disabled = isLoading;
        submitBtn.innerHTML = isLoading
            ? '<span class="spinner-border spinner-border-sm"></span> Saving...'
            : '<i class="bi bi-check-lg"></i> Save Changes';
    }

    // Name fields start disabled (server-rendered) and only unlock once
    // Civil Status is actually changed. Civil Status is a <select> (no
    // .defaultValue property the way a text <input> has), so its
    // original value is captured once here instead, right after the
    // page's own server-rendered pre-fill and before any user
    // interaction — stays correct across the modal closing/reopening
    // within this same page load (a save reloads the whole page anyway,
    // which re-captures it fresh). Re-checked server-side too in
    // api/update-patient.php, since disabled is trivially bypassable
    // client-side (devtools, a hand-crafted fetch call).
    const civilStatusSelect = document.getElementById('epmCivilStatus');
    const nameFields = [document.getElementById('epmFirstName'), document.getElementById('epmMiddleName'), document.getElementById('epmLastName')];
    const nameLockNote = document.getElementById('epmNameLockNote');
    const originalCivilStatus = civilStatusSelect ? civilStatusSelect.value : '';

    function syncNameLock() {
        const unlocked = civilStatusSelect.value !== originalCivilStatus;
        nameFields.forEach(function (f) { f.disabled = !unlocked; });
        if (nameLockNote) nameLockNote.classList.toggle('d-none', unlocked);
    }
    // styled-select.js fires a real 'change' event on the underlying
    // (hidden) <select> when an option is picked from the custom
    // dropdown — same event a native select would fire, so this needs
    // no special-casing for the enhanced widget.
    if (civilStatusSelect) civilStatusSelect.addEventListener('change', syncNameLock);

    modalEl.addEventListener('show.bs.modal', function () {
        hideError();
        form.querySelectorAll('.is-invalid').forEach(function (f) { f.classList.remove('is-invalid'); });
        syncNameLock(); // reset to locked each time the modal (re)opens with fresh pre-filled values
    });

    // Per-field .is-invalid toggling (not Bootstrap's whole-form
    // .was-validated) — same convention assets/js/add-patient.js already
    // uses, since styled-select.js mirrors a select's .is-invalid class
    // onto its visible custom trigger button, not the native :invalid
    // pseudo-class a hidden <select> can't visibly show anyway.
    const requiredFields = ['epmFirstName', 'epmLastName', 'epmPhone', 'epmCivilStatus', 'epmAddress', 'epmBarangay', 'epmCity'];

    submitBtn.addEventListener('click', function () {
        hideError();

        let allValid = true;
        requiredFields.forEach(function (id) {
            const field = document.getElementById(id);
            const valid = field.checkValidity();
            field.classList.toggle('is-invalid', !valid);
            if (!valid) allValid = false;
        });
        if (!allValid) {
            showError('Please fill out every required field.');
            return;
        }

        const payload = {
            patientId: document.getElementById('epmPatientId').value,
            firstName: document.getElementById('epmFirstName').value.trim(),
            middleName: document.getElementById('epmMiddleName').value.trim(),
            lastName: document.getElementById('epmLastName').value.trim(),
            phone: document.getElementById('epmPhone').value.trim(),
            civilStatus: document.getElementById('epmCivilStatus').value,
            occupation: document.getElementById('epmOccupation').value.trim(),
            address: document.getElementById('epmAddress').value.trim(),
            barangay: document.getElementById('epmBarangay').value,
            city: document.getElementById('epmCity').value.trim(),
        };

        setLoading(true);

        fetch('api/update-patient.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data.success) {
                    setLoading(false);
                    showError(data.error || 'Could not save these changes. Please try again.');
                    return;
                }
                window.location.reload();
            })
            .catch(function () {
                setLoading(false);
                showError('Network error — please check your connection and try again.');
            });
    });
});
