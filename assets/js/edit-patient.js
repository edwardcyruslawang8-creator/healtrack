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

    modalEl.addEventListener('show.bs.modal', function () {
        hideError();
        form.querySelectorAll('.is-invalid').forEach(function (f) { f.classList.remove('is-invalid'); });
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
