<?php
/**
 * =====================================================================
 * Seasonal Patterns card + Geographical Case Distribution
 * (patient/gis.php, admin/gis_mapping.php)
 * ---------------------------------------------------------------------
 * Shared by both GIS pages so the two can't drift. Expects
 * $seasonalOverview (hc_gis_seasonal_overview()) and, optionally,
 * $gisStyledSelects (true on pages that load styled-select.js).
 *
 * Seasonal Patterns answers WHEN cases were recorded (calendar months);
 * clicking a bar sends that month/year/disease to the map
 * (assets/js/gis.js), which answers WHERE. The distribution panel below
 * the chart lists the same cases by barangay, from the same records.
 * =====================================================================
 */

$gisStyledAttr = !empty($gisStyledSelects) ? 'data-styled-select ' : '';
?>
<div class="info-card">
    <div class="info-card-header seasonal-header">
        <h2>Seasonal Patterns</h2>
        <?php if ($seasonalOverview['hasData']): ?>
        <div class="seasonal-selects">
            <?php if (count($seasonalOverview['categoryOptions']) > 1): ?>
            <div class="mini-select-wrap">
                <select <?= $gisStyledAttr ?>class="mini-select" id="seasonalDiseaseSelect" aria-label="Disease">
                    <?php foreach ($seasonalOverview['categoryOptions'] as $catOpt): ?>
                    <option value="<?= htmlspecialchars($catOpt) ?>" <?= $catOpt === $seasonalOverview['topCategory'] ? 'selected' : '' ?>><?= htmlspecialchars($catOpt) ?></option>
                    <?php endforeach; ?>
                </select>
                <i class="bi bi-chevron-down"></i>
            </div>
            <?php endif; ?>
            <div class="mini-select-wrap">
                <select <?= $gisStyledAttr ?>class="mini-select" id="seasonalYearSelect" aria-label="Year">
                    <option value="all" selected>All Years</option>
                    <?php foreach ($seasonalOverview['years'] as $yearOpt): ?>
                    <option value="<?= (int) $yearOpt ?>"><?= (int) $yearOpt ?></option>
                    <?php endforeach; ?>
                </select>
                <i class="bi bi-chevron-down"></i>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php if (!$seasonalOverview['hasData']): ?>
    <p class="text-muted small mb-0">No notifiable-disease cases on record yet to find a seasonal pattern.</p>
    <?php else: ?>
    <p class="health-trend-caption" style="margin-top:0;" id="seasonalChartCaption">
        Monthly case totals for <strong><?= htmlspecialchars($seasonalOverview['topCategory']) ?></strong>, every year on record.
    </p>
    <div class="health-trend-canvas-box">
        <canvas id="seasonalChart" aria-label="Monthly case totals. Select a month to map where its cases were recorded."></canvas>
    </div>
    <div class="disease-rank-list" id="seasonalCompareList" style="margin-top:12px;"></div>
    <p class="seasonal-limit-note" id="seasonalLimitNote" hidden></p>
    <p class="seasonal-help-note">
        <i class="bi bi-hand-index-thumb"></i>
        Select a monthly bar to view the geographical distribution of recorded disease cases. The GIS map displays the corresponding affected barangays and case counts, allowing users to explore and validate historical disease trends.
    </p>
    <p class="seasonal-purpose-note">
        <strong>Seasonal Patterns</strong> shows <em>when</em> cases were recorded &middot;
        <strong>GIS Mapping</strong> shows <em>where</em> they were recorded.
    </p>

    <!-- Geographical Case Distribution — filled by assets/js/gis.js when a bar is selected. -->
    <div class="geo-dist" id="geoDistPanel" hidden>
        <div class="geo-dist-header">
            <h3>Geographical Case Distribution</h3>
            <button type="button" class="geo-dist-clear" id="geoDistClear"><i class="bi bi-x-lg"></i> Clear</button>
        </div>
        <div class="geo-dist-meta" id="geoDistMeta"></div>
        <div class="geo-dist-stats" id="geoDistStats"></div>
        <table class="geo-dist-table">
            <thead><tr><th>Barangay</th><th class="num">Cases</th><th class="num">Percentage</th></tr></thead>
            <tbody id="geoDistBody"></tbody>
            <tfoot id="geoDistFoot"></tfoot>
        </table>
        <p class="geo-dist-note" id="geoDistNote"></p>
    </div>
    <?php endif; ?>
</div>
<script>window.GIS_SEASONAL = <?= json_encode($seasonalOverview, JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
