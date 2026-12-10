<?php
/**
 * "See the data behind this" button under one recommendation card ($r). Only for
 * recommendations that come from a barangay-based risk alert — those are
 * the ones hc_reco_evidence() can trace back to a location and records.
 * Opens #recoEvidenceModal (includes/shared/recommendation_evidence_modal.php).
 */
require_once __DIR__ . '/recommendation_evidence.php'; // HC_RECO_EVIDENCE_TYPES
if (!empty($r['alertId']) && in_array($r['riskType'] ?? '', HC_RECO_EVIDENCE_TYPES, true)): ?>
<button type="button" class="an-reco-evidence" data-reco-evidence="<?= htmlspecialchars($r['alertId']) ?>">
    <i class="bi bi-search"></i> See the data behind this
</button>
<?php endif; ?>
