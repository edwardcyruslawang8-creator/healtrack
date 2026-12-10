<?php
/**
 * Recommendation Evidence modal (includes/shared/recommendation_evidence_modal.php)
 * ---------------------------------------------------------------------
 * Rendered once per page, inside <main> (ajax-tab-nav.js swaps <main>).
 * Opened by any recommendation's "View evidence & location" button
 * (includes/shared/_reco_evidence_btn.php). Filled by
 * assets/js/recommendation-evidence.js from
 * api/get-recommendation-evidence.php: where the data is (map), how the
 * number was calculated, which diseases / complaints make it up, and the
 * source records themselves (no patient names).
 */
?>
<div class="modal fade rah-modal rev-modal" id="recoEvidenceModal" tabindex="-1" aria-labelledby="recoEvidenceTitle" aria-hidden="true"
     data-endpoint="<?= htmlspecialchars(BASE_URL . '/api/get-recommendation-evidence.php') ?>">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl modal-fullscreen-md-down">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="recoEvidenceTitle"><i class="bi bi-geo-alt-fill"></i> <span class="rev-title">Recommendation evidence</span></h5>
                    <p class="rah-sub rev-sub">Where the data behind this recommendation comes from, how it was calculated, and the records it counts.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="rev-state" data-rev-state="loading"><span class="spinner-border spinner-border-sm"></span> Loading evidence…</div>
                <div class="rev-content" hidden>
                    <div class="rev-summary"></div>

                    <div class="rev-grid">
                        <section class="rev-panel rev-map-panel">
                            <h6><i class="bi bi-map"></i> Location</h6>
                            <p class="rev-note rev-map-metric"></p>
                            <div class="rev-map" role="img" aria-label="Map of covered barangays with the flagged barangay highlighted"></div>
                            <div class="rev-legend"></div>
                        </section>
                        <section class="rev-panel">
                            <h6><i class="bi bi-calculator"></i> How it was calculated</h6>
                            <p class="rev-note rev-window"></p>
                            <table class="rev-calc"><tbody></tbody></table>
                            <div class="rev-check"></div>
                            <p class="rev-rule"></p>
                        </section>
                    </div>

                    <section class="rev-panel">
                        <h6><i class="bi bi-graph-up"></i> <span class="rev-series-title"></span></h6>
                        <div class="rev-chart-wrap"><canvas class="rev-chart"></canvas></div>
                    </section>

                    <div class="rev-grid rev-grid-wide">
                        <section class="rev-panel">
                            <h6><i class="bi bi-virus"></i> <span class="rev-dis-title"></span></h6>
                            <ul class="rev-bars"></ul>
                        </section>
                        <section class="rev-panel">
                            <h6><i class="bi bi-file-earmark-medical"></i> <span class="rev-rec-title"></span></h6>
                            <div class="rev-table-wrap"><table class="rev-records"><thead></thead><tbody></tbody></table></div>
                            <p class="rev-note rev-rec-foot"></p>
                        </section>
                    </div>

                    <p class="rev-foot"></p>
                </div>
            </div>
        </div>
    </div>
</div>
