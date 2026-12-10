<?php
/**
 * =====================================================================
 * Medical History Summary — view (partial)
 * ---------------------------------------------------------------------
 * Filter bar, 4 summary cards, the per-category charts and the
 * by-barangay breakdowns, rendered from
 * includes/shared/medical_history_summary.php's result. Shared by
 * subadmin/medical_history_reports.php and admin/facility_analytics.php's
 * Medical History tab, so both roles see the exact same report.
 * Charts are drawn by assets/js/medical_history_reports.js from the
 * inline window.MEDICAL_HISTORY_DATA below. Styles: "mhr-" rules in
 * assets/css/analytics_reports.css (plus the shared arp-/sad- atoms).
 *
 * Include with these set beforehand:
 *   $mh, $mhFilters, $mhFilterOptions, $mhStatCards
 *   $mhExportReport — report key for the Print/PDF/Excel actions
 *                     (includes/shared/report_export_actions.php), or ''
 *                     to render none
 * Requires includes/shared/query_helpers.php (hc_url_with_params()).
 * =====================================================================
 */

$mhCats = $mh['categories'];
$mhVisible = array_flip($mh['visible']);
$mhChartRows = fn (array $items) => max(1, min(10, count($items)));
?>
<div class="arp-filter-bar mhr-filter-bar">
    <?php $drfState = $mhFilters['date']; $drfBtnClass = 'arp-filter-select'; include __DIR__ . '/date_range_filter_dropdown.php'; ?>

    <?php $sfdOptions = $mhFilterOptions['barangay']; $sfdParam = 'barangay'; $sfdCurrent = $mhFilters['barangay']; $sfdBtnClass = 'arp-filter-select'; include __DIR__ . '/simple_filter_dropdown.php'; ?>

    <?php $sfdOptions = $mhFilterOptions['ageGroup']; $sfdParam = 'ageGroup'; $sfdCurrent = $mhFilters['ageGroup']; $sfdBtnClass = 'arp-filter-select'; include __DIR__ . '/simple_filter_dropdown.php'; ?>

    <?php $sfdOptions = $mhFilterOptions['gender']; $sfdParam = 'gender'; $sfdCurrent = $mhFilters['gender']; $sfdBtnClass = 'arp-filter-select'; include __DIR__ . '/simple_filter_dropdown.php'; ?>

    <div class="dropdown">
        <button class="btn btn-light border arp-filter-select dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-journal-medical"></i> <?= htmlspecialchars($mhFilterOptions['category'][$mhFilters['category']]) ?>
        </button>
        <ul class="dropdown-menu">
            <?php foreach ($mhFilterOptions['category'] as $val => $label): ?>
            <li><a class="dropdown-item <?= $mhFilters['category'] === $val ? 'active' : '' ?>" href="<?= htmlspecialchars(hc_url_with_params(['historyCategory' => $val])) ?>"><?= htmlspecialchars($label) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </div>

    <span class="arp-filter-spacer"></span>

    <?php if ($mhExportReport !== '') { $reaReport = $mhExportReport; include __DIR__ . '/report_export_actions.php'; } ?>
</div>

<div class="arp-kpi-row mhr-kpi-row">
    <?php foreach ($mhStatCards as $stat): ?>
    <div class="adm-card arp-kpi-card">
        <div class="arp-kpi-icon" style="background:<?= htmlspecialchars($stat['iconBg']) ?>; color:<?= htmlspecialchars($stat['iconColor']) ?>;">
            <i class="bi <?= htmlspecialchars($stat['icon']) ?>"></i>
        </div>
        <div class="arp-kpi-text">
            <span class="arp-kpi-label"><?= htmlspecialchars($stat['label']) ?></span>
            <span class="arp-kpi-value <?= !empty($stat['text']) ? 'mhr-kpi-value-text' : '' ?>" title="<?= htmlspecialchars($stat['value']) ?>"><?= htmlspecialchars($stat['value']) ?></span>
            <span class="arp-kpi-trend"><?= htmlspecialchars($stat['sub']) ?></span>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($mh['scopePatients'] === 0): ?>
<div class="adm-card mhr-empty-card">
    <i class="bi bi-person-x"></i>
    <p>No patients match the selected filters, so there is no medical history to summarize.</p>
</div>
<?php else: ?>

<div class="mhr-grid-2">
    <?php foreach (['conditions', 'allergies', 'surgeries', 'family'] as $key): if (!isset($mhVisible[$key])) continue; $cat = $mhCats[$key]; $mhRich = $key === 'surgeries' || $key === 'family'; ?>
    <div class="adm-card sad-chart-card<?= $mhRich ? ' mhr-rich-card' : '' ?>">
        <div class="sad-card-header">
            <h2><?= htmlspecialchars($key === 'family' ? 'Family Medical History Patterns' : 'Most Common ' . $cat['label']) ?></h2>
            <span class="mhr-card-note"><?= number_format($cat['patients']) ?> patient<?= $cat['patients'] === 1 ? '' : 's' ?></span>
        </div>
        <?php if ($key === 'family'): ?>
        <p class="mhr-card-sub">Conditions recorded for patients' relatives, not the patients' own diagnoses.</p>
        <?php endif; ?>
        <?php if ($cat['items'] === []): ?>
        <div class="mhr-empty">
            <i class="bi bi-inbox"></i>
            <span>No <?= htmlspecialchars(mb_strtolower($cat['label'])) ?> recorded for the patients in this view<?= $key !== 'family' && $mhFilters['date']['option'] !== 'all' ? ' within the selected date range' : '' ?>.</span>
        </div>
        <?php else: ?>
        <?php if ($key === 'surgeries'): $mhTop = $cat['items'][0]; ?>
        <div class="mhr-mini-stats">
            <div class="mhr-mini-stat">
                <span class="mhr-mini-icon"><i class="bi bi-trophy-fill"></i></span>
                <span class="mhr-mini-text">
                    <span class="mhr-mini-label">Most Common Procedure</span>
                    <span class="mhr-mini-value mhr-mini-value-text" title="<?= htmlspecialchars($mhTop['label']) ?>"><?= htmlspecialchars($mhTop['label']) ?></span>
                    <span class="mhr-mini-sub"><?= number_format($mhTop['patients']) ?> patient<?= $mhTop['patients'] === 1 ? '' : 's' ?></span>
                </span>
            </div>
            <div class="mhr-mini-stat">
                <span class="mhr-mini-icon"><i class="bi bi-people-fill"></i></span>
                <span class="mhr-mini-text">
                    <span class="mhr-mini-label">Total Patients</span>
                    <span class="mhr-mini-value"><?= number_format($cat['patients']) ?></span>
                    <span class="mhr-mini-sub">with a recorded procedure</span>
                </span>
            </div>
            <div class="mhr-mini-stat">
                <span class="mhr-mini-icon"><i class="bi bi-list-ol"></i></span>
                <span class="mhr-mini-text">
                    <span class="mhr-mini-label">Unique Procedures</span>
                    <span class="mhr-mini-value"><?= number_format(count($cat['items'])) ?></span>
                    <span class="mhr-mini-sub">distinct procedures</span>
                </span>
            </div>
        </div>
        <?php endif; ?>
        <div class="mhr-axis-label"><?= $mhRich ? 'Ranked by number of unique patients' : 'Unique patients' ?><?= count($cat['items']) > 10 ? ' (top 10 of ' . count($cat['items']) . ')' : '' ?><?= $key === 'family' ? ' &middot; click a bar to see its relationships' : '' ?></div>
        <div class="mhr-bar-box<?= $mhRich ? ' is-loading' : '' ?>" style="height:<?= ($mhRich ? 40 : 34) * $mhChartRows($cat['items']) + ($mhRich ? 56 : 30) ?>px;">
            <canvas id="mhChart-<?= $key ?>" aria-label="<?= htmlspecialchars($cat['label']) ?> by number of patients" role="img"></canvas>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>

<?php if (isset($mhVisible['family']) && $mhCats['family']['items'] !== []): $mhFamily = $mhCats['family']['items']; ?>
<div class="adm-card mhr-fh-card">
    <div class="sad-card-header">
        <div class="mhr-fh-head">
            <h2><i class="bi bi-diagram-3-fill"></i> Family History Breakdown by Relationship</h2>
            <span class="mhr-info" tabindex="0" role="note" aria-label="A patient may have more than one relative with the same condition, so relationship counts can overlap and do not add up to the number of unique patients." data-tip="A patient may have more than one relative with the same condition, so relationship counts can overlap and do not add up to the number of unique patients."><i class="bi bi-info-circle"></i></span>
        </div>
        <span class="mhr-card-note"><?= count($mhFamily) ?> condition<?= count($mhFamily) === 1 ? '' : 's' ?></span>
    </div>
    <div class="mhr-fh-list">
        <?php foreach ($mhFamily as $i => $item): ?>
        <details class="mhr-fh-item" name="mhFamilyBreakdown" data-mh-family="<?= $i ?>">
            <summary>
                <span class="mhr-fh-rank"><?= $i + 1 ?></span>
                <span class="mhr-fh-title">
                    <span class="mhr-fh-name"><?= htmlspecialchars($item['label']) ?></span>
                    <span class="mhr-fh-count"><?= number_format($item['patients']) ?> patient<?= $item['patients'] === 1 ? '' : 's' ?></span>
                </span>
                <span class="mhr-fh-tags">
                    <?php foreach (array_slice($item['relations'], 0, 3, true) as $rel => $n): ?>
                    <span class="mhr-fh-tag"><?= htmlspecialchars($rel) ?> <b><?= number_format($n) ?></b></span>
                    <?php endforeach; ?>
                    <?php if (count($item['relations']) > 3): ?>
                    <span class="mhr-fh-more">+<?= count($item['relations']) - 3 ?> more</span>
                    <?php endif; ?>
                </span>
                <i class="bi bi-chevron-down mhr-fh-chev" aria-hidden="true"></i>
            </summary>
            <div class="mhr-fh-body">
                <p class="mhr-fh-caption">Patients by family relationship</p>
                <ul class="mhr-fh-grid">
                    <?php foreach ($item['relations'] as $rel => $n): ?>
                    <li><span><?= htmlspecialchars($rel) ?></span><b><?= number_format($n) ?></b></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </details>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
<?php foreach (['conditions' => 'Medical Conditions by Barangay', 'allergies' => 'Allergies by Barangay'] as $key => $title): if (!isset($mhVisible[$key])) continue; $cat = $mhCats[$key]; ?>
<div class="adm-card mhr-barangay-card">
    <div class="sad-card-header">
        <h2><?= htmlspecialchars($title) ?></h2>
        <span class="mhr-card-note">Top 8 barangays &middot; top 5 <?= $key === 'conditions' ? 'conditions' : 'allergies' ?></span>
    </div>
    <?php if ($cat['barangays'] === []): ?>
    <div class="mhr-empty">
        <i class="bi bi-inbox"></i>
        <span>No <?= $key === 'conditions' ? 'chronic conditions' : 'allergies' ?> recorded for the patients in this view.</span>
    </div>
    <?php else: ?>
    <div class="mhr-barangay-grid">
        <div>
            <div class="mhr-bar-box" style="height:<?= 34 * min(8, count($cat['barangays'])) + 70 ?>px;">
                <canvas id="mhBarangayChart-<?= $key ?>" aria-label="<?= htmlspecialchars($title) ?>" role="img"></canvas>
            </div>
            <p class="mhr-footnote">A patient with more than one <?= $key === 'conditions' ? 'condition' : 'allergy' ?> is counted under each of them.</p>
        </div>
        <div class="adm-table-wrap mhr-table-wrap">
            <table class="adm-table mhr-table" style="min-width:0;" data-sortable="true">
                <thead>
                    <tr>
                        <th>Barangay</th>
                        <th>Patients</th>
                        <th>% of Barangay</th>
                        <th>Most Common</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cat['barangays'] as $row): ?>
                    <tr>
                        <td><?= htmlspecialchars($row['barangay']) ?></td>
                        <td><?= number_format($row['patients']) ?></td>
                        <td><?= rtrim(rtrim(number_format($row['pct'], 1), '0'), '.') ?>%</td>
                        <td><?= htmlspecialchars($row['top']) ?> <span class="mhr-muted">(<?= number_format($row['topPatients']) ?>)</span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<?php endif; ?>

<div class="arp-footer-notice">
    <i class="bi bi-info-circle-fill"></i>
    <span>Counts are unique patients from recorded medical histories. Percentages are of the <?= number_format($mh['scopePatients']) ?> patient<?= $mh['scopePatients'] === 1 ? '' : 's' ?> matching the filters. The date range applies to each record's date; family history records have no date.</span>
</div>

<script id="reportDataScript">
    // Read by assets/js/medical_history_reports.js; the id lets
    // assets/js/ajax-report-nav.js re-run it after a filter swap.
    window.MEDICAL_HISTORY_DATA = <?= json_encode([
        'charts' => array_map(fn ($cat) => [
            'labels' => array_column(array_slice($cat['items'], 0, 10), 'label'),
            'values' => array_column(array_slice($cat['items'], 0, 10), 'patients'),
            'pcts' => array_column(array_slice($cat['items'], 0, 10), 'pct'),
        ], $mhCats),
        'scopePatients' => $mh['scopePatients'],
        'barangay' => array_map(fn ($cat) => [
            'labels' => array_column(array_slice($cat['barangays'], 0, 8), 'barangay'),
            'series' => array_map(fn ($label, $i) => [
                'label' => $label,
                'values' => array_map(fn ($row) => $row['series'][$i] ?? 0, array_slice($cat['barangays'], 0, 8)),
            ], $cat['seriesLabels'], array_keys($cat['seriesLabels'])),
        ], ['conditions' => $mhCats['conditions'], 'allergies' => $mhCats['allergies']]),
    ]) ?>;
</script>
