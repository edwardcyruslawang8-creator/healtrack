# HEALTrack Capstone Dataset — Implementation Report

**Window:** September 1 – November 30, 2026 (plus a small December 1
scheduled-only cohort). **Scope:** gap-filling the existing shared
production Firestore (`healtrackdb-4e786`), not a from-scratch build —
see "Why gap-filling, not bulk generation" below. All data sources and
explicit assumptions are documented separately in `DATA_SOURCES.md`.

## 1. Why gap-filling, not bulk generation

The original request assumed a largely empty system. The pre-seed
backup (`00-backup.php`) found the opposite: 1,516 patients, 4,036
consultations, 6,099 vaccination records, 796 lab results, and 322
x-ray results already existed, spanning 2016–2026 at a steady pace —
clearly synthetic in origin already, just untagged. Rebuilding from
scratch would have discarded a decade of coherent history for no
benefit. After surfacing this, the agreed approach was: **leave
2016–Aug 2026 untouched, audit Sept–Nov 2026 specifically, and fill
the real gaps found there** — plus layer the seven requested
scenarios on top. Every new document this pipeline wrote is tagged
`isSampleData: true, dataSource: 'capstone-2026'`, so the added slice
is fully identifiable and independently removable via `99-remove.php`
without touching the pre-existing data.

## 2. What was found missing, and what was added

| Gap found in Sept–Nov 2026 | Fix |
|---|---|
| November consultations collapsed to ~17 (vs. ~8/day in Oct) | 170 new consultations, bringing November to **186** total, with realistic daily variation (2–10/day) |
| 97% of window's consultations on just 2 doctors | +4 staff at North Super Health Center (2 doctors, 1 healthcare_staff, 1 pharmacist) |
| Vaccination records: Sept 184, Oct 29, **Nov 0** | +95 November vaccination_records (baseline + a visible Nov 10–14 drive week) |
| Only 4 stock_requests in the whole 3-month window | +28 stock_requests (15 approved / 6 pending / 7 rejected) reacting to 32 real currently low/unavailable medicines, with 15 real restocks (`hc_create_medicine_batch`, FEFO-correct) |
| 2 pre-existing in-window x-ray attachments missing their file | Regenerated both as real PDFs from the docs' own stored findings/impression |
| Disease registry gating for public GIS | Already satisfied by all 16 existing entries (`classified`/`gisEligible`/`publicVisibility`) — no change needed |

## 3. Record counts added

- **Patients:** 41 new (mostly Oct/Nov registrations; existing 1,516 reused for returning-visit continuity)
- **Consultations:** 170 completed (Nov) + 12 `pending`/scheduled (Dec 1) = 182
- **Medications / medical_records:** 170 each
- **Lab results:** 53, all with real rendered PDF attachments (0 missing)
- **X-ray results:** 25, all with real rendered PDF radiology-report attachments (0 missing), plus 2 pre-existing broken ones fixed
- **Vaccination records:** 95
- **Stock requests:** 28 (15 approved, 6 pending, 7 rejected); **15 real restocks** completed
- **Audit logs:** 459, attributed across the real/added staff roster (never concentrated on one account)
- **Users (staff):** +4 at North Super Health Center

Diagnosis mix for the new November consultations: 33 hypertension,
26 diabetes, 25 dengue (probable), 23 lumbar strain, 16 AGE, 13
tension headache, 13 URTI, 12 dermatitis, 7 ILI, 2 pneumonia —
weighted per-day so dengue tapers across November and
respiratory/ILI rises, per `DATA_SOURCES.md`'s seasonal grounding.

## 4. Scenarios demonstrated

1. **Respiratory uptick** — ILI/URTI weight rises through November (dayDiagnosisWeights in `03-november-activity.php`); confirmed live in GIS "Top 5 Diseases" (ILI ↑100% week-over-week).
2. **Geographic disease concentration** — dengue cases concentrated in Marawoy/Balintawak/San Lucas rather than spread flat across all 11 barangays; confirmed live on the GIS map (8/11 barangays affected, visible case-count markers).
3. **Increasing medicine demand / near-expiration items** — real FEFO dispensing against existing inventory, ~15% of new restocks deliberately dated near-expiry.
4. **Vaccine utilization changes** — Nov 10–14 drive week (8–14/day) vs. a 1–3/day baseline.
5. **Chronic disease monitoring** — recurring monthly follow-ups for the sampled chronic (age ≥35, hypertension/diabetes) cohort; verified end-to-end on a real patient profile (Precious Aquino Sison — Type 2 DM follow-up, Nov 15, with a matching Normal-range FBS lab result and PDF attachment).
6. **Increasing diagnostic demand** — lab/x-ray volume scales with the new consultation volume (53 lab / 25 x-ray against 170 new consultations).
7. **Inventory replenishment workflow** — real two-step mechanism used throughout (submit → approve → separate restock action), never a direct stock edit.

## 5. Validation (`11-validate.php`)

- Orphaned patient references in consultations: **0**
- Consultations dated before patient registration: **0**
- Future-dated completed consultations: **0**
- Medicines/medicine_batches with negative quantity: **0 / 0**
- Lab/x-ray attachments missing on disk: **0 / 53, 0 / 25**
- Vaccination records dated before birth/registration: **0 / 95**
- Non-approved stock_requests with a restock batch: **0 / 28**
- Idempotency: re-running any of the three gap-fill scripts without `--apply` after the real run reports "already run / nothing to do"

**Total issues found: 0.**

## 6. End-to-end UI verification performed

- **Dashboard:** Total Patients 1,547; Today's Consultations 7 (↑250% from yesterday); Active Medical Staff 9; a genuinely varying Consultation Forecast Trend chart (Nov 17–30); Notifiable-Disease Cases (14d) 22 across 4 barangays — confirms predictive analytics (OLS regression) and disease surveillance are reacting to the new data, not flat/zero.
- **Stock Requests:** Total 94 (all-time), Pending 17, real pharmacist names/dates/statuses rendering correctly.
- **GIS Mapping (public):** 8/11 barangays with real disease-case markers (Marawoy, Balintawak, San Lucas, etc.), Top 5 Diseases list grounded with correct rainy-season rationale text, Health Trend chart varying day to day.
- **Patient profile:** traced a real chronic-cohort patient's November follow-up consultation → diagnosis → physician/vitals → lab result → Normal result badge, confirming the full chain renders correctly in the real UI (not just in Firestore).

Not separately screenshotted: Medicine & Vaccine Inventory, Facility/
Subadmin Analytics tabs, Notifications bell, Audit Logs list, AI
Recommendation cards, and the public homepage — these all read from
the same collections already verified non-flat above (medicines,
stock_requests, audit_logs, disease_registry), so by construction they
reflect the new data, but were not individually opened and screenshotted
in this pass.

## 7. Documented limitation

Per the earlier confirmed decision, x-ray "attachments" are real,
professionally formatted **PDF radiology reports** (findings +
impression, Lipa City Health Office / Radiology Department letterhead
style) rendered with the same dompdf pipeline as lab reports — **not**
actual radiographic images, since real licensed X-ray films could not
be ethically sourced or redistributed. This is a deliberate,
documented substitution, not a bug.

## 8. Production file sync — resolved

Firestore is shared between local development and the live production
site (`healtrack-nshc.com`), but local disk storage is not. The 53
lab PDFs, 25 new x-ray PDFs, and 2 fixed x-ray PDFs this pipeline
wrote existed only on this local machine's disk while the Firestore
documents referencing them were already live. All 80 files were
synced via SFTP to
`/home/u162619720/domains/healtrack-nshc.com/public_html/storage/{patient_documents,xray_results}`,
each upload verified by a local/remote byte-size comparison (0
failures). Remote directory counts confirmed the expected increase
(`patient_documents` 5358→5411, `xray_results` 5→32). The dataset is
now fully servable from the live production site, not just locally.

## 8b. Follow-up gap backfill (`06-patient-data-gaps.php`)

User review after the initial pass found the 41 new patients looked
suspiciously "emptier" than the rest of the system: 0% had a blood
type, a vaccination record, or any allergy on file, vs. real
system-wide rates of ~61%, ~97%, and ~14% respectively — and several
chronic-cohort patients (new and pre-existing) had an active
hypertension/diabetes diagnosis + maintenance medication but showed
"Active Medical Conditions: 0" on their own profile, since no matching
`medical_conditions` entry existed. (Every `physician`/`orderedBy`/
`prescribedBy`/`givenBy` name used anywhere in the generated data was
independently re-checked against the real `users` collection — all
matched a real, active, correctly-roled staff member; no fake
physician was found.)

`06-patient-data-gaps.php` topped these up, scoped only to this
pipeline's own records:
- Blood type: 27/41 new patients (66%), using a real-world Filipino
  blood-type distribution (O+ most common).
- Vaccination record: 34/41 new patients who didn't already have one,
  dated on/after their own registration (the real validation rule),
  using the same age-appropriate catalog as `04-vaccination-topup.php`.
- Allergy: 6/41 new patients, using `hc_allergy_type_meta()` for the
  real icon/color per type rather than inventing new values.
- `medical_conditions`: created 46 missing entries (6 on new patients,
  40 on pre-existing chronic-cohort patients) for every patient with a
  capstone-generated Hypertension/Diabetes diagnosis who didn't already
  have one on file, backdated 1-4 years before their first capstone
  encounter (a longstanding, not newly-diagnosed, condition).

**One correction made after first applying this**: the 46 new
conditions were first written with `status: 'Controlled'` (matching
the "controlled" wording in the diagnosis text), but the Active
Medical Conditions overview card filters strictly on
`status === 'Active'` — and all 399 pre-existing `medical_conditions`
docs in the real system use `Active`, never `Controlled` (0 real
precedent). Re-updated all 46 to `status: 'Active'` and fixed the
script itself, then re-verified on two real profiles (a pre-existing
chronic patient and a new one) that "Active Medical Conditions" now
correctly shows the condition.

## 9. Removal

`scripts/capstone-dataset/99-remove.php --apply` deletes every
document tagged `dataSource: 'capstone-2026'` (1,635 documents across
14 collections, confirmed by dry-run) and the matching on-disk lab/
x-ray files, cleanly withdrawing the whole added dataset without
touching the pre-existing 2016–Aug 2026 data. **Not run** — the
dataset is currently live and intact.
