<?php
/**
 * =====================================================================
 * HEALTrack — Health Information System
 * Facility Analytics & Reports (admin/facility_analytics.php)
 * ---------------------------------------------------------------------
 * Reached via the "View Analytics" button on facility_management.php,
 * which links here as facility_analytics.php?facility_id=<id>. Reuses
 * the same sidebar/topbar shell as the other admin pages
 * (assets/css/admin-dashboard.css) plus its own styles for the facility
 * header card, tabs, summary cards, and inventory sections
 * (assets/css/facility_analytics.css, "an-" prefixed).
 *
 * CONNECTED — every number on every tab is computed live from
 * Firestore in includes/admin/facility_analytics_firestore.php, scoped
 * to whichever facility_id was requested (see that file's header
 * comment for what's genuinely facility-scoped vs. system-wide, and
 * for the whole tab strip: Overview, Predictive & Prescriptive,
 * Patients, Records, Services, Staff, Medicines, Vaccines, Reports).
 *
 * "Predictive & Prescriptive" forecasts this SAME facility's own
 * historical trend (linear regression over its real daily patient/
 * consultation counts — see the data file's header comment) and turns
 * that + its current real numbers into rule-based recommendations —
 * genuinely different per facility, since it's built from that
 * facility's own real activity, not a shared template.
 *
 * Chart data is handed to assets/js/facility_analytics.js via
 * window.FACILITY_ANALYTICS_DATA the same way admin_dashboard.php
 * hands off its doughnut chart data.
 * =====================================================================
 */
session_start();

require_once __DIR__ . '/../config/constants.php'; // BASE_URL, asset_url()
require_once __DIR__ . '/../includes/shared/theme_helper.php'; // admin_theme_data_attr(), admin_theme_head_script()
require_once __DIR__ . '/../includes/shared/i18n.php';          // t()

// Only a signed-in admin (see api/session-login.php) may view this page.
if (($_SESSION['role'] ?? null) !== 'admin') {
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}

require_once __DIR__ . '/../includes/admin/facility_analytics_firestore.php';
// $adminProfile, $facility, $facilityName, $summaryCards, $patientTrend, $demographics, $demographicsTotal,
// $topServices, $topServicesMax, $medicineInventory, $topLowStockMedicines, $lowStockMedicinesMax,
// $medicineStockDistribution, $vaccineInventory, $vaccineStock, $vaccineStockMax,
// $vaccineStockDistribution, $inventorySummary, $analyticsTabs,
// $patientFit, $consultFit, $patientForecastTotal, $consultForecastTotal, $patientPast7Total,
// $consultPast7Total, $projectedMonthlyPatients, $projectedMonthlyGrowthPct, $newPatientsLastMonth,
// $forecastTrend, $recommendations

// Sidebar nav — Facility Management stays active (this page is reached from it).
$adminNavItems = [
    ['icon' => 'bi-grid-fill',           'label' => t('nav.dashboard'),           'href' => 'admin_dashboard.php'],
    ['icon' => 'bi-person-lines-fill',   'label' => 'Patient Management',         'href' => 'patient_management.php'],
    ['icon' => 'bi-capsule',             'label' => 'Medicine & Vaccine Inventory', 'href' => 'medicine_vaccine_inventory.php'],
    ['icon' => 'bi-building',            'label' => t('nav.facility_management'), 'href' => 'facility_management.php', 'active' => true],
    ['icon' => 'bi-people-fill',         'label' => t('nav.subadmin_management'), 'href' => 'subadmin_management.php'],
    ['icon' => 'bi-geo-alt-fill',        'label' => t('nav.gis_mapping'),         'href' => 'gis_mapping.php'],
    ['icon' => 'bi-virus',               'label' => 'Disease Registry',           'href' => 'disease_registry.php'],
    ['icon' => 'bi-shield-lock-fill',    'label' => t('nav.account_monitoring'),  'href' => 'account_monitoring.php'],
    ['icon' => 'bi-bell-fill',           'label' => t('nav.notifications'),       'href' => 'notifications.php', 'badge' => hc_admin_unread_notification_count()],
    ['icon' => 'bi-megaphone-fill',      'label' => 'Announcements',              'href' => 'announcements.php'],
    [
        'icon' => 'bi-clipboard-data-fill',
        'label' => t('nav.audit_logs'),
        'children' => [
            ['label' => 'Admin', 'href' => 'audit_logs.php?role=admin'],
            ['label' => 'Sub Admin', 'href' => 'audit_logs.php?role=subadmin'],
            ['label' => 'Doctor', 'href' => 'audit_logs.php?role=doctor'],
            ['label' => 'Medical Staff', 'href' => 'audit_logs.php?role=healthcare_staff'],
            ['label' => 'Medical Technologist', 'href' => 'audit_logs.php?role=medical_technician'],
            ['label' => 'Radiologic Technologist', 'href' => 'audit_logs.php?role=radio_technologist'],
            ['label' => 'Pharmacist', 'href' => 'audit_logs.php?role=pharmacist'],
        ],
    ],
    ['icon' => 'bi-gear-fill',           'label' => t('nav.profile_settings'),    'href' => 'profile_settings.php'],
];
?>
<!DOCTYPE html>
<html lang="en"<?= admin_theme_data_attr() ?>>
<head>
<?= admin_theme_head_script() ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Facility Analytics & Reports — HEALTrack</title>

<!-- Google Fonts -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<!-- Bootstrap 5 -->
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<!-- Bootstrap Icons -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
<!-- Font Awesome (available per project spec; Bootstrap Icons cover this page's icons) -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

<!-- Shared admin shell (sidebar, topbar, pagination, etc.) -->
<link rel="stylesheet" href="<?= asset_url('/assets/css/admin-dashboard.css') ?>">
<!-- Facility Analytics page styles (header card, tabs, summary cards, inventory) -->
<link rel="stylesheet" href="<?= asset_url('/assets/css/facility_analytics.css') ?>">
<!-- Predictive Analytics styles (the 4 additional 6.3.1–6.3.4 categories on the Predictive tab below) -->
<link rel="stylesheet" href="<?= asset_url('/assets/css/predictive_analytics.css') ?>">
<!-- Sub-Admin report styles, for the shared Medical History tab (includes/shared/_medical_history_summary_view.php) -->
<link rel="stylesheet" href="<?= asset_url('/assets/css/subadmin_dashboard.css') ?>">
<link rel="stylesheet" href="<?= asset_url('/assets/css/analytics_reports.css') ?>">
</head>
<body class="adm-body">

<!-- Mobile sidebar trigger -->
<button class="adm-mobile-menu-btn" id="admSidebarToggle" aria-label="Open menu">
    <i class="bi bi-list"></i>
</button>
<div class="adm-sidebar-backdrop" id="admSidebarBackdrop"></div>

<!-- =============================================================
     SIDEBAR
     ============================================================= -->
<aside class="adm-sidebar" id="admSidebar">

    <!-- Brand -->
    <div class="adm-brand">
        <div class="adm-logo-badge"><img src="<?= asset_url('/assets/images/main_logo.png') ?>" alt="HEALTrack logo" class="adm-logo-img"></div>
        <div class="adm-brand-text">
            <h1>HEALTrack</h1>
            <p><?= t('app.tagline') ?></p>
        </div>
    </div>

    <hr class="adm-sidebar-divider">

    <!-- Admin profile -->
    <div class="adm-profile">
        <div class="adm-avatar"><?php require_once __DIR__ . '/../includes/shared/profile_photo_storage.php'; echo hc_render_sidebar_avatar(); ?></div>
        <div class="adm-profile-text">
            <div class="adm-profile-name"><?= htmlspecialchars($adminProfile['name']) ?></div>
            <div class="adm-profile-role"><?= htmlspecialchars($adminProfile['role']) ?></div>
        </div>
    </div>

    <hr class="adm-sidebar-divider">

    <!-- Navigation -->
    <ul class="adm-nav">
        <?php foreach ($adminNavItems as $item): ?>
        <?php if (!empty($item['children'])): ?>
        <li>
            <a href="#admNavAuditLogs" class="adm-nav-link adm-nav-toggle <?= !empty($item['active']) ? 'active' : '' ?> <?= empty($item['open']) ? 'collapsed' : '' ?>" data-bs-toggle="collapse" role="button" aria-expanded="<?= !empty($item['open']) ? 'true' : 'false' ?>" aria-controls="admNavAuditLogs">
                <i class="bi <?= htmlspecialchars($item['icon']) ?>"></i>
                <span><?= htmlspecialchars($item['label']) ?></span>
                <i class="bi bi-chevron-down adm-nav-caret"></i>
            </a>
            <div class="collapse <?= !empty($item['open']) ? 'show' : '' ?>" id="admNavAuditLogs">
                <ul class="adm-nav-submenu">
                    <?php foreach ($item['children'] as $child): ?>
                    <li><a href="<?= htmlspecialchars($child['href']) ?>" class="adm-nav-sublink <?= !empty($child['active']) ? 'active' : '' ?>"><?= htmlspecialchars($child['label']) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </li>
        <?php else: ?>
        <li>
            <a href="<?= htmlspecialchars($item['href']) ?>" class="adm-nav-link <?= !empty($item['active']) ? 'active' : '' ?>">
                <i class="bi <?= htmlspecialchars($item['icon']) ?>"></i>
                <span><?= htmlspecialchars($item['label']) ?></span>
                <?php if (!empty($item['badge'])): ?>
                <span class="adm-nav-badge" id="ntfSidebarBadge"><?= (int) $item['badge'] ?></span>
                <?php endif; ?>
            </a>
        </li>
        <?php endif; ?>
        <?php endforeach; ?>
    </ul>

    <div class="adm-nav-bottom">
        <hr class="adm-sidebar-divider" style="margin-bottom:12px;">
        <a href="<?= BASE_URL ?>/api/logout.php" class="adm-nav-link">
            <i class="bi bi-box-arrow-right"></i>
            <span><?= t('nav.logout') ?></span>
        </a>
    </div>
</aside>

<!-- =============================================================
     MAIN CONTENT
     ============================================================= -->
<main class="adm-main">

    <!-- ============ BACK LINK ============ -->
    <a href="facility_management.php" class="adm-back-link">
        <i class="bi bi-arrow-left"></i> <?= t('back.facilities') ?>
    </a>

    <!-- ============ TOP HEADER ============ -->
    <div class="adm-topbar">
        <div>
            <h1><?= t('page.facility_analytics.title') ?></h1>
            <p class="adm-page-subtitle"><?= t('page.facility_analytics.subtitle') ?></p>
        </div>

        <div class="adm-topbar-right">
            <div class="adm-topbar-actions">
                <div class="adm-datetime-widget">
                    <span><i class="bi bi-calendar3"></i><span class="adm-dt-date"><?= date('F j, Y') ?></span></span>
                    <span class="adm-dt-sep">|</span>
                    <span><i class="bi bi-clock"></i><span class="adm-dt-time"><?= date('g:i A') ?></span></span>
                </div>

                <a href="notifications.php" class="adm-bell-btn" aria-label="Notifications">
                    <i class="bi bi-bell-fill"></i>
                    <?php if (hc_admin_unread_notification_count() > 0): ?><span class="adm-badge-count"><?= hc_admin_unread_notification_count() ?></span><?php endif; ?>
                </a>

                <div class="dropdown">
                    <button class="adm-profile-dropdown dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="adm-topbar-avatar"><?php require_once __DIR__ . '/../includes/shared/profile_photo_storage.php'; echo hc_render_sidebar_avatar(); ?></span>
                        <span>
                            <span class="d-block adm-topbar-name"><?= htmlspecialchars($adminProfile['name']) ?></span>
                            <span class="d-block adm-topbar-role"><?= htmlspecialchars($adminProfile['role']) ?></span>
                        </span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="profile_settings.php"><i class="bi bi-gear me-2"></i><?= t('nav.profile_settings') ?></a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>/api/logout.php"><i class="bi bi-box-arrow-right me-2"></i><?= t('nav.logout') ?></a></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <?php if ($facilitiesLoadFailed): ?>
    <div class="alert alert-danger py-2 px-3 small" role="alert">
        <i class="bi bi-exclamation-triangle-fill"></i>
        Couldn't load facility data right now — Firestore didn't respond (this is usually a temporary
        outage or the daily quota being reached, not a missing facility). Please try again in a moment.
    </div>
    <?php endif; ?>

    <!-- ============ FACILITY INFO CARD ============ -->
    <div class="an-facility-card">
        <div class="an-facility-icon"><i class="bi bi-building"></i></div>
        <div class="an-facility-main">
            <div class="an-facility-name-row">
                <h2><?= htmlspecialchars($facility['name']) ?></h2>
                <span class="an-status-badge"><?= htmlspecialchars($facility['status']) ?></span>
            </div>
            <div class="an-facility-location"><i class="bi bi-geo-alt-fill"></i> <?= htmlspecialchars($facility['location']) ?></div>
        </div>

        <div class="an-facility-metrics">
            <div class="an-facility-metric">
                <span class="an-metric-label">Total Patients</span>
                <span class="an-metric-value"><?= number_format((int) $facility['patients']) ?></span>
                <span class="an-metric-sub">This month <i class="bi bi-arrow-up-short"></i><?= (int) $facility['patientsGrowth'] ?>%</span>
            </div>
            <div class="an-facility-metric">
                <span class="an-metric-label">Total Records</span>
                <span class="an-metric-value"><?= number_format((int) $facility['records']) ?></span>
                <span class="an-metric-sub">This month <i class="bi bi-arrow-up-short"></i><?= (int) $facility['recordsGrowth'] ?>%</span>
            </div>
            <div class="an-facility-metric">
                <span class="an-metric-label">Total Staff</span>
                <span class="an-metric-value"><?= number_format((int) $facility['staff']) ?></span>
                <span class="an-metric-sub">This month <i class="bi bi-arrow-right-short"></i><?= (int) $facility['staffGrowth'] ?>%</span>
            </div>
        </div>
    </div>

    <!-- ============ ANALYTICS TABS ============ -->
    <!-- Same two-row look as the sub-admin's Analytics & Reports nav
         (includes/subadmin/_analytics_tabs.php, .arp-nav styles in
         assets/css/analytics_reports.css): main sections on top, every
         report category below. These stay Bootstrap tab BUTTONS switching
         panes on this page (not links); role="tablist" on the outer <nav>
         makes it the one tab group, so picking a tab in either row
         deactivates the active one in the other. -->
    <?php
    $faPrimaryTabKeys = ['overview', 'predictive'];
    $faTabRows = [
        ['label' => 'Analytics &amp; Reports', 'primary' => true, 'tabs' => array_filter($analyticsTabs, fn ($t) => in_array($t['key'], $faPrimaryTabKeys, true))],
        ['label' => 'Report Categories', 'primary' => false, 'tabs' => array_filter($analyticsTabs, fn ($t) => !in_array($t['key'], $faPrimaryTabKeys, true))],
    ];
    ?>
    <nav class="arp-nav" role="tablist" aria-label="Facility analytics sections">
        <?php foreach ($faTabRows as $row): ?>
        <div class="arp-nav-row<?= $row['primary'] ? '' : ' arp-nav-row-reports' ?>">
            <span class="arp-nav-label"><?= $row['label'] ?></span>
            <div class="<?= $row['primary'] ? 'arp-nav-primary' : 'arp-nav-reports' ?>">
                <?php foreach ($row['tabs'] as $tab): ?>
                <button class="arp-nav-tab<?= $row['primary'] ? ' arp-nav-tab-primary' : '' ?> <?= !empty($tab['active']) ? 'active' : '' ?>"
                        id="tab-<?= htmlspecialchars($tab['key']) ?>-btn"
                        data-bs-toggle="tab"
                        data-bs-target="#tab-<?= htmlspecialchars($tab['key']) ?>"
                        aria-controls="tab-<?= htmlspecialchars($tab['key']) ?>"
                        aria-selected="<?= !empty($tab['active']) ? 'true' : 'false' ?>"
                        type="button" role="tab"><?= htmlspecialchars($tab['label']) ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </nav>

    <div class="tab-content an-tab-content">
        <?php foreach ($analyticsTabs as $tab): ?>
        <div class="tab-pane fade <?= !empty($tab['active']) ? 'show active' : '' ?>" id="tab-<?= htmlspecialchars($tab['key']) ?>" role="tabpanel">
        <?php if ($tab['key'] === 'overview'): ?>

            <!-- ============ SUMMARY CARDS (with sparklines) ============ -->
            <div class="an-summary-row">
                <?php foreach ($summaryCards as $card): ?>
                <div class="an-summary-card">
                    <div class="an-summary-top">
                        <div class="an-summary-icon" style="background:<?= htmlspecialchars($card['iconBg']) ?>; color:<?= htmlspecialchars($card['iconColor']) ?>;">
                            <i class="bi <?= htmlspecialchars($card['icon']) ?>"></i>
                        </div>
                        <div>
                            <div class="an-summary-label"><?= htmlspecialchars($card['label']) ?></div>
                            <div class="an-summary-value"><?= number_format((int) $card['value']) ?></div>
                            <div class="an-summary-sub"><?= htmlspecialchars($card['sub']) ?> <span class="an-summary-growth"><i class="bi bi-arrow-up-short"></i><?= (int) $card['growth'] ?>%</span></div>
                        </div>
                    </div>
                    <div class="an-sparkline-box">
                        <canvas class="an-sparkline" id="spark-<?= htmlspecialchars($card['key']) ?>"></canvas>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- ============ PREDICTIVE & PRESCRIPTIVE ANALYTICS (PREVIEW) ============
                 This facility's own real numbers, reusing pt1-pt4 (this
                 same page's own "Predictive & Prescriptive" tab
                 computation) rather than a second query — see
                 includes/admin/facility_analytics_firestore.php's own
                 comment right above where $predictiveOverviewCards is
                 built. The link jumps to this page's own #tab-predictive
                 tab, not a different page. -->
            <?php
            $predictiveOverviewLinkHref = '#tab-predictive';
            $predictiveOverviewLinkLabel = 'View Full Predictive & Prescriptive Analytics';
            require __DIR__ . '/../includes/admin/predictive_overview_card.php';
            ?>

            <!-- ============ PATIENT TREND + DEMOGRAPHICS + TOP SERVICES ============ -->
            <div class="an-charts-row">

                <div class="an-card an-trend-card" id="patientTrendCard" data-facility-id="<?= htmlspecialchars($facility['id']) ?>">
                    <div class="an-card-header">
                        <h3>Patient Trend</h3>
                        <div class="dropdown">
                            <button class="an-range-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= htmlspecialchars($patientTrendRangeOptions[$patientTrendRange]) ?></button>
                            <!-- Real query param ($_GET['range'], includes/admin/facility_analytics_firestore.php).
                                 assets/js/facility_analytics.js intercepts the click and fetches
                                 api/get-patient-trend.php to update just this card's chart — the
                                 href stays a real full-reload URL too (?range=...), so the range still
                                 works with JS disabled or on a fetch failure. -->
                            <ul class="dropdown-menu dropdown-menu-end">
                                <?php foreach ($patientTrendRangeOptions as $rangeKey => $rangeLabel): ?>
                                <li><a class="dropdown-item pt-range-link <?= $rangeKey === $patientTrendRange ? 'active' : '' ?>" data-range="<?= htmlspecialchars($rangeKey) ?>" href="?facility_id=<?= urlencode($facility['id']) ?>&range=<?= urlencode($rangeKey) ?>"><?= htmlspecialchars($rangeLabel) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <div class="an-trend-legend">
                        <span><span class="dot" style="background:#1A73E8;"></span> New Patients</span>
                        <span><span class="dot" style="background:#1E8E3E;"></span> Returning Patients</span>
                    </div>
                    <div class="an-trend-canvas-box">
                        <canvas id="patientTrendChart"></canvas>
                    </div>
                </div>

                <div class="an-card an-demographics-card">
                    <div class="an-card-header"><h3>Patient Demographics</h3></div>
                    <div class="an-donut-wrap">
                        <div class="an-donut-canvas-box">
                            <canvas id="demographicsChart"></canvas>
                            <div class="an-donut-center">
                                <div class="an-donut-total"><?= number_format($demographicsTotal) ?></div>
                                <div class="an-donut-total-label">Total</div>
                            </div>
                        </div>
                    </div>
                    <div class="an-donut-legend">
                        <?php foreach ($demographics as $d): ?>
                        <div class="legend-row">
                            <span class="dot" style="background:<?= htmlspecialchars($d['color']) ?>;"></span>
                            <span class="legend-label"><?= htmlspecialchars($d['label']) ?></span>
                            <span class="legend-value"><?= (int) $d['value'] ?> (<?= rtrim(rtrim(number_format($d['pct'], 1), '0'), '.') ?>%)</span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="an-card an-services-card">
                    <div class="an-card-header">
                        <h3>Top Services</h3>
                        <span class="an-card-header-note">Consultations</span>
                    </div>
                    <div class="an-services-list">
                        <?php foreach ($topServices as $s): ?>
                        <div class="an-service-row">
                            <span class="an-service-icon" style="background:<?= htmlspecialchars($s['iconBg']) ?>; color:<?= htmlspecialchars($s['iconColor']) ?>;">
                                <i class="bi <?= htmlspecialchars($s['icon']) ?>"></i>
                            </span>
                            <div class="an-service-body">
                                <div class="an-service-top">
                                    <span class="an-service-label"><?= htmlspecialchars($s['label']) ?></span>
                                    <span class="an-service-value"><?= (int) $s['value'] ?></span>
                                </div>
                                <div class="an-service-bar-track">
                                    <div class="an-service-bar-fill" style="width:<?= round($s['value'] / $topServicesMax * 100) ?>%; background:<?= htmlspecialchars($s['color']) ?>;"></div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div>

            <!-- ============ MEDICINE / VACCINE INVENTORY + SUMMARY ============ -->
            <div class="an-inventory-row">

                <!-- Medicine Inventory -->
                <div class="an-card an-inventory-card" id="medicineInventoryCard">
                    <div class="an-card-header">
                        <h3>Medicine Inventory</h3>
                        <div class="dropdown">
                            <button class="an-range-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= htmlspecialchars($medCategoryFilter) ?></button>
                            <!-- Real query param (?medCategory=) — assets/js/facility_analytics.js intercepts
                                 the click and fetches api/get-inventory-card.php to refresh just this card
                                 (pills, list, donut); the href stays a real full-reload URL too. -->
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><a class="dropdown-item inv-category-link <?= $medCategoryFilter === 'All' ? 'active' : '' ?>" data-category="All" href="?facility_id=<?= urlencode($facility['id']) ?>&medCategory=All">All</a></li>
                                <?php foreach ($medicineCategories as $cat): ?>
                                <li><a class="dropdown-item inv-category-link <?= $medCategoryFilter === $cat ? 'active' : '' ?>" data-category="<?= htmlspecialchars($cat) ?>" href="?facility_id=<?= urlencode($facility['id']) ?>&medCategory=<?= urlencode($cat) ?>"><?= htmlspecialchars($cat) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <div class="an-inv-pills">
                        <div class="an-inv-pill">
                            <span class="an-inv-pill-label">Total Medicines</span>
                            <span class="an-inv-pill-value" data-pill="total"><?= number_format($medicineInventoryCard['total']) ?></span>
                        </div>
                        <div class="an-inv-pill good">
                            <span class="an-inv-pill-label">In Stock</span>
                            <span class="an-inv-pill-value" data-pill="inStock"><?= number_format($medicineInventoryCard['inStock']) ?></span>
                        </div>
                        <div class="an-inv-pill warn">
                            <span class="an-inv-pill-label">Low Stock</span>
                            <span class="an-inv-pill-value" data-pill="lowStock"><?= number_format($medicineInventoryCard['lowStock']) ?></span>
                        </div>
                        <div class="an-inv-pill bad">
                            <span class="an-inv-pill-label">Out of Stock</span>
                            <span class="an-inv-pill-value" data-pill="outOfStock"><?= number_format($medicineInventoryCard['outOfStock']) ?></span>
                        </div>
                        <div class="an-inv-pill surplus">
                            <span class="an-inv-pill-label">Overstocked</span>
                            <span class="an-inv-pill-value" data-pill="overstocked"><?= number_format($medicineInventoryCard['overstocked']) ?></span>
                        </div>
                    </div>

                    <div class="an-inv-split">
                        <div class="an-inv-list-col">
                            <h4 data-list-label>Top Low Stock Medicines</h4>
                            <div class="an-inv-list-header"><span>Stock Left</span></div>
                            <div data-list-rows>
                            <?php if ($topLowStockMedicinesCard === []): ?>
                            <p class="adm-table-empty" style="padding:10px 0;">No items in this category.</p>
                            <?php endif; ?>
                            <?php foreach ($topLowStockMedicinesCard as $m): ?>
                            <div class="an-inv-row">
                                <span class="an-inv-row-name" title="<?= htmlspecialchars($m['name']) ?>"><?= htmlspecialchars($m['name']) ?></span>
                                <div class="an-inv-row-bar-track">
                                    <div class="an-inv-row-bar-fill" style="width:<?= round($m['stock'] / $lowStockMedicinesMaxCard * 100) ?>%;"></div>
                                </div>
                                <span class="an-inv-row-value"><?= (int) $m['stock'] ?></span>
                            </div>
                            <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="an-inv-donut-col">
                            <h4>Stock Status Distribution</h4>
                            <div class="an-donut-canvas-box small"><canvas id="medicineStockChart"></canvas></div>
                            <div class="an-donut-legend compact" data-legend>
                                <?php foreach ($medicineStockDistributionCard as $d): ?>
                                <div class="legend-row">
                                    <span class="dot" style="background:<?= htmlspecialchars($d['color']) ?>;"></span>
                                    <span class="legend-label"><?= htmlspecialchars($d['label']) ?></span>
                                    <span class="legend-value"><?= rtrim(rtrim(number_format($d['pct'], 1), '0'), '.') ?>%</span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Vaccine Inventory -->
                <div class="an-card an-inventory-card" id="vaccineInventoryCard">
                    <div class="an-card-header">
                        <h3>Vaccine Inventory</h3>
                        <div class="dropdown">
                            <button class="an-range-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= htmlspecialchars($vacCategoryFilter) ?></button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><a class="dropdown-item inv-category-link <?= $vacCategoryFilter === 'All' ? 'active' : '' ?>" data-category="All" href="?facility_id=<?= urlencode($facility['id']) ?>&vacCategory=All">All</a></li>
                                <?php foreach ($vaccineCategories as $cat): ?>
                                <li><a class="dropdown-item inv-category-link <?= $vacCategoryFilter === $cat ? 'active' : '' ?>" data-category="<?= htmlspecialchars($cat) ?>" href="?facility_id=<?= urlencode($facility['id']) ?>&vacCategory=<?= urlencode($cat) ?>"><?= htmlspecialchars($cat) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <div class="an-inv-pills">
                        <div class="an-inv-pill">
                            <span class="an-inv-pill-label">Total Vaccines</span>
                            <span class="an-inv-pill-value" data-pill="total"><?= number_format($vaccineInventoryCard['total']) ?></span>
                        </div>
                        <div class="an-inv-pill good">
                            <span class="an-inv-pill-label">In Stock</span>
                            <span class="an-inv-pill-value" data-pill="inStock"><?= number_format($vaccineInventoryCard['inStock']) ?></span>
                        </div>
                        <div class="an-inv-pill warn">
                            <span class="an-inv-pill-label">Low Stock</span>
                            <span class="an-inv-pill-value" data-pill="lowStock"><?= number_format($vaccineInventoryCard['lowStock']) ?></span>
                        </div>
                        <div class="an-inv-pill bad">
                            <span class="an-inv-pill-label">Out of Stock</span>
                            <span class="an-inv-pill-value" data-pill="outOfStock"><?= number_format($vaccineInventoryCard['outOfStock']) ?></span>
                        </div>
                        <div class="an-inv-pill surplus">
                            <span class="an-inv-pill-label">Overstocked</span>
                            <span class="an-inv-pill-value" data-pill="overstocked"><?= number_format($vaccineInventoryCard['overstocked']) ?></span>
                        </div>
                    </div>

                    <div class="an-inv-split">
                        <div class="an-inv-list-col">
                            <h4 data-list-label>Vaccine Stock Overview</h4>
                            <div class="an-inv-list-header"><span>Stock Left</span></div>
                            <div data-list-rows>
                            <?php if ($vaccineStockCard === []): ?>
                            <p class="adm-table-empty" style="padding:10px 0;">No items in this category.</p>
                            <?php endif; ?>
                            <?php foreach ($vaccineStockCard as $v): ?>
                            <div class="an-inv-row">
                                <span class="an-inv-row-name" title="<?= htmlspecialchars($v['name']) ?>"><?= htmlspecialchars($v['name']) ?></span>
                                <div class="an-inv-row-bar-track">
                                    <div class="an-inv-row-bar-fill" style="width:<?= round($v['stock'] / $vaccineStockMaxCard * 100) ?>%;"></div>
                                </div>
                                <span class="an-inv-row-value"><?= (int) $v['stock'] ?></span>
                            </div>
                            <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="an-inv-donut-col">
                            <h4>Vaccine Status Distribution</h4>
                            <div class="an-donut-canvas-box small"><canvas id="vaccineStockChart"></canvas></div>
                            <div class="an-donut-legend compact" data-legend>
                                <?php foreach ($vaccineStockDistributionCard as $d): ?>
                                <div class="legend-row">
                                    <span class="dot" style="background:<?= htmlspecialchars($d['color']) ?>;"></span>
                                    <span class="legend-label"><?= htmlspecialchars($d['label']) ?></span>
                                    <span class="legend-value"><?= rtrim(rtrim(number_format($d['pct'], 1), '0'), '.') ?>%</span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Inventory Summary -->
                <div class="an-card an-summary-panel">
                    <div class="an-card-header"><h3>Inventory Summary</h3></div>

                    <div class="an-summary-tiles an-summary-tiles-5">
                        <div class="an-summary-tile">
                            <span class="an-tile-label">Total Items</span>
                            <span class="an-tile-value"><?= number_format($inventorySummary['totalItems']) ?></span>
                        </div>
                        <div class="an-summary-tile good">
                            <span class="an-tile-label">In Stock</span>
                            <span class="an-tile-value"><?= number_format($inventorySummary['inStock']) ?></span>
                        </div>
                        <div class="an-summary-tile warn">
                            <span class="an-tile-label">Low Stock</span>
                            <span class="an-tile-value"><?= number_format($inventorySummary['lowStock']) ?></span>
                        </div>
                        <div class="an-summary-tile bad">
                            <span class="an-tile-label">Out of Stock</span>
                            <span class="an-tile-value"><?= number_format($inventorySummary['outOfStock']) ?></span>
                        </div>
                        <div class="an-summary-tile surplus">
                            <span class="an-tile-label">Overstocked</span>
                            <span class="an-tile-value"><?= number_format($inventorySummary['overstocked']) ?></span>
                        </div>
                    </div>

                    <div class="an-summary-highlight">
                        <div class="an-highlight-icon warn"><i class="bi bi-calendar-event-fill"></i></div>
                        <div>
                            <div class="an-highlight-value"><?= (int) $inventorySummary['expiringSoonCount'] ?></div>
                            <div class="an-highlight-label">Items expiring in <?= (int) $inventorySummary['expiringSoonWindowDays'] ?> days</div>
                        </div>
                    </div>
                </div>

            </div>

        <?php elseif ($tab['key'] === 'predictive'): ?>

            <!-- ============ FORECAST KPI TILES ============ -->
            <div class="an-forecast-tiles">
                <div class="an-forecast-tile">
                    <span class="an-forecast-tile-label">Patient Volume Forecast (Next 7 Days)</span>
                    <?php if ($patientFit['hasSignal']): ?>
                    <span class="an-forecast-tile-value"><?= number_format($patientForecastTotal) ?></span>
                    <span class="an-forecast-tile-sub <?= $patientForecastTotal >= $patientPast7Total ? 'up' : 'down' ?>">
                        <i class="bi <?= $patientForecastTotal >= $patientPast7Total ? 'bi-arrow-up-short' : 'bi-arrow-down-short' ?>"></i>
                        vs <?= number_format($patientPast7Total) ?> in the past 7 days
                    </span>
                    <?php else: ?>
                    <span class="an-forecast-tile-value">—</span>
                    <span class="an-forecast-tile-sub">Not enough history yet at this facility</span>
                    <?php endif; ?>
                </div>
                <div class="an-forecast-tile">
                    <span class="an-forecast-tile-label">Consultation Load Forecast (Next 7 Days)</span>
                    <?php if ($consultFit['hasSignal']): ?>
                    <span class="an-forecast-tile-value"><?= number_format($consultForecastTotal) ?></span>
                    <span class="an-forecast-tile-sub <?= $consultForecastTotal >= $consultPast7Total ? 'up' : 'down' ?>">
                        <i class="bi <?= $consultForecastTotal >= $consultPast7Total ? 'bi-arrow-up-short' : 'bi-arrow-down-short' ?>"></i>
                        vs <?= number_format($consultPast7Total) ?> in the past 7 days
                    </span>
                    <?php else: ?>
                    <span class="an-forecast-tile-value">—</span>
                    <span class="an-forecast-tile-sub">Not enough history yet at this facility</span>
                    <?php endif; ?>
                </div>
                <div class="an-forecast-tile">
                    <span class="an-forecast-tile-label">Projected New Patients This Month</span>
                    <span class="an-forecast-tile-value"><?= number_format($projectedMonthlyPatients) ?></span>
                    <span class="an-forecast-tile-sub <?= $projectedMonthlyGrowthPct >= 0 ? 'up' : 'down' ?>">
                        <i class="bi <?= $projectedMonthlyGrowthPct >= 0 ? 'bi-arrow-up-short' : 'bi-arrow-down-short' ?>"></i>
                        <?= abs($projectedMonthlyGrowthPct) ?>% vs last month's <?= number_format($newPatientsLastMonth) ?>
                    </span>
                </div>
            </div>

            <!-- ============ FORECAST TREND CHART + RECOMMENDATIONS ============ -->
            <div class="an-forecast-row">

                <div class="an-card an-trend-card">
                    <div class="an-card-header"><h3>New Patients — Actual vs. Forecast</h3></div>
                    <div class="an-forecast-legend">
                        <span><span class="dot" style="background:#1A73E8;"></span> Actual</span>
                        <span><span class="dot dashed" style="color:#7C3AED;"></span> Forecast</span>
                    </div>
                    <div class="an-trend-canvas-box">
                        <canvas id="forecastTrendChart"></canvas>
                    </div>
                </div>

                <div class="an-card">
                    <div class="an-card-header"><h3>Recommendations</h3><span class="an-ai-badge" title="Phrased by AI (Google Gemini, with Groq as a fallback) from this facility's own real data — falls back to standard rule-based guidance if AI is unavailable."><i class="bi bi-stars"></i> AI-Assisted</span></div>
                    <?php if ($recommendations === []): ?>
                    <div class="an-reco-empty">
                        <i class="bi bi-check-circle-fill"></i>
                        <p>Nothing to flag right now at <?= htmlspecialchars($facilityName) ?> — trends and stock levels look steady.</p>
                    </div>
                    <?php else: ?>
                    <div class="an-reco-list">
                        <?php foreach ($recommendations as $r): ?>
                        <div class="an-reco-card <?= htmlspecialchars($r['type']) ?>">
                            <span class="an-reco-icon"><i class="bi <?= htmlspecialchars($r['icon']) ?>"></i></span>
                            <div class="an-reco-body-wrap">
                                <div class="an-reco-title"><?= htmlspecialchars($r['title']) ?></div>
                                <p class="an-reco-body"><?= htmlspecialchars($r['body']) ?></p>
                                <?php include __DIR__ . '/../includes/shared/_reco_evidence_btn.php'; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

            </div>

            <!-- ============ 6.3.1–6.3.4 — THIS FACILITY'S OWN DISEASE/SHORTAGE/REPLENISHMENT/BARANGAY ANALYTICS ============ -->
            <div class="pn-section" style="margin-top:8px;">
                <div class="pn-section-head">
                    <h2><i class="bi bi-graph-up-arrow"></i> More Predictive Analytics for <?= htmlspecialchars($facilityName) ?></h2>
                    <p>Disease/demand and barangay trends are scoped to this facility's own real patients; medicine &amp; vaccine shortage stays system-wide (that inventory has no per-facility field — same honest exception the Overview tab's inventory sections already note).</p>
                </div>

                <ul class="nav adm-tabs" role="tablist">
                    <?php foreach ($predictiveSubTabs as $stab): ?>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= !empty($stab['active']) ? 'active' : '' ?>"
                                id="faPredTab-<?= htmlspecialchars($stab['key']) ?>-btn"
                                data-bs-toggle="tab"
                                data-bs-target="#faPredTab-<?= htmlspecialchars($stab['key']) ?>"
                                type="button" role="tab">
                            <i class="bi <?= htmlspecialchars($stab['icon']) ?>"></i> <?= htmlspecialchars($stab['label']) ?>
                        </button>
                    </li>
                    <?php endforeach; ?>
                </ul>

                <div class="tab-content an-tab-content">

                    <!-- ===== 6.3.1 — Disease & Service Demand Forecast ===== -->
                    <div class="tab-pane fade show active" id="faPredTab-disease" role="tabpanel">
                        <div class="an-forecast-tiles">
                            <?php foreach ($pt1PredictionCards as $card): ?>
                            <div class="an-forecast-tile">
                                <span class="an-forecast-tile-label"><?= htmlspecialchars($card['label']) ?></span>
                                <span class="an-forecast-tile-value"><?= htmlspecialchars($card['value']) ?></span>
                                <span class="an-forecast-tile-sub <?= $card['trendUp'] === true ? 'up' : ($card['trendUp'] === false ? 'down' : '') ?>">
                                    <?php if ($card['trendUp'] !== null): ?><i class="bi <?= $card['trendUp'] ? 'bi-arrow-up-short' : 'bi-arrow-down-short' ?>"></i><?php endif; ?>
                                    <?= htmlspecialchars($card['sub']) ?>
                                </span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($pt1ConsultVolumeAnomaly): ?>
                        <p class="pn-anomaly-note"><span class="pn-severity unusual">Unusual</span> Consultation volume over the last 7 days is a statistical outlier — more than 2 standard deviations above this facility's own 30-day baseline.</p>
                        <?php endif; ?>
                        <div class="an-forecast-row">
                            <div class="an-card">
                                <div class="an-card-header"><h3>Consultations — Actual vs. Forecast</h3></div>
                                <div class="an-forecast-legend">
                                    <span><span class="dot" style="background:#1A73E8;"></span> Actual</span>
                                    <span><span class="dot dashed" style="color:#7C3AED;"></span> Forecast</span>
                                </div>
                                <div class="an-trend-canvas-box"><canvas id="faPredT1ForecastChart"></canvas></div>
                            </div>
                            <div class="an-card pnd-card">
                                <div class="an-card-header">
                                    <h3>Potential Notifiable Disease Cases</h3>
                                </div>
                                <p class="pn-note">Keyword-matched from real diagnosis/chief-complaint text at <?= htmlspecialchars($facilityName) ?> — not a validated/coded diagnosis.</p>
                                <div class="pnd-toolbar">
                                    <select class="form-select pnd-range-select" id="faPredPNDRange" aria-label="Date range">
                                        <option value="7">Last 7 Days</option>
                                        <option value="30">Last 30 Days</option>
                                        <option value="90" selected>Last 90 Days</option>
                                        <option value="custom">Custom Range</option>
                                    </select>
                                    <div class="pnd-custom-range hc-daterange hc-daterange--sm" id="faPredPNDCustomRange" hidden>
                                        <label class="hc-date-field"><input type="date" data-hc-datepicker data-hc-range-start="faPredPND" id="faPredPNDStartDate" aria-label="Start date"><i class="bi bi-calendar3" aria-hidden="true"></i></label>
                                        <span class="hc-date-sep" aria-hidden="true">–</span>
                                        <label class="hc-date-field"><input type="date" data-hc-datepicker data-hc-range-end="faPredPND" id="faPredPNDEndDate" aria-label="End date"><i class="bi bi-calendar3" aria-hidden="true"></i></label>
                                        <button type="button" class="pnd-apply-btn" id="faPredPNDApplyRange">Apply</button>
                                    </div>
                                </div>
                                <div class="opf-summary" id="faPredPNDSummary"></div>
                                <div class="pnd-top5-list" id="faPredPNDTop5List"></div>
                                <div class="pn-empty" id="faPredPNDEmpty" style="display:none;"><i class="bi bi-check-circle-fill"></i><p>No notifiable-disease cases in this date range.</p></div>
                                <div class="pnd-actions">
                                    <button type="button" class="opf-viewall-btn" id="faPredPNDViewTrendsBtn" data-bs-toggle="modal" data-bs-target="#faPredPNDTrendsModal"><i class="bi bi-graph-up"></i> View Trends</button>
                                    <button type="button" class="opf-viewall-btn" id="faPredPNDViewAllBtn" data-bs-toggle="modal" data-bs-target="#faPredPNDAllModal"><i class="bi bi-table"></i> View All</button>
                                </div>
                            </div>
                        </div>

                        <div class="modal fade" id="faPredPNDTrendsModal" tabindex="-1" aria-labelledby="faPredPNDTrendsModalLabel" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered modal-lg">
                                <div class="modal-content opf-modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title" id="faPredPNDTrendsModalLabel">Disease Case Trends</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="pnd-trends-toolbar">
                                            <div class="opf-seg" id="faPredPNDGranularitySeg" role="tablist" aria-label="Aggregation">
                                                <button type="button" class="opf-seg-btn active" data-granularity="week">Weekly</button>
                                                <button type="button" class="opf-seg-btn" data-granularity="month">Monthly</button>
                                            </div>
                                        </div>
                                        <div class="an-trend-canvas-box" style="min-height:320px;"><canvas id="faPredPNDTrendsChart"></canvas></div>
                                        <div class="pn-empty" id="faPredPNDTrendsEmpty" style="display:none;"><i class="bi bi-check-circle-fill"></i><p>No notifiable-disease cases in this date range.</p></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="modal fade" id="faPredPNDAllModal" tabindex="-1" aria-labelledby="faPredPNDAllModalLabel" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered modal-lg">
                                <div class="modal-content opf-modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title" id="faPredPNDAllModalLabel">All Notifiable Disease Categories</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="opf-modal-toolbar">
                                            <div class="opf-modal-search">
                                                <i class="bi bi-search"></i>
                                                <input type="text" id="faPredPNDAllSearch" placeholder="Search disease category...">
                                            </div>
                                            <select class="form-select opf-sort-select" id="faPredPNDAllSort" aria-label="Sort">
                                                <option value="count-desc" selected>Highest to Lowest</option>
                                                <option value="count-asc">Lowest to Highest</option>
                                                <option value="name-asc">Name (A-Z)</option>
                                            </select>
                                        </div>
                                        <div class="opf-modal-table-wrap">
                                            <table class="opf-modal-table">
                                                <thead>
                                                    <tr>
                                                        <th>Disease Category</th>
                                                        <th>Cases</th>
                                                        <th>First Reported</th>
                                                        <th>Last Reported</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="faPredPNDAllTableBody"></tbody>
                                            </table>
                                            <p class="opf-modal-empty" id="faPredPNDAllEmpty" style="display:none;">No categories match your search.</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="an-forecast-row">
                            <?php $riskCardRows = $pt1RiskRows; $riskCardGroup = 'disease'; include __DIR__ . '/../includes/shared/_risk_alert_card.php'; ?>
                            <div class="an-card">
                                <div class="an-card-header"><h3>Recommendations</h3><span class="an-ai-badge" title="Phrased by AI (Google Gemini, with Groq as a fallback) from this facility's own real data — falls back to standard rule-based guidance if AI is unavailable."><i class="bi bi-stars"></i> AI-Assisted</span></div>
                                <?php if ($pt1Recommendations === []): ?>
                                <div class="an-reco-empty"><i class="bi bi-check-circle-fill"></i><p>Nothing to flag right now — case trends look steady.</p></div>
                                <?php else: ?>
                                <div class="an-reco-list">
                                    <?php foreach ($pt1Recommendations as $r): ?>
                                    <div class="an-reco-card <?= htmlspecialchars($r['type']) ?>">
                                        <span class="an-reco-icon"><i class="bi <?= htmlspecialchars($r['icon']) ?>"></i></span>
                                        <div class="an-reco-body-wrap">
                                            <div class="an-reco-title"><?= htmlspecialchars($r['title']) ?></div>
                                            <p class="an-reco-body"><?= htmlspecialchars($r['body']) ?></p>
                                            <?php include __DIR__ . '/../includes/shared/_reco_evidence_btn.php'; ?>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- ===== 6.3.2 — Medicine & Vaccine Shortage (system-wide) ===== -->
                    <div class="tab-pane fade" id="faPredTab-shortage" role="tabpanel">
                        <div class="an-forecast-tiles">
                            <?php foreach ($pt2PredictionCards as $card): ?>
                            <div class="an-forecast-tile">
                                <span class="an-forecast-tile-label"><?= htmlspecialchars($card['label']) ?></span>
                                <span class="an-forecast-tile-value"><?= htmlspecialchars($card['value']) ?></span>
                                <span class="an-forecast-tile-sub"><?= htmlspecialchars($card['sub']) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="an-card psd-card">
                            <div class="an-card-header psd-header">
                                <div class="psd-header-title">
                                    <h3>Projected Stock Decline</h3>
                                    <p class="pn-note">System-wide stock pace — inventory has no per-facility field in this app's schema.</p>
                                </div>
                                <?php if ($pt2ItemList !== []): ?>
                                <div class="psd-header-controls">
                                    <div class="psd-dropdown" id="faPredPSDDropdown">
                                        <button type="button" class="psd-dropdown-btn" id="faPredPSDDropdownBtn" aria-haspopup="listbox" aria-expanded="false">
                                            <span id="faPredPSDDropdownLabel">—</span>
                                            <i class="bi bi-chevron-down"></i>
                                        </button>
                                        <div class="psd-dropdown-panel" id="faPredPSDDropdownPanel" hidden>
                                            <div class="psd-dropdown-search">
                                                <i class="bi bi-search"></i>
                                                <input type="text" id="faPredPSDDropdownSearch" placeholder="Search medicine or vaccine..." autocomplete="off">
                                            </div>
                                            <div class="opf-seg psd-dropdown-seg" id="faPredPSDDropdownSeg" role="tablist" aria-label="Filter by category">
                                                <button type="button" class="opf-seg-btn active" data-category="all">All</button>
                                                <button type="button" class="opf-seg-btn" data-category="medicine">Medicines</button>
                                                <button type="button" class="opf-seg-btn" data-category="vaccine">Vaccines</button>
                                            </div>
                                            <ul class="psd-dropdown-list" id="faPredPSDDropdownList" role="listbox"></ul>
                                        </div>
                                    </div>
                                    <select class="form-select psd-period-select" id="faPredPSDPeriod" aria-label="Forecast period">
                                        <option value="7">7 Days</option>
                                        <option value="14">14 Days</option>
                                        <option value="30" selected>30 Days</option>
                                    </select>
                                    <button type="button" class="psd-refresh-btn" id="faPredPSDRefresh" aria-label="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php if ($pt2DefaultDetail === null): ?>
                            <div class="pn-empty"><i class="bi bi-info-circle-fill"></i><p>No medicines or vaccines on record yet.</p></div>
                            <?php else: ?>
                            <div id="faPredPSDSharedNameNote"></div>
                            <div class="psd-summary" id="faPredPSDSummary"></div>
                            <div class="an-forecast-legend" id="faPredPSDLegend">
                                <span><span class="dot" style="background:#1A73E8;"></span> Historical stock (past 7 days)</span>
                                <span><span class="dot dashed" style="color:#D93025;"></span> Projected stock</span>
                                <span><span class="dot dashed" style="color:#E8710A;"></span> Reorder level</span>
                            </div>
                            <div class="an-trend-canvas-box"><canvas id="faPredT2StockProjectionChart"></canvas></div>
                            <div class="psd-recommendation" id="faPredPSDRecommendation"></div>
                            <?php endif; ?>
                        </div>
                        <div class="an-card opf-card">
                            <div class="an-card-header">
                                <h3>Order/Prescription Frequency</h3>
                                <?php if ($pt2OrderFrequencyBreakdown !== []): ?>
                                <button type="button" class="opf-viewall-btn" data-bs-toggle="modal" data-bs-target="#faPredOPFModal"><i class="bi bi-table"></i> View All Items</button>
                                <?php endif; ?>
                            </div>
                            <?php if ($pt2OrderFrequencyBreakdown === []): ?>
                            <div class="pn-empty"><i class="bi bi-info-circle-fill"></i><p>No medicines or vaccines on record yet.</p></div>
                            <?php else: ?>
                            <p class="pn-note">How often each medicine and vaccine has been ordered or prescribed.</p>
                            <div class="opf-toolbar">
                                <div class="opf-seg" id="faPredOPFCategorySeg" role="tablist" aria-label="Filter by category">
                                    <button type="button" class="opf-seg-btn active" data-category="all">All Items</button>
                                    <button type="button" class="opf-seg-btn" data-category="medicine">Medicines</button>
                                    <button type="button" class="opf-seg-btn" data-category="vaccine">Vaccines</button>
                                </div>
                                <select class="form-select opf-range-select" id="faPredOPFRange" aria-label="Date range">
                                    <option value="7">Last 7 Days</option>
                                    <option value="30" selected>Last 30 Days</option>
                                    <option value="90">Last 90 Days</option>
                                    <option value="all">All Time</option>
                                </select>
                            </div>
                            <div class="opf-summary">
                                <div class="opf-stat">
                                    <span class="opf-stat-value" id="faPredOPFTotalRequests">0</span>
                                    <span class="opf-stat-label">Total Requests</span>
                                </div>
                                <div class="opf-stat">
                                    <span class="opf-stat-value" id="faPredOPFItemsRequested">0</span>
                                    <span class="opf-stat-label">Items Requested</span>
                                </div>
                            </div>
                            <div class="opf-top5-list" id="faPredOPFTop5List"></div>
                            <p class="opf-top5-empty" id="faPredOPFTop5Empty" style="display:none;">No items match this filter.</p>
                            <?php endif; ?>
                        </div>

                        <div class="modal fade" id="faPredOPFModal" tabindex="-1" aria-labelledby="faPredOPFModalLabel" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered modal-lg">
                                <div class="modal-content opf-modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title" id="faPredOPFModalLabel">Order/Prescription Frequency — All Items</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="opf-modal-toolbar">
                                            <div class="opf-modal-search">
                                                <i class="bi bi-search"></i>
                                                <input type="text" id="faPredOPFModalSearch" placeholder="Search by item name...">
                                            </div>
                                            <div class="opf-seg" id="faPredOPFModalCategorySeg" role="tablist" aria-label="Filter by category">
                                                <button type="button" class="opf-seg-btn active" data-category="all">All</button>
                                                <button type="button" class="opf-seg-btn" data-category="medicine">Medicines</button>
                                                <button type="button" class="opf-seg-btn" data-category="vaccine">Vaccines</button>
                                            </div>
                                            <select class="form-select opf-sort-select" id="faPredOPFModalSort" aria-label="Sort">
                                                <option value="total-desc" selected>Highest to Lowest</option>
                                                <option value="total-asc">Lowest to Highest</option>
                                                <option value="name-asc">Name (A-Z)</option>
                                            </select>
                                        </div>
                                        <div class="opf-modal-table-wrap">
                                            <table class="opf-modal-table">
                                                <thead>
                                                    <tr>
                                                        <th>Item</th>
                                                        <th>Type</th>
                                                        <th>Orders</th>
                                                        <th>Dispensed</th>
                                                        <th>Prescriptions</th>
                                                        <th>Total</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="faPredOPFModalTableBody"></tbody>
                                            </table>
                                            <p class="opf-modal-empty" id="faPredOPFModalEmpty" style="display:none;">No items match your search.</p>
                                        </div>
                                        <div class="opf-modal-pagination" id="faPredOPFModalPagination"></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="an-forecast-row">
                            <?php $riskCardRows = $pt2RiskRows; $riskCardGroup = 'shortage'; include __DIR__ . '/../includes/shared/_risk_alert_card.php'; ?>
                            <div class="an-card">
                                <div class="an-card-header"><h3>Recommendations</h3><span class="an-ai-badge" title="Phrased by AI (Google Gemini, with Groq as a fallback) from this facility's own real data — falls back to standard rule-based guidance if AI is unavailable."><i class="bi bi-stars"></i> AI-Assisted</span></div>
                                <?php if ($pt2Recommendations === []): ?>
                                <div class="an-reco-empty"><i class="bi bi-check-circle-fill"></i><p>Nothing to flag right now — stock levels look steady.</p></div>
                                <?php else: ?>
                                <div class="an-reco-list">
                                    <?php foreach ($pt2Recommendations as $r): ?>
                                    <div class="an-reco-card <?= htmlspecialchars($r['type']) ?>">
                                        <span class="an-reco-icon"><i class="bi <?= htmlspecialchars($r['icon']) ?>"></i></span>
                                        <div class="an-reco-body-wrap">
                                            <div class="an-reco-title"><?= htmlspecialchars($r['title']) ?></div>
                                            <p class="an-reco-body"><?= htmlspecialchars($r['body']) ?></p>
                                            <?php include __DIR__ . '/../includes/shared/_reco_evidence_btn.php'; ?>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- ===== 6.3.3 — Inventory Replenishment (stock_requests scoped to this facility) ===== -->
                    <div class="tab-pane fade" id="faPredTab-replenishment" role="tabpanel">
                        <div class="an-forecast-tiles">
                            <?php foreach ($pt3PredictionCards as $card): ?>
                            <div class="an-forecast-tile">
                                <span class="an-forecast-tile-label"><?= htmlspecialchars($card['label']) ?></span>
                                <span class="an-forecast-tile-value"><?= htmlspecialchars($card['value']) ?></span>
                                <span class="an-forecast-tile-sub"><?= htmlspecialchars($card['sub']) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="an-forecast-row">
                            <div class="an-card">
                                <div class="an-card-header"><h3>Reorder Urgency — Top Items</h3></div>
                                <?php if ($pt3RankedItems === []): ?>
                                <div class="pn-empty"><i class="bi bi-check-circle-fill"></i><p>Nothing needs reordering right now.</p></div>
                                <?php else: ?>
                                <div class="an-inv-list-header"><span>Days Left</span></div>
                                <?php foreach ($pt3RankedItems as $item): ?>
                                <div class="an-inv-row">
                                    <span class="an-inv-row-name"><?= htmlspecialchars($item['name']) ?></span>
                                    <div class="an-inv-row-bar-track"><div class="an-inv-row-bar-fill" style="width:<?= round($item['currentStock'] / $pt3RankedMax * 100) ?>%;"></div></div>
                                    <span class="an-inv-row-value"><?= $item['alreadyOut'] ? 'Out' : (int) $item['daysUntilStockout'] ?></span>
                                </div>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                            <div class="an-card">
                                <div class="an-card-header"><h3>Weekly Stock Request Volume — <?= htmlspecialchars($facilityName) ?></h3></div>
                                <?php if ($pt3RequestVolume['labels'] === []): ?>
                                <div class="pn-empty"><i class="bi bi-info-circle-fill"></i><p>No stock requests on record for this facility.</p></div>
                                <?php else: ?>
                                <div class="an-trend-canvas-box"><canvas id="faPredT3RequestVolumeChart"></canvas></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="an-forecast-row">
                            <?php $riskCardRows = $pt3RiskRows; $riskCardGroup = 'replenishment'; include __DIR__ . '/../includes/shared/_risk_alert_card.php'; ?>
                            <div class="an-card">
                                <div class="an-card-header"><h3>Recommendations</h3><span class="an-ai-badge" title="Phrased by AI (Google Gemini, with Groq as a fallback) from this facility's own real data — falls back to standard rule-based guidance if AI is unavailable."><i class="bi bi-stars"></i> AI-Assisted</span></div>
                                <?php if ($pt3Recommendations === []): ?>
                                <div class="an-reco-empty"><i class="bi bi-check-circle-fill"></i><p>Nothing to flag right now — replenishment looks on track.</p></div>
                                <?php else: ?>
                                <div class="an-reco-list">
                                    <?php foreach ($pt3Recommendations as $r): ?>
                                    <div class="an-reco-card <?= htmlspecialchars($r['type']) ?>">
                                        <span class="an-reco-icon"><i class="bi <?= htmlspecialchars($r['icon']) ?>"></i></span>
                                        <div class="an-reco-body-wrap">
                                            <div class="an-reco-title"><?= htmlspecialchars($r['title']) ?></div>
                                            <p class="an-reco-body"><?= htmlspecialchars($r['body']) ?></p>
                                            <?php include __DIR__ . '/../includes/shared/_reco_evidence_btn.php'; ?>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- ===== 6.3.4 — Consultation Trends by Barangay ===== -->
                    <div class="tab-pane fade" id="faPredTab-barangay" role="tabpanel">
                        <div class="an-forecast-tiles" style="grid-template-columns:repeat(2,1fr);">
                            <?php foreach ($pt4PredictionCards as $card): ?>
                            <div class="an-forecast-tile">
                                <span class="an-forecast-tile-label"><?= htmlspecialchars($card['label']) ?></span>
                                <span class="an-forecast-tile-value"><?= htmlspecialchars($card['value']) ?></span>
                                <span class="an-forecast-tile-sub"><?= htmlspecialchars($card['sub']) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="an-forecast-row">
                            <div class="an-card">
                                <div class="an-card-header"><h3>This Facility's Patients — Actual vs. Forecast</h3></div>
                                <div class="an-forecast-legend">
                                    <span><span class="dot" style="background:#1A73E8;"></span> Actual</span>
                                    <span><span class="dot dashed" style="color:#7C3AED;"></span> Forecast</span>
                                </div>
                                <div class="an-trend-canvas-box"><canvas id="faPredT4ForecastChart"></canvas></div>
                            </div>
                            <div class="an-card">
                                <div class="an-card-header"><h3>Consultations by Barangay (Last 30 Days)</h3></div>
                                <p class="pn-note">This facility's own patients only, restricted to the 11 real barangays this clinic covers.</p>
                                <div class="an-trend-canvas-box small"><canvas id="faPredT4BarangayChart"></canvas></div>
                                <div class="an-inv-list-header"><span>Consultations</span></div>
                                <?php foreach ($pt4Barangays as $b): ?>
                                <div class="an-inv-row">
                                    <span class="an-inv-row-name"><?= htmlspecialchars($b['barangay']) ?></span>
                                    <div class="an-inv-row-bar-track"><div class="an-inv-row-bar-fill" style="width:<?= round($b['total30'] / $pt4Max * 100) ?>%;"></div></div>
                                    <span class="an-inv-row-value"><?= (int) $b['total30'] ?><i class="bi pn-trend-arrow <?= $b['arrow'] ?> bi-arrow-<?= $b['arrow'] === 'flat' ? 'right' : $b['arrow'] ?>-short"></i></span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="an-forecast-row">
                            <?php $riskCardRows = $pt4RiskRows; $riskCardGroup = 'barangay'; include __DIR__ . '/../includes/shared/_risk_alert_card.php'; ?>
                            <div class="an-card">
                                <div class="an-card-header"><h3>Recommendations</h3><span class="an-ai-badge" title="Phrased by AI (Google Gemini, with Groq as a fallback) from this facility's own real data — falls back to standard rule-based guidance if AI is unavailable."><i class="bi bi-stars"></i> AI-Assisted</span></div>
                                <?php if ($pt4Recommendations === []): ?>
                                <div class="an-reco-empty"><i class="bi bi-check-circle-fill"></i><p>Nothing to flag right now — demand looks steady across covered barangays.</p></div>
                                <?php else: ?>
                                <div class="an-reco-list">
                                    <?php foreach ($pt4Recommendations as $r): ?>
                                    <div class="an-reco-card <?= htmlspecialchars($r['type']) ?>">
                                        <span class="an-reco-icon"><i class="bi <?= htmlspecialchars($r['icon']) ?>"></i></span>
                                        <div class="an-reco-body-wrap">
                                            <div class="an-reco-title"><?= htmlspecialchars($r['title']) ?></div>
                                            <p class="an-reco-body"><?= htmlspecialchars($r['body']) ?></p>
                                            <?php include __DIR__ . '/../includes/shared/_reco_evidence_btn.php'; ?>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

        <?php elseif ($tab['key'] === 'patients'): ?>

            <div class="an-summary-tiles" style="margin-bottom:20px;">
                <div class="an-summary-tile"><span class="an-tile-label">Total Patients</span><span class="an-tile-value"><?= number_format($totalPatients) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">Male</span><span class="an-tile-value"><?= number_format($patientsMaleCount) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">Female</span><span class="an-tile-value"><?= number_format($patientsFemaleCount) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">Average Age</span><span class="an-tile-value"><?= $patientsAverageAge ?></span></div>
            </div>

            <div class="an-scroll-row">
                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Patients by Barangay</h3>
                        <?php if ($patientsByBarangay !== []): ?>
                        <span class="an-card-header-note"><?= count($patientsByBarangay) ?> barangay<?= count($patientsByBarangay) === 1 ? '' : 's' ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($patientsByBarangay === []): ?>
                    <div class="an-card-empty">
                        <i class="bi bi-geo-alt"></i>
                        <p><?= $totalPatients > 0
                            ? 'No barangay data is available yet — none of this facility\'s patients have a barangay on file.'
                            : 'No patients registered at this facility yet.' ?></p>
                    </div>
                    <?php else: ?>
                    <div class="an-bar-list-header"><span>Barangay</span><span>Patients</span></div>
                    <div class="an-bar-list">
                        <?php foreach ($patientsByBarangay as $b): ?>
                        <div class="an-bar-row">
                            <span class="an-bar-name" title="<?= htmlspecialchars($b['label']) ?>"><?= htmlspecialchars($b['label']) ?></span>
                            <div class="an-inv-row-bar-track"><div class="an-inv-row-bar-fill" style="width:<?= round($b['value'] / $patientsByBarangayMax * 100) ?>%;"></div></div>
                            <span class="an-bar-value"><?= number_format($b['value']) ?> <span class="an-bar-pct"><?= rtrim(rtrim(number_format($b['pct'], 1), '0'), '.') ?>%</span></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($patientsWithoutBarangayCount > 0): ?>
                    <p class="an-bar-footnote"><i class="bi bi-info-circle"></i> <?= number_format($patientsWithoutBarangayCount) ?> patient<?= $patientsWithoutBarangayCount === 1 ? ' has' : 's have' ?> no barangay on file and <?= $patientsWithoutBarangayCount === 1 ? 'is' : 'are' ?> not counted above.</p>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>

                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Recently Registered</h3>
                        <?php if ($recentPatientsTable !== []): ?>
                        <span class="an-card-header-note">Latest <?= count($recentPatientsTable) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($recentPatientsTable === []): ?>
                    <p class="adm-table-empty">No patients registered at this facility yet.</p>
                    <?php else: ?>
                    <div class="adm-table-wrap an-scroll-table">
                        <table class="adm-table">
                            <thead><tr><th>Name</th><th>Age</th><th>Gender</th><th>Barangay</th><th>Registered</th></tr></thead>
                            <tbody>
                                <?php foreach ($recentPatientsTable as $p): ?>
                                <tr>
                                    <td><?= htmlspecialchars($p['name']) ?></td>
                                    <td><?= (int) $p['age'] ?></td>
                                    <td><?= htmlspecialchars($p['gender']) ?></td>
                                    <td><?= htmlspecialchars($p['barangay'] ?? '—') ?></td>
                                    <td><?= htmlspecialchars($p['dateRegistered']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($tab['key'] === 'records'): ?>

            <div class="an-summary-tiles" style="margin-bottom:20px;">
                <div class="an-summary-tile"><span class="an-tile-label">Total Records</span><span class="an-tile-value"><?= number_format($recordsTotal) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">This Month</span><span class="an-tile-value"><?= number_format($recordsThisMonth) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">Consultation Records</span><span class="an-tile-value"><?= number_format($recordsConsultationCount) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">Laboratory Records</span><span class="an-tile-value"><?= number_format($recordsLaboratoryCount) ?></span></div>
            </div>

            <div class="an-scroll-row">
                <div class="an-card an-scroll-card an-donut-card">
                    <div class="an-card-header"><h3>Records by Type</h3></div>
                    <?php if ($recordsByTypeTotal > 0): ?>
                    <div class="an-donut-wrap">
                        <div class="an-donut-canvas-box">
                            <canvas id="recordsByTypeChart"></canvas>
                            <div class="an-donut-center"><div class="an-donut-total"><?= number_format($recordsByTypeTotal) ?></div><div class="an-donut-total-label">Total Records</div></div>
                        </div>
                    </div>
                    <div class="an-donut-legend">
                        <?php foreach ($recordsByType as $rt): ?>
                        <div class="legend-row">
                            <span class="dot" style="background:<?= htmlspecialchars($rt['color']) ?>;"></span>
                            <span class="legend-label"><?= htmlspecialchars($rt['label']) ?></span>
                            <span class="legend-value"><?= number_format($rt['value']) ?> (<?= rtrim(rtrim(number_format($rt['value'] / $recordsByTypeTotal * 100, 1), '0'), '.') ?>%)</span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <p class="adm-table-empty">No medical records at this facility yet.</p>
                    <?php endif; ?>
                </div>

                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Recent Records</h3>
                        <?php if ($recentRecordsTable !== []): ?>
                        <span class="an-card-header-note">Latest <?= count($recentRecordsTable) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($recentRecordsTable === []): ?>
                    <p class="adm-table-empty">No medical records at this facility yet.</p>
                    <?php else: ?>
                    <div class="adm-table-wrap an-scroll-table">
                        <table class="adm-table an-records-table">
                            <thead><tr><th>Date</th><th>Patient</th><th>Type</th><th>Title</th><th>Provider</th></tr></thead>
                            <tbody>
                                <?php foreach ($recentRecordsTable as $r): ?>
                                <tr>
                                    <td class="col-date"><?= htmlspecialchars($r['date']) ?></td>
                                    <td class="col-patient"><?= htmlspecialchars($r['patientName']) ?></td>
                                    <td class="col-type"><?= htmlspecialchars($r['type']) ?></td>
                                    <td class="col-title"><?= htmlspecialchars($r['title']) ?></td>
                                    <td class="col-provider"><?= htmlspecialchars($r['provider']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($tab['key'] === 'medical_history'): ?>

            <?php
            // Same report as the sub-admin's Medical History tab, for the
            // facility this page is showing. Its filter links keep
            // facility_id and add tab=medical_history so a reload reopens
            // this tab; $_GET is restored afterward so the other tabs'
            // links are unaffected.
            require_once __DIR__ . '/../includes/admin/medical_history_summary_firestore.php';
            $faGetBeforeMh = $_GET;
            $_GET['tab'] = 'medical_history';
            $mhExportReport = 'medical_history';
            require __DIR__ . '/../includes/shared/_medical_history_summary_view.php';
            $_GET = $faGetBeforeMh;
            ?>

        <?php elseif ($tab['key'] === 'services'): ?>

            <!-- Every service this facility provides — Consultation,
                 Pharmacy, Laboratory and X-ray ($serviceOverview,
                 includes/admin/facility_analytics_firestore.php). -->
            <div class="an-service-grid">
                <?php foreach ($serviceOverview as $svc): ?>
                <div class="an-service-card">
                    <div class="an-service-head">
                        <span class="an-service-icon" style="background:<?= htmlspecialchars($svc['bg']) ?>; color:<?= htmlspecialchars($svc['color']) ?>;"><i class="bi <?= htmlspecialchars($svc['icon']) ?>"></i></span>
                        <span class="an-service-name"><?= htmlspecialchars($svc['label']) ?></span>
                    </div>
                    <div class="an-service-total"><?= number_format($svc['total']) ?></div>
                    <div class="an-service-sub"><?= number_format($svc['thisMonth']) ?> this month</div>
                    <div class="an-service-bar" title="<?= (int) $svc['donePct'] ?>% <?= htmlspecialchars(strtolower($svc['doneLabel'])) ?>"><span style="width:<?= (int) $svc['donePct'] ?>%; background:<?= htmlspecialchars($svc['color']) ?>;"></span></div>
                    <div class="an-service-split">
                        <span><b><?= number_format($svc['done']) ?></b> <?= htmlspecialchars($svc['doneLabel']) ?></span>
                        <span class="<?= $svc['waiting'] > 0 ? 'is-waiting' : '' ?>"><b><?= number_format($svc['waiting']) ?></b> <?= htmlspecialchars($svc['waitingLabel']) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <h3 class="an-service-section-title">Consultations</h3>

            <div class="an-charts-row" style="grid-template-columns:1fr 1.6fr;">
                <div class="an-card">
                    <div class="an-card-header"><h3>Consultations by Status</h3></div>
                    <?php if ($servicesByStatusTotal > 0): ?>
                    <div class="an-donut-wrap">
                        <div class="an-donut-canvas-box">
                            <canvas id="servicesByStatusChart"></canvas>
                            <div class="an-donut-center"><div class="an-donut-total"><?= number_format($servicesByStatusTotal) ?></div><div class="an-donut-total-label">Total</div></div>
                        </div>
                    </div>
                    <div class="an-donut-legend">
                        <?php foreach ($servicesByStatus as $s): ?>
                        <div class="legend-row">
                            <span class="dot" style="background:<?= htmlspecialchars($s['color']) ?>;"></span>
                            <span class="legend-label"><?= htmlspecialchars($s['label']) ?></span>
                            <span class="legend-value"><?= number_format($s['value']) ?> (<?= rtrim(rtrim(number_format($s['value'] / $servicesByStatusTotal * 100, 1), '0'), '.') ?>%)</span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <p class="adm-table-empty">No consultations at this facility yet.</p>
                    <?php endif; ?>
                </div>

                <div class="an-card">
                    <div class="an-card-header"><h3>All Service Types</h3></div>
                    <?php if ($servicesTable === []): ?>
                    <p class="adm-table-empty">No consultations at this facility yet.</p>
                    <?php else: ?>
                    <div class="adm-table-wrap">
                        <table class="adm-table">
                            <thead><tr><th>Service Type</th><th>Count</th><th>Share</th></tr></thead>
                            <tbody>
                                <?php foreach ($servicesTable as $s): ?>
                                <tr>
                                    <td><?= htmlspecialchars($s['label']) ?></td>
                                    <td><?= number_format($s['value']) ?></td>
                                    <td><?= rtrim(rtrim(number_format($s['pct'], 1), '0'), '.') ?>%</td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Laboratory / X-ray / Pharmacy breakdowns — bar per row, share of that service's total. -->
            <h3 class="an-service-section-title">Laboratory, X-ray &amp; Pharmacy</h3>
            <div class="an-charts-row an-service-breakdowns">
                <?php foreach ([
                    ['title' => 'Laboratory Tests by Type', 'rows' => $labByType, 'color' => '#1A73E8', 'empty' => 'No laboratory tests at this facility yet.'],
                    ['title' => 'X-ray Exams', 'rows' => $xrayByExam, 'color' => '#8B5CF6', 'empty' => 'No X-ray exams at this facility yet.'],
                    ['title' => 'Most Ordered Pharmacy Items', 'rows' => $pharmacyByItem, 'color' => '#1E8E3E', 'empty' => 'No pharmacy orders at this facility yet.'],
                ] as $breakdown):
                    $bdMax = $breakdown['rows'] === [] ? 1 : max($breakdown['rows']);
                ?>
                <div class="an-card">
                    <div class="an-card-header"><h3><?= htmlspecialchars($breakdown['title']) ?></h3></div>
                    <?php if ($breakdown['rows'] === []): ?>
                    <p class="adm-table-empty"><?= htmlspecialchars($breakdown['empty']) ?></p>
                    <?php else: ?>
                    <div class="an-service-bars">
                        <?php foreach ($breakdown['rows'] as $label => $count): ?>
                        <div class="an-service-bar-row">
                            <span class="an-service-bar-label" title="<?= htmlspecialchars($label) ?>"><?= htmlspecialchars($label) ?></span>
                            <span class="an-service-bar-track"><span style="width:<?= round($count / $bdMax * 100, 1) ?>%; background:<?= $breakdown['color'] ?>;"></span></span>
                            <span class="an-service-bar-value"><?= number_format($count) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

        <?php elseif ($tab['key'] === 'staff'): ?>

            <div class="an-summary-tiles" style="margin-bottom:20px; grid-template-columns:repeat(3,1fr);">
                <div class="an-summary-tile"><span class="an-tile-label">Total Staff</span><span class="an-tile-value"><?= number_format($facilityStaffCount) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">Doctors</span><span class="an-tile-value"><?= number_format($staffRoleTallies['doctor'] ?? 0) ?></span></div>
                <div class="an-summary-tile"><span class="an-tile-label">Medical Staff</span><span class="an-tile-value"><?= number_format($staffRoleTallies['healthcare_staff'] ?? 0) ?></span></div>
            </div>

            <div class="an-scroll-row">
                <div class="an-card an-scroll-card an-donut-card">
                    <div class="an-card-header"><h3>Staff by Role</h3></div>
                    <?php if ($staffByRoleTotal > 0): ?>
                    <div class="an-donut-wrap">
                        <div class="an-donut-canvas-box">
                            <canvas id="staffByRoleChart"></canvas>
                            <div class="an-donut-center"><div class="an-donut-total"><?= number_format($staffByRoleTotal) ?></div><div class="an-donut-total-label">Total</div></div>
                        </div>
                    </div>
                    <div class="an-donut-legend">
                        <?php foreach ($staffByRole as $s): ?>
                        <div class="legend-row">
                            <span class="dot" style="background:<?= htmlspecialchars($s['color']) ?>;"></span>
                            <span class="legend-label"><?= htmlspecialchars($s['label']) ?></span>
                            <span class="legend-value"><?= number_format($s['value']) ?> (<?= rtrim(rtrim(number_format($s['value'] / $staffByRoleTotal * 100, 1), '0'), '.') ?>%)</span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div class="an-card-empty">
                        <i class="bi bi-people"></i>
                        <p>No staff are assigned to this facility yet.</p>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Staff Directory</h3>
                        <?php if ($staffTable !== []): ?>
                        <span class="an-card-header-note"><?= count($staffTable) ?> staff</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($staffTable === []): ?>
                    <div class="an-card-empty">
                        <i class="bi bi-person-badge"></i>
                        <p>No staff are assigned to this facility yet.</p>
                    </div>
                    <?php else: ?>
                    <div class="adm-table-wrap an-scroll-table">
                        <table class="adm-table an-staff-table">
                            <thead><tr><th>Name</th><th>Role</th><th>Email</th><th class="col-status">Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($staffTable as $s): ?>
                                <tr>
                                    <td class="col-name"><?= htmlspecialchars($s['name']) ?></td>
                                    <td class="col-role"><?= htmlspecialchars($s['role']) ?></td>
                                    <td class="col-email"><?= htmlspecialchars($s['email']) ?></td>
                                    <td class="col-status"><span class="an-status-badge status-<?= strtolower(htmlspecialchars($s['status'])) ?>"><?= htmlspecialchars($s['status']) ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($tab['key'] === 'medicines'): ?>

            <div class="an-inv-pills" style="margin-bottom:20px;">
                <div class="an-inv-pill"><span class="an-inv-pill-label">Total Medicines</span><span class="an-inv-pill-value"><?= number_format($medicineInventory['total']) ?></span></div>
                <div class="an-inv-pill good"><span class="an-inv-pill-label">In Stock</span><span class="an-inv-pill-value"><?= number_format($medicineInventory['inStock']) ?></span></div>
                <div class="an-inv-pill warn"><span class="an-inv-pill-label">Low Stock</span><span class="an-inv-pill-value"><?= number_format($medicineInventory['lowStock']) ?></span></div>
                <div class="an-inv-pill bad"><span class="an-inv-pill-label">Out of Stock</span><span class="an-inv-pill-value"><?= number_format($medicineInventory['outOfStock']) ?></span></div>
                <div class="an-inv-pill surplus"><span class="an-inv-pill-label">Overstocked</span><span class="an-inv-pill-value"><?= number_format($medicineInventory['overstocked']) ?></span></div>
            </div>

            <div class="an-scroll-row">
                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Medicines by Category</h3>
                        <?php if ($medicinesByCategory !== []): ?>
                        <span class="an-card-header-note"><?= count($medicinesByCategory) ?> categor<?= count($medicinesByCategory) === 1 ? 'y' : 'ies' ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($medicinesByCategory === []): ?>
                    <div class="an-card-empty">
                        <i class="bi bi-capsule"></i>
                        <p>No medicines on record yet, so there are no categories to show.</p>
                    </div>
                    <?php else: ?>
                    <div class="an-bar-list-header"><span>Category</span><span>Items</span></div>
                    <div class="an-bar-list">
                        <?php foreach ($medicinesByCategory as $c): ?>
                        <div class="an-bar-row">
                            <span class="an-bar-name" title="<?= htmlspecialchars($c['label']) ?>"><?= htmlspecialchars($c['label']) ?></span>
                            <div class="an-inv-row-bar-track"><div class="an-inv-row-bar-fill" style="width:<?= round($c['value'] / $medicinesByCategoryMax * 100) ?>%;"></div></div>
                            <span class="an-bar-value an-bar-value-sm"><?= number_format($c['value']) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Medicines</h3>
                        <span class="an-card-header-note">System-wide inventory<?= $medicinesTable !== [] ? ' · ' . count($medicinesTable) . ' items' : '' ?></span>
                    </div>
                    <?php if ($medicinesTable === []): ?>
                    <div class="an-card-empty">
                        <i class="bi bi-capsule"></i>
                        <p>No medicines on record yet.</p>
                    </div>
                    <?php else: ?>
                    <div class="adm-table-wrap an-scroll-table">
                        <table class="adm-table an-inventory-table">
                            <thead><tr><th>Name</th><th>Category</th><th class="col-stock">Stock</th><th>Status</th><th>Expiry</th></tr></thead>
                            <tbody>
                                <?php foreach ($medicinesTable as $m): ?>
                                <tr>
                                    <td class="col-name"><?= htmlspecialchars($m['name']) ?></td>
                                    <td class="col-category"><?= htmlspecialchars($m['category']) ?></td>
                                    <td class="col-stock"><?= number_format($m['stock']) ?></td>
                                    <td class="col-status"><span class="an-status-badge" style="background:<?= htmlspecialchars($m['status']['bg']) ?>;color:<?= htmlspecialchars($m['status']['color']) ?>;"><?= htmlspecialchars($m['status']['label']) ?></span></td>
                                    <td class="col-expiry"><?= htmlspecialchars($m['expiry']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($tab['key'] === 'vaccines'): ?>

            <div class="an-inv-pills" style="margin-bottom:20px;">
                <div class="an-inv-pill"><span class="an-inv-pill-label">Total Vaccines</span><span class="an-inv-pill-value"><?= number_format($vaccineInventory['total']) ?></span></div>
                <div class="an-inv-pill good"><span class="an-inv-pill-label">In Stock</span><span class="an-inv-pill-value"><?= number_format($vaccineInventory['inStock']) ?></span></div>
                <div class="an-inv-pill warn"><span class="an-inv-pill-label">Low Stock</span><span class="an-inv-pill-value"><?= number_format($vaccineInventory['lowStock']) ?></span></div>
                <div class="an-inv-pill bad"><span class="an-inv-pill-label">Out of Stock</span><span class="an-inv-pill-value"><?= number_format($vaccineInventory['outOfStock']) ?></span></div>
                <div class="an-inv-pill surplus"><span class="an-inv-pill-label">Overstocked</span><span class="an-inv-pill-value"><?= number_format($vaccineInventory['overstocked']) ?></span></div>
            </div>

            <div class="an-scroll-row an-scroll-row-even">
                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Immunizations Given</h3>
                        <span class="an-card-header-note">At this facility</span>
                    </div>
                    <?php if ($immunizationsByVaccineTable === []): ?>
                    <div class="an-card-empty">
                        <i class="bi bi-droplet-half"></i>
                        <p>No immunizations recorded at this facility yet.</p>
                    </div>
                    <?php else: ?>
                    <p class="an-card-subtitle"><?= number_format($immunizationsTotal) ?> total completed immunizations, all-time.</p>
                    <div class="an-bar-list-header"><span>Vaccine</span><span>Doses</span></div>
                    <div class="an-bar-list">
                        <?php foreach ($immunizationsByVaccineTable as $v): ?>
                        <div class="an-bar-row">
                            <span class="an-bar-name"><?= htmlspecialchars($v['label']) ?></span>
                            <div class="an-inv-row-bar-track"><div class="an-inv-row-bar-fill" style="width:<?= round($v['value'] / $immunizationsByVaccineMax * 100) ?>%;"></div></div>
                            <span class="an-bar-value"><?= number_format($v['value']) ?> <span class="an-bar-pct"><?= rtrim(rtrim(number_format($v['pct'], 1), '0'), '.') ?>%</span></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="an-card an-scroll-card">
                    <div class="an-card-header">
                        <h3>Vaccines by Category</h3>
                        <?php if ($vaccinesByCategory !== []): ?>
                        <span class="an-card-header-note">System-wide inventory</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($vaccinesByCategory === []): ?>
                    <div class="an-card-empty">
                        <i class="bi bi-droplet-half"></i>
                        <p>No vaccines on record yet, so there are no categories to show.</p>
                    </div>
                    <?php else: ?>
                    <div class="an-bar-scroll">
                        <div class="an-bar-section">
                            <div class="an-bar-list-header"><span>Category</span><span>Items</span></div>
                            <?php foreach ($vaccinesByCategory as $c): ?>
                            <div class="an-bar-row">
                                <span class="an-bar-name"><?= htmlspecialchars($c['label']) ?></span>
                                <div class="an-inv-row-bar-track"><div class="an-inv-row-bar-fill" style="width:<?= round($c['value'] / $vaccinesByCategoryMax * 100) ?>%;"></div></div>
                                <span class="an-bar-value"><?= number_format($c['value']) ?> <span class="an-bar-pct"><?= rtrim(rtrim(number_format($c['pct'], 1), '0'), '.') ?>%</span></span>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="an-bar-section">
                            <div class="an-bar-list-header"><span>By Form</span><span>Items</span></div>
                            <?php foreach ($vaccinesByForm as $f): ?>
                            <div class="an-bar-row">
                                <span class="an-bar-name"><?= htmlspecialchars($f['label']) ?></span>
                                <div class="an-inv-row-bar-track"><div class="an-inv-row-bar-fill" style="width:<?= round($f['value'] / $vaccinesByFormMax * 100) ?>%;"></div></div>
                                <span class="an-bar-value"><?= number_format($f['value']) ?> <span class="an-bar-pct"><?= rtrim(rtrim(number_format($f['pct'], 1), '0'), '.') ?>%</span></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="an-summary-highlight an-bar-highlight">
                        <div class="an-highlight-icon"><i class="bi bi-box-seam-fill"></i></div>
                        <div>
                            <div class="an-highlight-value"><?= number_format($vaccineStockTotal) ?> <?= $vaccineStockUnitLabel ?></div>
                            <div class="an-highlight-label">In stock across <?= number_format($vaccineInventory['total']) ?> vaccine item<?= $vaccineInventory['total'] === 1 ? '' : 's' ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="an-card an-table-card">
                <div class="an-card-header">
                    <h3>Vaccines</h3>
                    <span class="an-card-header-note">System-wide inventory<?= $vaccinesTable !== [] ? ' · ' . count($vaccinesTable) . ' items' : '' ?></span>
                </div>
                <?php if ($vaccinesTable === []): ?>
                <div class="an-card-empty">
                    <i class="bi bi-droplet-half"></i>
                    <p>No vaccines on record yet.</p>
                </div>
                <?php else: ?>
                <div class="adm-table-wrap an-scroll-table">
                    <table class="adm-table an-inventory-table">
                        <thead><tr><th>Name</th><th>Category</th><th class="col-stock">Stock</th><th>Status</th><th>Expiry</th></tr></thead>
                        <tbody>
                            <?php foreach ($vaccinesTable as $v): ?>
                            <tr>
                                <td class="col-name"><?= htmlspecialchars($v['name']) ?></td>
                                <td class="col-category"><?= htmlspecialchars($v['category']) ?></td>
                                <td class="col-stock"><?= number_format($v['stock']) ?></td>
                                <td class="col-status"><span class="an-status-badge" style="background:<?= htmlspecialchars($v['status']['bg']) ?>;color:<?= htmlspecialchars($v['status']['color']) ?>;"><?= htmlspecialchars($v['status']['label']) ?></span></td>
                                <td class="col-expiry"><?= htmlspecialchars($v['expiry']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

        <?php elseif ($tab['key'] === 'reports'): ?>

            <div class="an-card">
                <div class="an-card-header">
                    <h3>Month-over-Month Summary</h3>
                    <span class="an-card-header-note"><?= date('F Y') ?> vs <?= date('F Y', strtotime('first day of last month')) ?></span>
                </div>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead><tr><th>Metric</th><th>This Month</th><th>Last Month</th><th>Change</th></tr></thead>
                        <tbody>
                            <?php foreach ($monthlyReport as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars($row['metric']) ?></td>
                                <td><?= number_format($row['thisMonth']) ?></td>
                                <td><?= number_format($row['lastMonth']) ?></td>
                                <td>
                                    <span style="color:<?= $row['changePct'] >= 0 ? 'var(--adm-green)' : 'var(--adm-red)' ?>; font-weight:700;">
                                        <i class="bi <?= $row['changePct'] >= 0 ? 'bi-arrow-up-short' : 'bi-arrow-down-short' ?>"></i><?= abs($row['changePct']) ?>%
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php elseif ($tab['key'] === 'comparison'): ?>

            <div class="an-card">
                <div class="an-card-header">
                    <h3>Facility Comparison</h3>
                    <span class="an-card-header-note">Every real facility, side by side</span>
                </div>
                <?php if ($facilityComparisonRows === []): ?>
                <p class="adm-table-empty">No facilities on record.</p>
                <?php else: ?>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>Metric</th>
                                <?php foreach ($facilityComparisonRows as $fcRow): ?>
                                <th><?= htmlspecialchars($fcRow['name']) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($facilityComparisonMetrics as $metric): ?>
                            <tr>
                                <td><?= htmlspecialchars($metric['label']) ?></td>
                                <?php foreach ($facilityComparisonRows as $fcRow): ?>
                                <td><?= number_format($fcRow[$metric['key']]) ?></td>
                                <?php endforeach; ?>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

        <?php else: ?>
            <div class="an-tab-placeholder">
                <i class="bi bi-cone-striped"></i>
                <p>The "<?= htmlspecialchars($tab['label']) ?>" section isn't built yet — check back soon.</p>
            </div>
        <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

<?php include __DIR__ . '/../includes/shared/risk_alert_history_modal.php'; ?>
<?php include __DIR__ . '/../includes/shared/recommendation_evidence_modal.php'; ?>
</main>

<!-- Bootstrap 5 JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<link rel="stylesheet" href="<?= asset_url('/assets/css/hc-dialogs.css') ?>">
<script src="<?= asset_url('/assets/js/hc-dialogs.js') ?>"></script>
<script src="<?= asset_url('/assets/js/risk-alert-history.js') ?>"></script>
<script src="<?= asset_url('/assets/js/recommendation-evidence.js') ?>"></script>
<!-- Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<script src="<?= asset_url('/assets/js/chart-center-label.js') ?>"></script>

<script>
    // Hands all chart numbers to assets/js/facility_analytics.js without it
    // needing to parse PHP-rendered HTML — same pattern as admin_dashboard.php.
    window.FACILITY_ANALYTICS_DATA = <?= json_encode([
        'summaryCards' => array_map(fn ($c) => [
            'key' => $c['key'],
            'sparkline' => $c['sparkline'],
            'color' => $c['sparklineColor'],
        ], $summaryCards),
        'patientTrend' => $patientTrend,
        'demographics' => [
            'labels' => array_column($demographics, 'label'),
            'values' => array_column($demographics, 'value'),
            'colors' => array_column($demographics, 'color'),
        ],
        // The Card variants (not the unfiltered $medicineStockDistribution/
        // $vaccineStockDistribution — those feed Inventory Summary/
        // recommendations instead, see includes/admin/facility_analytics_firestore.php's
        // comment) — the donut on first paint must match whatever
        // ?medCategory=/?vacCategory= the URL already carries (e.g. a
        // reload, or the no-JS fallback link), not the system-wide total.
        'medicineStockDistribution' => [
            'labels' => array_column($medicineStockDistributionCard, 'label'),
            'values' => array_column($medicineStockDistributionCard, 'pct'),
            'colors' => array_column($medicineStockDistributionCard, 'color'),
        ],
        'vaccineStockDistribution' => [
            'labels' => array_column($vaccineStockDistributionCard, 'label'),
            'values' => array_column($vaccineStockDistributionCard, 'pct'),
            'colors' => array_column($vaccineStockDistributionCard, 'color'),
        ],
        'forecastTrend' => $forecastTrend,
        'recordsByType' => [
            'labels' => array_column($recordsByType, 'label'),
            'values' => array_column($recordsByType, 'value'),
            'colors' => array_column($recordsByType, 'color'),
        ],
        'servicesByStatus' => [
            'labels' => array_column($servicesByStatus, 'label'),
            'values' => array_column($servicesByStatus, 'value'),
            'colors' => array_column($servicesByStatus, 'color'),
        ],
        'staffByRole' => [
            'labels' => array_column($staffByRole, 'label'),
            'values' => array_column($staffByRole, 'value'),
            'colors' => array_column($staffByRole, 'color'),
        ],
        // The 4 additional per-facility predictive categories (6.3.1–6.3.4),
        // computed by includes/admin/facility_analytics_firestore.php via
        // includes/shared/predictive_analytics_core.php — rendered by
        // window.HCPredictiveCharts.renderAll() (assets/js/predictive-analytics.js)
        // with idPrefix "faPred" — see this page's own <script> block below.
        'predictive' => [
            't1ForecastTrend' => $pt1ForecastTrend,
            't3RequestVolume' => $pt3RequestVolume,
            't4ForecastTrend' => $pt4ForecastTrend,
            't4Barangays' => [
                'labels' => array_column($pt4Barangays, 'barangay'),
                'values' => array_column($pt4Barangays, 'total30'),
            ],
        ],
    ]) ?>;
</script>
<!-- Predictive Analytics charts (6.3.1–6.3.4) — same renderer facility_management.php uses -->
<script src="<?= asset_url('/assets/js/predictive-analytics.js') ?>"></script>
<script src="<?= asset_url('/assets/js/order-frequency.js') ?>"></script>
<script src="<?= asset_url('/assets/js/stock-projection.js') ?>"></script>
<script src="<?= asset_url('/assets/js/notifiable-diseases.js') ?>"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        if (window.FACILITY_ANALYTICS_DATA && window.FACILITY_ANALYTICS_DATA.predictive && window.HCPredictiveCharts) {
            window.HCPredictiveCharts.renderAll(window.FACILITY_ANALYTICS_DATA.predictive, 'faPred');
        }
        if (window.HCOrderFrequency) {
            window.HCOrderFrequency.init('faPred', <?= json_encode($pt2OrderFrequencyBreakdown) ?>, '<?= BASE_URL ?>/api/get-order-frequency.php');
        }
        if (window.HCStockProjection) {
            window.HCStockProjection.init('faPred', {
                items: <?= json_encode($pt2ItemList) ?>,
                defaultDetail: <?= json_encode($pt2DefaultDetail) ?>,
                apiUrl: '<?= BASE_URL ?>/api/get-stock-projection.php',
                inventoryUrl: '<?= BASE_URL ?>/admin/medicine_vaccine_inventory.php',
            });
        }
        if (window.HCNotifiableDiseases) {
            window.HCNotifiableDiseases.init('faPred', {
                facilityId: '<?= htmlspecialchars($facility['id']) ?>',
                defaultDays: <?= $pndDefaultDays ?>,
                defaultSummary: <?= json_encode($pndDefaultSummary) ?>,
                defaultTrend: <?= json_encode($pndDefaultTrend) ?>,
                apiUrl: '<?= BASE_URL ?>/api/get-disease-trends.php',
            });
        }
    });
</script>
<script src="<?= asset_url('/assets/js/admin-sidebar-toggle.js') ?>"></script>
<script src="<?= asset_url('/assets/js/facility_analytics.js') ?>"></script>
<script src="<?= asset_url('/assets/js/sortable-table.js') ?>"></script>
<script src="<?= asset_url('/assets/js/medical_history_reports.js') ?>"></script>
<script src="<?= asset_url('/assets/js/report-export.js') ?>"></script>
<script src="<?= asset_url('/assets/js/theme.js') ?>"></script>
<script src="<?= asset_url('/assets/js/live-clock.js') ?>"></script>
<!-- Maroon-themed calendar for every date input (the browser's own date
     popup can't be recolored) -- flatpickr + assets/js/hc-datepicker.js. -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.css">
<link rel="stylesheet" href="<?= asset_url('/assets/css/hc-datepicker.css') ?>">
<script src="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.js"></script>
<script src="<?= asset_url('/assets/js/hc-datepicker.js') ?>"></script>
</body>
</html>
