<?php
/**
 * Recommendation Evidence modal (includes/shared/recommendation_evidence_modal.php)
 * ---------------------------------------------------------------------
 * Rendered once per page, inside <main> (ajax-tab-nav.js swaps <main>).
 * Opened by any recommendation's "See the data behind this" button
 * (includes/shared/_reco_evidence_btn.php). Filled by
 * assets/js/recommendation-evidence.js from
 * api/get-recommendation-evidence.php: which module the data comes from,
 * where each source record can be opened in HEALTrack, how the
 * number was calculated, which diseases / complaints make it up, and the
 * source records themselves.
 */
?>
<div class="modal fade rah-modal rev-modal" id="recoEvidenceModal" tabindex="-1" aria-labelledby="recoEvidenceTitle" aria-hidden="true"
     data-endpoint="<?= htmlspecialchars(BASE_URL . '/api/get-recommendation-evidence.php') ?>">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl modal-fullscreen-md-down">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="recoEvidenceTitle"><i class="bi bi-search"></i> <span class="rev-title">Where this recommendation comes from</span></h5>
                    <p class="rah-sub rev-sub">See where the numbers behind this recommendation come from, how they were worked out, and the exact records that were counted.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="rev-state" data-rev-state="loading"><span class="spinner-border spinner-border-sm"></span> Loading…</div>
                <div class="rev-content" hidden>
                    <div class="rev-summary"></div>

                    <div class="rev-grid">
                        <section class="rev-panel">
                            <h6><i class="bi bi-database"></i> Where this data comes from</h6>
                            <ul class="rev-sources"></ul>
                        </section>
                        <section class="rev-panel">
                            <h6><i class="bi bi-calculator"></i> How the numbers were worked out</h6>
                            <p class="rev-note rev-window"></p>
                            <table class="rev-calc"><tbody></tbody></table>
                            <div class="rev-check"></div>
                            <p class="rev-rule"></p>
                        </section>
                    </div>

                    <section class="rev-panel">
                        <h6><i class="bi bi-file-earmark-medical"></i> <span class="rev-rec-title"></span></h6>
                        <p class="rev-note rev-rec-hint"></p>
                        <div class="rev-table-wrap"><table class="rev-records"><thead></thead><tbody></tbody></table></div>
                        <p class="rev-note rev-rec-foot"></p>
                    </section>

                    <div class="rev-grid rev-grid-wide">
                        <section class="rev-panel">
                            <h6><i class="bi bi-virus"></i> <span class="rev-dis-title"></span></h6>
                            <ul class="rev-bars"></ul>
                        </section>
                        <section class="rev-panel">
                            <h6><i class="bi bi-graph-up"></i> <span class="rev-series-title"></span></h6>
                            <div class="rev-chart-wrap"><canvas class="rev-chart"></canvas></div>
                        </section>
                    </div>

                    <p class="rev-foot"></p>
                </div>
            </div>
        </div>
    </div>
</div>
