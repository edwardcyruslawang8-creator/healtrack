<?php
/**
 * =====================================================================
 * Shared — Predictive Analytics Core (6.3.1–6.3.4)
 * ---------------------------------------------------------------------
 * The 4 tab computations behind includes/admin/facility_analytics_firestore.php's
 * per-facility "Predictive & Prescriptive" tab — extracted into their
 * own functions (rather than left inline in that file) so each one
 * takes its input collections as parameters instead of reading
 * Firestore directly. The caller decides whether those inputs are
 * system-wide or already filtered to one facility — Medicine & Vaccine
 * Shortage is always called with system-wide inventory (no per-facility
 * field exists for it), while Disease & Demand Forecast, Inventory
 * Replenishment's request-volume half, and Consultation Trends by
 * Barangay are called with this facility's own scoped data. Same forecasting
 * method throughout (see includes/shared/forecast_helpers.php's header
 * comment): ordinary least-squares linear regression over real daily
 * counts, degrading honestly to "not enough history yet" instead of a
 * fabricated confident-looking number.
 *
 * 6.3.1 Disease & Service Demand Forecast: keyword-matches medical_records'
 * free-text diagnosis/chiefComplaint (no coded diagnosis field exists)
 * against a documented notifiable/communicable-disease list, joined to
 * each patient's real barangay.
 *
 * 6.3.2 Medicine & Vaccine Shortage: projects days-until-stockout from
 * real current stock against a real order/prescription-FREQUENCY proxy
 * (fuzzy-matched by name, since prescribing is free text) — a
 * frequency proxy, not true units consumed, since no numeric
 * dispensed-quantity field exists anywhere in this app's schema.
 * Inventory itself has no per-facility field anywhere in the schema
 * (system-wide by design — see facility_analytics_firestore.php's own
 * header comment), so a caller scoping this "per facility" is scoping
 * the ORDER data only; the stock numbers are always the same real
 * system-wide figures regardless of which facility asked.
 *
 * 6.3.3 Inventory Replenishment: built on 6.3.2's projections plus the
 * real "stock_requests" collection, which DOES carry a real per-doc
 * "facility" field — a caller can genuinely scope the request-volume/
 * gap-alert half of this tab per facility even though 6.3.2's stock
 * numbers can't be.
 *
 * 6.3.4 Consultation Trends by Barangay: real consultations joined to
 * each patient's real barangay, restricted to the 11 real barangays
 * this clinic covers.
 * =====================================================================
 */

require_once __DIR__ . '/forecast_helpers.php'; // hc_last_n_days(), hc_forecast_linear_fit(), hc_forecast_project()
require_once __DIR__ . '/inventory_match.php'; // hc_normalize_text(), hc_item_names_match()
require_once __DIR__ . '/../firestore/medicines.php'; // hc_reorder_quantity_label()
require_once __DIR__ . '/clinical_classification.php'; // hc_notifiable_disease_categories_from_registry(), hc_clinical_qualifier_terms_suspected/probable() — Firebase-backed source for hc_notifiable_disease_categories() and hc_notifiable_cases_from_records() below

// The 11 real Lipa City barangays this clinic covers — same list
// includes/medical-staff/add_patient_modal.php:163 offers at patient
// registration.
const HC_COVERED_BARANGAYS = ['Balintawak', 'Bugtong', 'Bulacnin', 'Dagatan', 'Inosluban', 'Lumbang', 'Marawoy', 'Plaridel', 'Pusil', 'San Lucas', 'Talisay'];

if (!function_exists('hc_predictive_severity_meta')) {
    /**
     * severity -> the shared Risk/Alert Indicator row shape
     * (icon/iconBg/iconColor/valueColor/badge/badgeClass), rendered via
     * admin-dashboard.css's .adm-status-list/.adm-status-row (the same
     * component the dashboard's own "Account Status Overview" uses).
     */
    function hc_predictive_severity_meta(string $severity): array
    {
        return match ($severity) {
            'critical' => ['badge' => 'CRITICAL', 'badgeClass' => 'critical', 'icon' => 'bi-exclamation-octagon-fill', 'iconBg' => '#FCE4E4', 'iconColor' => '#D93025', 'valueColor' => '#D93025'],
            'elevated', 'warning' => ['badge' => 'ELEVATED', 'badgeClass' => 'elevated', 'icon' => 'bi-exclamation-triangle-fill', 'iconBg' => '#FDECDD', 'iconColor' => '#E8710A', 'valueColor' => '#E8710A'],
            default => ['badge' => 'WATCH', 'badgeClass' => 'watch', 'icon' => 'bi-eye-fill', 'iconBg' => '#E8F0FE', 'iconColor' => '#1A73E8', 'valueColor' => '#1A73E8'],
        };
    }
}

// =======================================================================
// 6.3.1 — Disease & Service Demand Forecast
// =======================================================================

if (!function_exists('hc_notifiable_disease_categories')) {
    /**
     * Notifiable/communicable-disease keyword categories — Philippine
     * primary-care-relevant, matched case-insensitively as a substring
     * against a medical_records doc's diagnosis + chiefComplaint text.
     * Chronic/non-communicable conditions (hypertension, diabetes, etc.)
     * are deliberately NOT here — this is specifically about
     * outbreak-relevant, community-spread conditions. Factored out of
     * hc_disease_demand_forecast() below so hc_gis_seasonal_overview()
     * shares this exact same category list instead of carrying its own
     * copy that could drift out of sync.
     *
     * Real, Firebase-backed source now (includes/shared/clinical_classification.php's
     * "disease_registry" Firestore collection — admin-configurable
     * disease METADATA, never per-case approval; see that file's own
     * header comment) rather than a fixed literal — but this function's
     * own return SHAPE is unchanged, so every existing caller below
     * keeps working with zero changes of its own. Each condition's real
     * classification/GIS-eligibility/public-visibility lives alongside
     * it on the same registry doc and decides public-GIS visibility via
     * hc_is_publicly_visible(), read by
     * includes/public/gis_data_firestore.php's hc_gis_disease_overview()
     * specifically, NOT by this function or any of its other callers
     * (which all stay full-detail, unfiltered internal views).
     *
     * @return array<string, array<int, string>>
     */
    function hc_notifiable_disease_categories(): array
    {
        return hc_notifiable_disease_categories_from_registry();
    }
}

if (!function_exists('hc_disease_age_bracket')) {
    /** Real age (patients' own stored "age" field) -> a 5-bracket group label, or '' for 0/unknown. */
    function hc_disease_age_bracket(int $age): string
    {
        return match (true) {
            $age <= 0 => '',
            $age <= 9 => '0-9',
            $age <= 19 => '10-19',
            $age <= 39 => '20-39',
            $age <= 59 => '40-59',
            default => '60+',
        };
    }
}

if (!function_exists('hc_disease_causes_narrative')) {
    /**
     * Real, computed "possible causes" sentence for a set of already-
     * matched notifiable-disease cases — NOT a fixed per-category
     * lookup. Looks at the SAME real cases already shown wherever this
     * renders (GIS Mapping's Top Diseases list, Predictive Analytics'
     * risk alert rows), from up to 4 independent real signals, each
     * included only when the data actually says something (a thin or
     * one-sided dataset just produces fewer clauses, never a fabricated-
     * sounding claim):
     *   - Barangay concentration: which real barangay these cases
     *     cluster in. Naturally silent for a risk-alert row, which is
     *     already scoped to one barangay — nothing to say there.
     *   - Seasonal skew: real rainy (Jun-Nov) vs dry (Dec-May) share,
     *     only stated once there's enough of a historical spread to
     *     mean anything.
     *   - Age-group concentration: which real age bracket
     *     (hc_disease_age_bracket()) most of these patients fall in,
     *     via $patientAgeById — patients with no recorded age are
     *     simply excluded rather than counted as a bracket.
     *   - Trend: real recent-7-days vs prior-7-days change WITHIN this
     *     exact case set.
     *
     * @param array $cases A subset of hc_disease_demand_forecast()'s own 'notifiableCases' (each with date/category/barangay/patientId).
     * @param array $patientAgeById patientId => real age (int); 0/missing = unknown.
     * @return string Empty when there isn't enough real signal to say anything.
     */
    function hc_disease_causes_narrative(array $cases, array $patientAgeById): string
    {
        if ($cases === []) {
            return '';
        }

        $clauses = [];

        // --- Barangay concentration ---
        $barangays = array_values(array_filter(array_column($cases, 'barangay'), fn ($b) => $b !== ''));
        $barangayCounts = array_count_values($barangays);
        if (count($barangayCounts) > 1) {
            arsort($barangayCounts);
            $topBarangay = array_key_first($barangayCounts);
            $topShare = round($barangayCounts[$topBarangay] / count($barangays) * 100);
            if ($topShare >= 40) {
                $clauses[] = $topShare . '% of these cases are in Barangay ' . $topBarangay;
            }
        }

        // --- Seasonal skew ---
        $rainyMonths = [6, 7, 8, 9, 10, 11];
        $rainy = 0;
        $dry = 0;
        foreach ($cases as $c) {
            $ts = strtotime($c['date']);
            if ($ts === false) {
                continue;
            }
            if (in_array((int) date('n', $ts), $rainyMonths, true)) {
                $rainy++;
            } else {
                $dry++;
            }
        }
        $seasonTotal = $rainy + $dry;
        if ($seasonTotal >= 4) {
            $rainyShare = round($rainy / $seasonTotal * 100);
            if ($rainyShare >= 65) {
                $clauses[] = $rainyShare . '% occurred during the rainy season (Jun-Nov)';
            } elseif ($rainyShare <= 35) {
                $clauses[] = (100 - $rainyShare) . '% occurred during the dry season (Dec-May)';
            }
        }

        // --- Age-group concentration ---
        $bracketCounts = [];
        $knownAgeTotal = 0;
        foreach ($cases as $c) {
            $bracket = hc_disease_age_bracket((int) ($patientAgeById[$c['patientId'] ?? ''] ?? 0));
            if ($bracket === '') {
                continue;
            }
            $bracketCounts[$bracket] = ($bracketCounts[$bracket] ?? 0) + 1;
            $knownAgeTotal++;
        }
        if ($knownAgeTotal >= 3) {
            arsort($bracketCounts);
            $topBracket = array_key_first($bracketCounts);
            $topBracketShare = round($bracketCounts[$topBracket] / $knownAgeTotal * 100);
            if ($topBracketShare >= 40) {
                $clauses[] = $topBracketShare . '% of patients are age ' . $topBracket;
            }
        }

        // --- Trend (within this exact case set) ---
        $cutoff7 = date('Y-m-d', strtotime('-7 days'));
        $cutoff14 = date('Y-m-d', strtotime('-14 days'));
        $recent7 = count(array_filter($cases, fn ($c) => $c['date'] >= $cutoff7));
        $prior7 = count(array_filter($cases, fn ($c) => $c['date'] >= $cutoff14 && $c['date'] < $cutoff7));
        if ($prior7 > 0 && $recent7 > $prior7) {
            $changePct = round((($recent7 - $prior7) / $prior7) * 100);
            $clauses[] = 'cases rose ' . $changePct . '% in the last 7 days vs the 7 before';
        } elseif ($prior7 === 0 && $recent7 > 0) {
            $clauses[] = 'these are newly emerging cases with no prior-week activity';
        }

        if ($clauses === []) {
            return '';
        }

        return ucfirst(implode('; ', $clauses)) . '.';
    }
}

if (!function_exists('hc_notifiable_cases_from_records')) {
    /**
     * The real case-extraction step hc_disease_demand_forecast() itself
     * uses — split out so a caller that only needs the raw case list
     * (e.g. api/get-disease-trends.php, refreshing the "Potential
     * Notifiable Disease Cases" card's date filter) doesn't have to pay
     * for that function's much heavier risk-alert/anomaly computation
     * just to get it.
     *
     * Two-pass match per record, NOT one combined scan — 'diagnosis' is
     * the doctor's own documented conclusion (free text, but only ever
     * written by the doctor, only at consultation completion —
     * api/complete-consultation.php — and can legitimately stay blank);
     * 'chiefComplaint' is set earlier, at consultation creation, as the
     * patient's presenting complaint, often by non-physician staff,
     * before any diagnosis exists. Pass 1 scans 'diagnosis' alone across
     * every category; only when nothing matches there does pass 2 fall
     * back to 'chiefComplaint' alone.
     *
     * Each case is tagged with a 4-way 'caseClassification' (real
     * WHO/DOH case-definition convention — suspected < probable <
     * confirmed in certainty):
     *   - 'symptom_only' — only the chief complaint matched; nobody has
     *     diagnosed anything yet.
     *   - 'suspected' — the diagnosis text matched a condition but also
     *     contains lower-certainty hedging language
     *     (hc_clinical_qualifier_terms_suspected(), e.g. "suspected",
     *     "r/o") — a keyword match alone is never enough to call a case
     *     confirmed.
     *   - 'probable' — the diagnosis text contains "probable"
     *     specifically (hc_clinical_qualifier_terms_probable()) — ranks
     *     above 'suspected', below 'confirmed'.
     *   - 'confirmed' — the diagnosis text matched a condition with no
     *     hedging language present.
     * includes/public/gis_data_firestore.php's hc_gis_disease_overview()
     * (the PUBLIC GIS) only ever counts 'confirmed' cases; every internal
     * surveillance caller below (which exists precisely to catch early/
     * undiagnosed signal) keeps seeing all four.
     *
     * One category per real case — a case whose text matches more than
     * one category's keywords is counted once, under whichever
     * category's keyword it hit FIRST within whichever pass actually
     * matched (not once per matching category, and diagnosis-pass hits
     * always take priority over a chief-complaint-only hit even from a
     * different category).
     *
     * @return array<int, array{date: string, category: string, categoryId: string, barangay: string, patientId: string, caseClassification: string}>
     */
    function hc_notifiable_cases_from_records(array $medicalRecordDocs, array $patientBarangayById = []): array
    {
        $keywordCategories = hc_notifiable_disease_categories();
        $probableTerms = hc_clinical_qualifier_terms_probable();
        $suspectedTerms = hc_clinical_qualifier_terms_suspected();
        // name -> real registry doc id — 'category' stays the display
        // NAME (unchanged shape, every existing caller keeps working),
        // but 'categoryId' (added below) is the STABLE identifier a
        // renamed/reclassified disease never loses, used wherever
        // identity needs to survive a rename (chart color assignment,
        // disease-filter selection) rather than a display string that
        // can change at any time an admin edits the registry.
        $registryIdByName = array_map(fn ($entry) => $entry['id'] ?? '', hc_condition_registry_meta_by_name());

        $notifiableCases = [];
        foreach ($medicalRecordDocs as $doc) {
            $f = $doc['fields'];
            $diagnosisText = hc_normalize_text((string) ($f['diagnosis'] ?? ''));
            $chiefText = hc_normalize_text((string) ($f['chiefComplaint'] ?? ''));
            if ($diagnosisText === '' && $chiefText === '') {
                continue;
            }

            $category = null;
            $caseClassification = null;

            if ($diagnosisText !== '') {
                foreach ($keywordCategories as $cat => $keywords) {
                    foreach ($keywords as $kw) {
                        if (str_contains($diagnosisText, $kw)) {
                            $category = $cat;
                            $caseClassification = 'confirmed';
                            foreach ($suspectedTerms as $term) {
                                if (str_contains($diagnosisText, $term)) {
                                    $caseClassification = 'suspected';
                                    break;
                                }
                            }
                            if ($caseClassification === 'confirmed') {
                                foreach ($probableTerms as $term) {
                                    if (str_contains($diagnosisText, $term)) {
                                        $caseClassification = 'probable';
                                        break;
                                    }
                                }
                            }
                            break 2;
                        }
                    }
                }
            }

            if ($category === null && $chiefText !== '') {
                foreach ($keywordCategories as $cat => $keywords) {
                    foreach ($keywords as $kw) {
                        if (str_contains($chiefText, $kw)) {
                            $category = $cat;
                            $caseClassification = 'symptom_only';
                            break 2;
                        }
                    }
                }
            }

            if ($category === null) {
                continue;
            }

            $notifiableCases[] = [
                'date' => substr((string) ($f['date'] ?? ''), 0, 10),
                'category' => $category,
                'categoryId' => $registryIdByName[$category] ?? '',
                'barangay' => $patientBarangayById[$f['patientId'] ?? ''] ?? '',
                'patientId' => $f['patientId'] ?? '',
                'caseClassification' => $caseClassification,
                // Traceability for the recommendation Evidence view
                // (api/get-recommendation-evidence.php, staff-only) — the
                // source medical record and the text that matched.
                // Never sent to any public page.
                'recordId' => $doc['id'] ?? '',
                'matchedText' => trim((string) ($caseClassification === 'symptom_only' ? ($f['chiefComplaint'] ?? '') : ($f['diagnosis'] ?? ''))),
            ];
        }

        // -----------------------------------------------------------
        // Duplicate-episode suppression — the same patient's repeat
        // visits for ONE real illness (e.g. 3 Dengue follow-ups in a
        // week) must count as a single case, not three — both for this
        // function's own Watch/Elevated/Critical risk tiers below
        // (today a single patient's follow-ups can inflate those) and
        // for every downstream GIS/public aggregate that reads this
        // list. Grouped by (patientId, category), sorted chronologically
        // per group, then any case within 14 real days of the previous
        // KEPT case in that same group is collapsed into the same
        // episode (the earliest case is kept) — the same 14-day window
        // this function's own risk-tier math below already uses, for
        // consistency. A blank patientId (shouldn't happen on real
        // data, but no structural guarantee) is never grouped with
        // another blank one — there's no real patient identity to
        // dedup against, so those pass through unchanged.
        // -----------------------------------------------------------
        $byPatientCategory = [];
        $deduped = [];
        foreach ($notifiableCases as $c) {
            if ($c['patientId'] === '') {
                $deduped[] = $c;
                continue;
            }
            $byPatientCategory[$c['patientId'] . '|' . $c['category']][] = $c;
        }
        foreach ($byPatientCategory as $group) {
            usort($group, fn ($a, $b) => strcmp($a['date'], $b['date']));
            $lastKeptDate = null;
            foreach ($group as $c) {
                if ($lastKeptDate !== null && $c['date'] !== '' && $lastKeptDate !== ''
                    && (strtotime($c['date']) - strtotime($lastKeptDate)) / 86400 < 14) {
                    continue; // same episode as the already-kept case
                }
                $deduped[] = $c;
                $lastKeptDate = $c['date'];
            }
        }

        return $deduped;
    }
}

if (!function_exists('hc_disease_demand_forecast')) {
    /**
     * @param array $medicalRecordDocs Raw medical_records docs (type=consultation only), already scoped by the caller (system-wide or one facility's own).
     * @param array $consultations hc_get_all_consultations()-shaped rows, same scoping as $medicalRecordDocs.
     * @param array $patientBarangayById patientId => real barangay string.
     * @param array $patientAgeById patientId => real age (int) — optional (default []), only needed by a caller that renders hc_disease_causes_narrative()'s age-group clause; every other caller (dashboard preview widgets that never show that narrative) can omit it with no behavior change.
     */
    function hc_disease_demand_forecast(array $medicalRecordDocs, array $consultations, array $patientBarangayById, array $patientAgeById = []): array
    {
        $notifiableCases = hc_notifiable_cases_from_records($medicalRecordDocs, $patientBarangayById);

        $cutoff14 = date('Y-m-d', strtotime('-14 days'));
        $cutoff7 = date('Y-m-d', strtotime('-7 days'));
        $casesLast14 = array_values(array_filter($notifiableCases, fn ($c) => $c['date'] >= $cutoff14 && $c['date'] !== ''));

        // Barangay + category risk tiers over the trailing 14 real days —
        // Watch at >=2 cases, Elevated at >=4, Critical at >=6 AND still
        // rising (more cases in the most recent 7 days than the 7 before
        // that). Thresholds are deliberately low given this clinic's real
        // patient volume.
        $barangayCategoryTallies = [];
        foreach ($casesLast14 as $c) {
            if ($c['barangay'] === '') {
                continue;
            }
            $key = $c['barangay'] . '|' . $c['category'];
            $barangayCategoryTallies[$key] ??= ['barangay' => $c['barangay'], 'category' => $c['category'], 'count14' => 0, 'countRecent7' => 0, 'countPrior7' => 0];
            $barangayCategoryTallies[$key]['count14']++;
            if ($c['date'] >= $cutoff7) {
                $barangayCategoryTallies[$key]['countRecent7']++;
            } else {
                $barangayCategoryTallies[$key]['countPrior7']++;
            }
        }

        $riskAlerts = [];
        foreach ($barangayCategoryTallies as $t) {
            $severity = null;
            if ($t['count14'] >= 6 && $t['countRecent7'] > $t['countPrior7']) {
                $severity = 'critical';
            } elseif ($t['count14'] >= 4) {
                $severity = 'elevated';
            } elseif ($t['count14'] >= 2) {
                $severity = 'watch';
            }
            if ($severity === null) {
                continue;
            }
            $riskAlerts[] = ['severity' => $severity, 'barangay' => $t['barangay'], 'category' => $t['category'], 'count14' => $t['count14']];
        }
        usort($riskAlerts, fn ($a, $b) => array_search($a['severity'], ['critical', 'elevated', 'watch']) <=> array_search($b['severity'], ['critical', 'elevated', 'watch']));
        $barangaysUnderWatch = count(array_unique(array_column($riskAlerts, 'barangay')));

        // Real statistical anomaly flag — alongside (not instead of) the
        // fixed-threshold severity tiers above. For every barangay+
        // category pair already risk-flagged, computes that SAME pair's
        // own 30-day historical daily mean + standard deviation (the 30
        // real days BEFORE the most recent 7, plain PHP array math, no
        // library), then flags 'anomaly' => true when the most recent
        // 7-day daily average sits more than ~2 standard deviations above
        // that pair's own baseline — a genuine statistical outlier check,
        // not just "the raw count crossed a fixed number".
        foreach ($riskAlerts as &$alert) {
            $pairCases = array_values(array_filter(
                $notifiableCases,
                fn ($c) => $c['barangay'] === $alert['barangay'] && $c['category'] === $alert['category']
            ));
            $pairDates = array_column($pairCases, 'date');

            $baselineDaily = [];
            for ($i = 37; $i >= 8; $i--) {
                $day = date('Y-m-d', strtotime("-$i days"));
                $baselineDaily[] = count(array_filter($pairDates, fn ($d) => $d === $day));
            }
            $baselineMean = array_sum($baselineDaily) / count($baselineDaily);
            $baselineVariance = array_sum(array_map(fn ($v) => ($v - $baselineMean) ** 2, $baselineDaily)) / count($baselineDaily);
            $baselineSD = sqrt($baselineVariance);

            $recentAvg = count(array_filter($pairDates, fn ($d) => $d >= $cutoff7)) / 7;
            $alert['anomaly'] = $baselineSD > 0
                ? $recentAvg > $baselineMean + (2 * $baselineSD)
                : $recentAvg > $baselineMean;

            // Real, computed "possible causes" (hc_disease_causes_narrative())
            // over this SAME barangay+category pair's own all-time cases —
            // not a fixed per-category lookup. See that function's own
            // header comment for exactly what it looks at.
            $alert['causes'] = hc_disease_causes_narrative($pairCases, $patientAgeById);
        }
        unset($alert);

        // Consultation-volume forecast — the real "consultations"
        // collection (actual visits), not the diagnosis-text mining above.
        $consultDaily30 = hc_last_n_days(array_column($consultations, 'dateTime'), 30);
        $consultFit = hc_forecast_linear_fit($consultDaily30['values']);
        $consultForecast7 = hc_forecast_project($consultFit, 30, 7);
        $consultForecastTotal = array_sum($consultForecast7);
        $consultPast7Total = array_sum(array_slice($consultDaily30['values'], -7));

        // Real statistical anomaly flag on consultation VOLUME itself —
        // same baseline-mean/standard-deviation method as the per-
        // barangay+category check above, applied to the real daily
        // consultation counts already computed just above (the first 23
        // of the last 30 real days as the baseline, the most recent 7 as
        // "recent").
        $consultBaselineDaily = array_slice($consultDaily30['values'], 0, 23);
        $consultBaselineMean = array_sum($consultBaselineDaily) / count($consultBaselineDaily);
        $consultBaselineVariance = array_sum(array_map(fn ($v) => ($v - $consultBaselineMean) ** 2, $consultBaselineDaily)) / count($consultBaselineDaily);
        $consultBaselineSD = sqrt($consultBaselineVariance);
        $consultRecentAvg = $consultPast7Total / 7;
        $consultVolumeAnomaly = $consultBaselineSD > 0
            ? $consultRecentAvg > $consultBaselineMean + (2 * $consultBaselineSD)
            : $consultRecentAvg > $consultBaselineMean;

        $consultDaily14 = hc_last_n_days(array_column($consultations, 'dateTime'), 14);
        $forecastTrend = [
            'labels' => array_merge($consultDaily14['labels'], array_map(fn ($i) => date('M j', strtotime('+' . ($i + 1) . ' days')), range(0, 6))),
            'actual' => array_merge($consultDaily14['values'], array_fill(0, 7, null)),
            'forecast' => array_merge(array_fill(0, 13, null), [end($consultDaily14['values'])], $consultForecast7),
        ];

        // The old daily-90-day trend chart that used to live here is now
        // "Potential Notifiable Disease Cases"' own card, with a real
        // date-range filter + weekly/monthly aggregation — see
        // hc_notifiable_disease_summary()/hc_notifiable_disease_trend_aggregated()
        // and api/get-disease-trends.php.

        $predictionCards = [
            ['label' => 'Consultations (Next 7 Days)', 'icon' => 'bi-graph-up-arrow', 'iconBg' => '#E8F0FE', 'iconColor' => '#1A73E8',
                'value' => $consultFit['hasSignal'] ? number_format($consultForecastTotal) : '—',
                'sub' => $consultFit['hasSignal'] ? ('vs ' . number_format($consultPast7Total) . ' in the past 7 days') : 'Not enough history yet',
                'trendUp' => $consultForecastTotal >= $consultPast7Total],
            ['label' => 'Notifiable-Disease Cases (Last 14 Days)', 'icon' => 'bi-virus', 'iconBg' => '#FCE4E4', 'iconColor' => '#D93025',
                'value' => (string) count($casesLast14), 'sub' => 'Across ' . $barangaysUnderWatch . ' barangay(s) under watch', 'trendUp' => null],
            ['label' => 'Barangays Under Watch', 'icon' => 'bi-geo-alt-fill', 'iconBg' => '#FDF3DC', 'iconColor' => '#B7791F',
                'value' => (string) $barangaysUnderWatch, 'sub' => 'Of ' . count(HC_COVERED_BARANGAYS) . ' covered barangays', 'trendUp' => null],
        ];

        $recommendations = [];
        foreach (array_slice($riskAlerts, 0, 6) as $a) {
            $recommendations[] = [
                'type' => $a['severity'] === 'critical' ? 'critical' : ($a['severity'] === 'elevated' ? 'warning' : 'insight'),
                'icon' => 'bi-clipboard2-pulse-fill',
                'title' => 'Rising ' . $a['category'] . ' cases — Barangay ' . $a['barangay'],
                'body' => $a['count14'] . ' reported case(s) in the last 14 days. Coordinate with barangay health workers for proactive surveillance and health advisories.',
            ];
        }

        $riskRows = array_map(function ($a) {
            $meta = hc_predictive_severity_meta($a['severity']);
            return $meta + ['label' => 'Barangay ' . $a['barangay'], 'desc' => $a['category'], 'value' => $a['count14'], 'anomaly' => $a['anomaly'], 'causes' => $a['causes']];
        }, $riskAlerts);

        return compact('notifiableCases', 'casesLast14', 'riskAlerts', 'barangaysUnderWatch', 'consultFit', 'consultForecastTotal', 'consultPast7Total', 'forecastTrend', 'predictionCards', 'recommendations', 'riskRows', 'consultVolumeAnomaly');
    }
}

if (!function_exists('hc_notifiable_disease_summary')) {
    /**
     * Per-category totals for $notifiableCases (hc_disease_demand_forecast()'s
     * own list — one category per real case; a case matching more than
     * one category's keywords is already counted once, under whichever
     * category's keyword it hit FIRST, not once per matching category —
     * see that function's own "break 2" comment) within
     * [$startDate, $endDate] inclusive (Y-m-d, null = no bound on that
     * side).
     *
     * Covers EVERY real category from hc_notifiable_disease_categories()
     * (14 total), zero-count ones included — same reasoning as
     * hc_order_frequency_breakdown()'s own "includes items with none":
     * the "Potential Notifiable Disease Cases" card's "View All" table
     * should honestly show the full real taxonomy, not just whichever
     * categories happened to have a hit in this window.
     *
     * @return array{categories: array<int, array{category: string, count: int, firstDate: ?string, lastDate: ?string}>, totalCases: int, categoryCount: int}
     */
    function hc_notifiable_disease_summary(array $notifiableCases, ?string $startDate, ?string $endDate): array
    {
        $filtered = array_filter($notifiableCases, function ($c) use ($startDate, $endDate) {
            if ($c['date'] === '') {
                return false;
            }
            if ($startDate !== null && $c['date'] < $startDate) {
                return false;
            }
            if ($endDate !== null && $c['date'] > $endDate) {
                return false;
            }

            return true;
        });

        $byCategory = [];
        foreach ($filtered as $c) {
            $byCategory[$c['category']][] = $c['date'];
        }

        $categories = [];
        foreach (array_keys(hc_notifiable_disease_categories()) as $category) {
            $dates = $byCategory[$category] ?? [];
            sort($dates);
            $categories[] = [
                'category' => $category,
                'count' => count($dates),
                'firstDate' => $dates !== [] ? $dates[0] : null,
                'lastDate' => $dates !== [] ? end($dates) : null,
            ];
        }
        usort($categories, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['category'], $b['category']));

        return [
            'categories' => $categories,
            'totalCases' => array_sum(array_column($categories, 'count')),
            'categoryCount' => count(array_filter($categories, fn ($c) => $c['count'] > 0)),
        ];
    }
}

if (!function_exists('hc_iso_week_range_label')) {
    /**
     * Real Monday–Sunday calendar range for the ISO-8601 week $monday
     * starts (Asia/Manila — config/constants.php's own default timezone
     * applies here same as everywhere else) — "Nov 2–8" within one
     * month, "Nov 30 – Dec 6" when the real week crosses a month (or
     * year) boundary. Shared by hc_notifiable_disease_trend_aggregated()'s
     * own historical bucket labels and hc_disease_outbreak_forecast_labels()'s
     * (disease_outbreak_forecast.php) future ones, so a forecasted
     * week's label is formatted identically to a real historical one.
     */
    function hc_iso_week_range_label(DateTime $monday): string
    {
        $sunday = (clone $monday)->modify('+6 days');

        return $monday->format('M') === $sunday->format('M')
            ? $monday->format('M j') . '–' . $sunday->format('j')
            : $monday->format('M j') . ' – ' . $sunday->format('M j');
    }
}

if (!function_exists('hc_notifiable_disease_trend_aggregated')) {
    /**
     * Daily, weekly, or monthly aggregated trend for the top $topN
     * categories by total case count within [$startDate, $endDate].
     * $granularity is 'day', 'week' (ISO-8601 week), or 'month'. Daily
     * was deliberately left out originally — too many real days have
     * zero cases, which clutters a daily line chart with mostly-flat
     * overlapping lines — but subadmin/predictive_analytics.php's
     * Disease Outbreak Monitoring & Forecasting card offers it as an
     * explicit user choice (the spec it was built from asks for it),
     * so it's supported here rather than as a second, drifting copy of
     * this same bucketing logic. Zero-case buckets stay in the
     * underlying data (so totals/averages downstream are still
     * correct) — only the chart's own point MARKERS are hidden for
     * them client-side (assets/js/notifiable-diseases.js), not the data
     * point itself.
     *
     * $barangayFilter: when given, cases are narrowed to that one real
     * barangay (patientBarangayById's own values, e.g. HC_COVERED_BARANGAYS
     * entries) before anything else below runs — every existing caller
     * omits this (null = no narrowing, unchanged behavior from before
     * this parameter existed).
     *
     * $forceCategories: when given, these exact category NAMES are shown
     * — unranked, regardless of real case count in this window (even 0)
     * — instead of the usual "top $topN by count" selection. Needed so
     * a caller that lets a user EXPLICITLY pick specific diseases (e.g.
     * subadmin/predictive_analytics.php's Disease Outbreak Monitoring
     * multi-select) always shows every one of them, including one with
     * zero real cases right now (a flat zero line, same "empty data,
     * not an error" honesty this app already applies everywhere else) —
     * without this, a 0-case disease would simply vanish from the
     * chart's own top-N ranking even though the user asked for it by
     * name, while every OTHER caller (which never pre-selects specific
     * diseases) keeps its existing top-N-by-count behavior unchanged.
     *
     * @return array{labels: array<int, string>, datasets: array<int, array{label: string, data: array<int, int>, color: string}>}
     */
    function hc_notifiable_disease_trend_aggregated(array $notifiableCases, ?string $startDate, ?string $endDate, string $granularity, int $topN = 5, ?string $barangayFilter = null, ?array $forceCategories = null, bool $fullRange = false): array
    {
        $filtered = array_values(array_filter($notifiableCases, function ($c) use ($startDate, $endDate, $barangayFilter) {
            if ($c['date'] === '') {
                return false;
            }
            if ($startDate !== null && $c['date'] < $startDate) {
                return false;
            }
            if ($endDate !== null && $c['date'] > $endDate) {
                return false;
            }
            if ($barangayFilter !== null && ($c['barangay'] ?? '') !== $barangayFilter) {
                return false;
            }

            return true;
        }));

        if ($filtered === [] && $forceCategories === null) {
            return ['labels' => [], 'datasets' => []];
        }

        if ($forceCategories !== null) {
            $topCategories = $forceCategories;
        } else {
            $totals = [];
            foreach ($filtered as $c) {
                $totals[$c['category']] = ($totals[$c['category']] ?? 0) + 1;
            }
            arsort($totals);
            $topCategories = array_slice(array_keys($totals), 0, $topN);
        }

        $bucketKey = function (string $date) use ($granularity) {
            return match ($granularity) {
                'day' => $date,
                'month' => substr($date, 0, 7),
                default => date('o-\WW', strtotime($date)),
            };
        };
        $bucketLabel = function (string $key) use ($granularity) {
            if ($granularity === 'day') {
                return date('M j', strtotime($key));
            }
            if ($granularity === 'month') {
                return date('M Y', strtotime($key . '-01'));
            }
            // Real Monday–Sunday calendar range (hc_iso_week_range_label())
            // rather than a single "Wk of <date>" start-date label.
            [$y, $w] = explode('-W', $key);
            $monday = new DateTime();
            $monday->setISODate((int) $y, (int) $w);

            return hc_iso_week_range_label($monday);
        };

        $dates = array_column($filtered, 'date');
        sort($dates);
        // $filtered can be genuinely empty here even though a result is
        // still required (a forced category — one explicitly selected
        // by the user — with zero real cases anywhere in this window):
        // there's no real data to derive a bucket range from, so fall
        // back to the window's own requested bounds instead of an
        // undefined index/false strtotime() crashing the bucket loop
        // below. $startDate/$endDate are always real, concrete dates
        // from every caller that can legitimately hit this path
        // (hc_disease_outbreak_monitoring() always supplies both).
        //
        // $fullRange=true (hc_disease_outbreak_monitoring()'s own fixed
        // 14-day display window) always anchors the bucket range to the
        // REQUESTED $startDate/$endDate instead of trimming to wherever
        // real cases happen to fall — the chart must always show the
        // same fixed number of real calendar days/weeks regardless of
        // which of them have zero cases. Every other caller (the
        // pre-existing "Potential Notifiable Disease Cases" card) keeps
        // its original data-trimmed range unchanged.
        if ($fullRange && $startDate !== null && $endDate !== null) {
            $minDate = $startDate;
            $maxDate = $endDate;
        } else {
            $minDate = $dates[0] ?? $startDate ?? date('Y-m-d');
            $maxDate = $dates[count($dates) - 1] ?? $endDate ?? $minDate;
        }

        $bucketKeys = [];
        $cursor = $minDate;
        while (strtotime($cursor) <= strtotime($maxDate)) {
            $key = $bucketKey($cursor);
            if (!in_array($key, $bucketKeys, true)) {
                $bucketKeys[] = $key;
            }
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
        }

        // name -> real registry doc id, from this same already-filtered
        // case list (every case already carries its own 'categoryId' —
        // see hc_notifiable_cases_from_records()) — so a dataset's
        // identity can be tracked by a stable id, not just its (possibly
        // renamed later) display name. '' when genuinely never matched
        // to a live registry doc (shouldn't happen on real data, but
        // never fatal either way).
        $categoryIdByName = [];
        foreach ($filtered as $c) {
            if (!isset($categoryIdByName[$c['category']])) {
                $categoryIdByName[$c['category']] = $c['categoryId'] ?? '';
            }
        }

        $colors = ['#D93025', '#E8710A', '#7C3AED', '#1A73E8', '#0E9CA8'];
        $datasets = [];
        $colorIdx = 0;
        foreach ($topCategories as $category) {
            $catDates = array_column(array_values(array_filter($filtered, fn ($c) => $c['category'] === $category)), 'date');
            $data = [];
            foreach ($bucketKeys as $key) {
                $data[] = count(array_filter($catDates, fn ($d) => $bucketKey($d) === $key));
            }
            $datasets[] = ['label' => $category, 'id' => $categoryIdByName[$category] ?? '', 'data' => $data, 'color' => $colors[$colorIdx % count($colors)]];
            $colorIdx++;
        }

        return [
            'labels' => array_map($bucketLabel, $bucketKeys),
            'datasets' => $datasets,
        ];
    }
}

if (!function_exists('hc_gis_seasonal_overview')) {
    /**
     * True calendar-seasonality view — NOT another rolling window like
     * every other date-range control in this app (see
     * includes/public/gis_data_firestore.php's hc_gis_date_range_spec()
     * header comment). Buckets every real notifiable-disease case by its
     * CALENDAR month (Jan-Dec, every available year merged into the same
     * 12 buckets) and by Philippine rainy season (Jun-Nov) vs dry season
     * (Dec-May), so a facility can see e.g. "Dengue cases consistently
     * peak in Aug-Sep" instead of only ever seeing a trailing N-day
     * count.
     *
     * @param array $notifiableCases hc_disease_demand_forecast()'s own
     *              all-time 'notifiableCases' return value (every real
     *              matched case, every year on record) — re-used rather
     *              than re-matched here, so this always agrees exactly
     *              with every other real disease count this app shows.
     * @return array{hasData: bool, monthlyLabels: array, monthlyTotals: array, topCategory: ?string, topCategoryMonthly: array, categoryMonthly: array, categoryOptions: array, seasonCompare: array}
     */
    function hc_gis_seasonal_overview(array $notifiableCases): array
    {
        $rainyMonths = [6, 7, 8, 9, 10, 11]; // Jun-Nov, the standard Philippine rainy-season split

        $monthTotals = array_fill(1, 12, 0);
        $categoryMonthTotals = [];
        $categoryTotals = [];
        $rainyCounts = [];
        $dryCounts = [];

        foreach ($notifiableCases as $c) {
            if ($c['date'] === '') {
                continue;
            }
            $ts = strtotime($c['date']);
            if ($ts === false) {
                continue;
            }
            $month = (int) date('n', $ts);
            $category = $c['category'];

            $monthTotals[$month]++;
            $categoryMonthTotals[$category] ??= array_fill(1, 12, 0);
            $categoryMonthTotals[$category][$month]++;
            $categoryTotals[$category] = ($categoryTotals[$category] ?? 0) + 1;

            if (in_array($month, $rainyMonths, true)) {
                $rainyCounts[$category] = ($rainyCounts[$category] ?? 0) + 1;
            } else {
                $dryCounts[$category] = ($dryCounts[$category] ?? 0) + 1;
            }
        }

        arsort($categoryTotals);
        $topCategory = array_key_first($categoryTotals);

        $monthlyLabels = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthlyLabels[] = date('M', mktime(0, 0, 0, $m, 1));
        }
        $topCategoryMonthly = $topCategory !== null ? array_values($categoryMonthTotals[$topCategory]) : array_fill(0, 12, 0);

        // Every real category's own 12-month breakdown (not just the top
        // one) — lets the chart's own "View" dropdown switch between
        // diseases client-side, with no extra request, instead of only
        // ever showing the single highest-volume category.
        $categoryMonthly = [];
        foreach ($categoryTotals as $category => $total) {
            $categoryMonthly[$category] = array_values($categoryMonthTotals[$category]);
        }
        $categoryOptions = array_keys($categoryTotals); // already arsort()-ed by real total case count, highest first

        // Rainy-vs-dry is a raw case-count comparison (not a per-day
        // rate) — both halves of the year are an equal 6 months long, so
        // a raw count is already an honest comparison. Every real
        // category with at least one case gets a row here — no top-5
        // cap. This list is driven by whatever is actually in the
        // disease registry and has real seasonal data, same as
        // $categoryOptions above (the chart's own dropdown) — it must
        // never show fewer categories than that dropdown offers.
        $seasonCompare = [];
        foreach ($categoryTotals as $category => $total) {
            $rainy = $rainyCounts[$category] ?? 0;
            $dry = $dryCounts[$category] ?? 0;
            $seasonCompare[] = [
                'category' => $category,
                'rainy' => $rainy,
                'dry' => $dry,
                'moreIn' => $rainy === $dry ? 'even' : ($rainy > $dry ? 'rainy' : 'dry'),
            ];
        }

        $geo = hc_gis_seasonal_distribution($notifiableCases);

        return [
            'hasData' => count($notifiableCases) > 0,
            'monthlyLabels' => $monthlyLabels,
            'monthlyTotals' => array_values($monthTotals),
            'topCategory' => $topCategory,
            'topCategoryMonthly' => $topCategoryMonthly,
            'categoryMonthly' => $categoryMonthly,
            'categoryOptions' => $categoryOptions,
            'seasonCompare' => $seasonCompare,
            'years' => $geo['years'],
            'categoryYears' => $geo['categoryYears'],
            'distribution' => $geo['distribution'],
            'smallCountThreshold' => HC_GIS_SMALL_COUNT_THRESHOLD,
        ];
    }
}

// Barangay counts from 1 up to this value are sent to the page as null
// (shown as "<3") in the month-by-barangay view — a single month in a
// single barangay is where one real case is most identifiable. Totals
// stay exact.
const HC_GIS_SMALL_COUNT_THRESHOLD = 2;

if (!function_exists('hc_gis_seasonal_distribution')) {
    /**
     * Where each Seasonal Patterns bar's cases were recorded — built from
     * the SAME $notifiableCases list hc_gis_seasonal_overview() counts
     * its bars from (same dates, same categories, same duplicate-episode
     * suppression upstream), so a bar's total and its barangay breakdown
     * can never disagree.
     *
     * distribution[category][yearKey][month] = {total, unmapped, barangays}
     *   yearKey  'all' (every year merged, like the chart's default view)
     *            or a 4-digit year
     *   month    1-12; months with no cases are omitted (= 0)
     *   total    every case that month (mapped + unmapped), exact
     *   unmapped cases whose patient barangay isn't one of the 11 mapped
     *            HC_COVERED_BARANGAYS (blank, misspelled, outside the
     *            coverage area) — counted, never dropped or re-assigned
     *   barangays name => count, only barangays with cases; counts from 1
     *            to HC_GIS_SMALL_COUNT_THRESHOLD are null (masked) — done
     *            HERE, server-side, so the exact small number never
     *            reaches the public page's source at all
     *   affected number of barangays with at least one case, exact
     *
     * @return array{years: int[], categoryYears: array<string, int[]>, distribution: array}
     */
    function hc_gis_seasonal_distribution(array $notifiableCases): array
    {
        $covered = array_flip(HC_COVERED_BARANGAYS);
        $raw = []; // [category][yearKey][month] => ['total' => n, 'unmapped' => n, 'barangays' => [name => n]]
        $years = [];
        $categoryYears = [];

        foreach ($notifiableCases as $c) {
            $ts = $c['date'] !== '' ? strtotime($c['date']) : false;
            if ($ts === false) {
                continue; // same rule as the seasonal bars themselves
            }
            $year = (int) date('Y', $ts);
            $month = (int) date('n', $ts);
            $category = $c['category'];
            $years[$year] = true;
            $categoryYears[$category][$year] = true;
            $barangay = $c['barangay'];
            foreach (['all', (string) $year] as $yearKey) {
                $cell = &$raw[$category][$yearKey][$month];
                $cell ??= ['total' => 0, 'unmapped' => 0, 'barangays' => []];
                $cell['total']++;
                if (isset($covered[$barangay])) {
                    $cell['barangays'][$barangay] = ($cell['barangays'][$barangay] ?? 0) + 1;
                } else {
                    $cell['unmapped']++;
                }
                unset($cell);
            }
        }

        $distribution = [];
        foreach ($raw as $category => $byYear) {
            foreach ($byYear as $yearKey => $byMonth) {
                foreach ($byMonth as $month => $cell) {
                    arsort($cell['barangays']);
                    $masked = [];
                    foreach ($cell['barangays'] as $name => $n) {
                        $masked[$name] = $n <= HC_GIS_SMALL_COUNT_THRESHOLD ? null : $n;
                    }
                    $distribution[$category][$yearKey][$month] = [
                        'total' => $cell['total'],
                        'unmapped' => $cell['unmapped'],
                        'affected' => count($cell['barangays']),
                        'barangays' => $masked,
                    ];
                }
            }
        }

        $yearList = array_keys($years);
        rsort($yearList);
        $categoryYearList = [];
        foreach ($categoryYears as $category => $ys) {
            $list = array_keys($ys);
            rsort($list);
            $categoryYearList[$category] = $list;
        }

        return ['years' => $yearList, 'categoryYears' => $categoryYearList, 'distribution' => $distribution];
    }
}

// =======================================================================
// 6.3.2 — Medicine & Vaccine Shortage Prediction
// =======================================================================

if (!function_exists('hc_predictive_order_dates_for_item')) {
    /**
     * Real order/prescription-event dates for $itemName across BOTH
     * pharmacy_orders (orderedDate) and medications (startDate) —
     * fuzzy-matched by name (see hc_item_names_match()'s own comment
     * for why an exact match would miss almost everything).
     */
    function hc_predictive_order_dates_for_item(string $itemName, array $pharmacyOrderDocs, array $medicationDocs): array
    {
        $dates = [];
        foreach ($pharmacyOrderDocs as $doc) {
            $name = $doc['fields']['itemName'] ?? '';
            if ($name !== '' && hc_item_names_match($itemName, $name)) {
                $dates[] = $doc['fields']['orderedDate'] ?? '';
            }
        }
        foreach ($medicationDocs as $doc) {
            $name = $doc['fields']['name'] ?? '';
            if ($name !== '' && hc_item_names_match($itemName, $name)) {
                $dates[] = $doc['fields']['startDate'] ?? '';
            }
        }

        return array_values(array_filter($dates, fn ($d) => $d !== ''));
    }
}

if (!function_exists('hc_order_frequency_breakdown')) {
    /**
     * Per-item order/prescription counts over a real date window, with
     * 'orders' (real pharmacy_orders docs — a doctor routed this
     * medicine/vaccine to Pharmacy during a consultation, 'orderedDate')
     * and 'prescriptions' (real medications docs — this item on a
     * patient's own medication record, 'startDate') kept as separate
     * real counts instead of only a blended total, since they come from
     * two different real collections with different meanings. 'dispensed'
     * is the subset of 'orders' whose status is actually 'dispensed'
     * (not just ordered) — real pharmacy_orders.status, not a units/
     * quantity figure (that field is only populated on a handful of real
     * docs, too sparse to report honestly as a quantity metric).
     * $days === null means all-time (no lower bound).
     *
     * @return array<int, array{name: string, itemType: string, orders: int, dispensed: int, prescriptions: int, total: int}>
     */
    function hc_order_frequency_breakdown(array $allInventoryItems, array $pharmacyOrderDocs, array $medicationDocs, ?int $days = 30): array
    {
        $cutoff = $days !== null ? date('Y-m-d', strtotime("-$days days")) : null;
        $rows = [];
        foreach ($allInventoryItems as $item) {
            $orders = 0;
            $dispensed = 0;
            foreach ($pharmacyOrderDocs as $doc) {
                $f = $doc['fields'];
                $name = $f['itemName'] ?? '';
                $date = $f['orderedDate'] ?? '';
                if ($name === '' || $date === '' || !hc_item_names_match($item['name'], $name)) {
                    continue;
                }
                if ($cutoff !== null && $date < $cutoff) {
                    continue;
                }
                $orders++;
                if (($f['status'] ?? '') === 'dispensed') {
                    $dispensed++;
                }
            }
            $prescriptions = 0;
            foreach ($medicationDocs as $doc) {
                $name = $doc['fields']['name'] ?? '';
                $date = $doc['fields']['startDate'] ?? '';
                if ($name === '' || $date === '' || !hc_item_names_match($item['name'], $name)) {
                    continue;
                }
                if ($cutoff !== null && $date < $cutoff) {
                    continue;
                }
                $prescriptions++;
            }
            $rows[] = [
                'name' => $item['name'],
                'itemType' => $item['itemType'],
                'orders' => $orders,
                'dispensed' => $dispensed,
                'prescriptions' => $prescriptions,
                'total' => $orders + $prescriptions,
            ];
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total'] ?: strcasecmp($a['name'], $b['name']));

        return $rows;
    }
}

if (!function_exists('hc_stock_history_actual')) {
    /**
     * Real end-of-day stock for ONE item (by its own doc id) over the
     * $historyDays days before today — the solid "Historical stock" line
     * of the "Projected Stock Decline" chart.
     *
     * This app keeps no daily stock snapshots, so each day is rebuilt
     * BACKWARD from today's real usable currentStock by undoing every
     * real, dated stock movement recorded after that day:
     *   + receipts    medicine_batches with source !== 'initial'
     *                 (restock, stock request, Adjust Stock increase),
     *                 originalQuantity on receivedDate
     *   - dispenses   pharmacy_orders 'dispensed' with a real
     *                 dispensedQuantity, matched by dispensedInventoryId
     *                 (exact id), on dispensedDate
     *   - removals    Adjust Stock decreases — only recorded in
     *                 audit_logs ('Removed N ... from "Name" (now X).'),
     *                 so necessarily matched by name
     *   - expiries    a batch stops counting as usable stock the day
     *                 AFTER its expiryDate (hc_inventory_expiry_status():
     *                 expired = expiry < today); its remaining quantity
     *                 at that point is still its current 'quantity'
     *                 (FEFO never draws from an expired batch), or
     *                 'archivedQuantity' once archived
     *
     * Nothing is ever invented: a day gets null (drawn as a gap) when it
     * falls before this item's tracking began (its earliest batch's
     * receivedDate — there's no record of stock before that), before a
     * movement that can't be attributed to this exact item (a by-name
     * removal while another inventory doc shares the same name), or when
     * the rebuilt figure comes out negative (records that don't
     * reconcile — shown as a gap rather than clamped to a fake 0).
     *
     * @return array{dates: string[], values: array<int, ?int>, available: bool, received: int, dispensed: int, removed: int, expired: int, startStock: ?int}
     */
    function hc_stock_history_actual(array $item, array $pharmacyOrderDocs, int $historyDays, bool $sharedName = false): array
    {
        global $firestore;

        // Whole-collection reads are cached per request by the REST
        // client, and indexed here once — the pages' default-item
        // picker calls hc_stock_projection_detail() for every item.
        static $batchesByMedicine = null;
        static $removalsByName = null;
        if ($batchesByMedicine === null) {
            $batchesByMedicine = [];
            foreach ($firestore->listDocuments('medicine_batches') as $doc) {
                $batchesByMedicine[(string) ($doc['fields']['medicineId'] ?? '')][] = $doc['fields'];
            }
            $removalsByName = [];
            foreach ($firestore->listDocumentsWhere('audit_logs', 'module', 'Medicine & Vaccine Inventory') as $doc) {
                $details = (string) ($doc['fields']['details'] ?? '');
                if (preg_match('/^Removed (\d+) .*? from "(.*)" \(now -?\d+\)\.$/s', $details, $m)) {
                    $removalsByName[$m[2]][] = [
                        'date' => substr((string) ($doc['fields']['timestamp'] ?? ''), 0, 10),
                        'qty' => (int) $m[1],
                    ];
                }
            }
        }

        $today = date('Y-m-d');
        $windowStart = date('Y-m-d', strtotime("-$historyDays days")); // first historical day
        $dates = [];
        for ($k = $historyDays; $k >= 1; $k--) {
            $dates[] = date('Y-m-d', strtotime("-$k days"));
        }

        // Net real stock change per day, for days AFTER the window's
        // first day up to and including today — exactly what has to be
        // undone to walk back from today's stock.
        $deltaByDay = [];
        $blockedBefore = null; // undo can't go past an unattributable movement on this day
        $received = $dispensed = $removed = $expired = 0;
        $addDelta = function (string $day, int $delta) use (&$deltaByDay, $windowStart, $today): bool {
            if ($day === '' || $day <= $windowStart || $day > $today) {
                return false;
            }
            $deltaByDay[$day] = ($deltaByDay[$day] ?? 0) + $delta;

            return true;
        };

        $trackingStart = null;
        foreach ($batchesByMedicine[$item['id']] ?? [] as $b) {
            $receivedDay = substr((string) ($b['receivedDate'] ?? ($b['createdAt'] ?? '')), 0, 10);
            if ($receivedDay !== '' && ($trackingStart === null || $receivedDay < $trackingStart)) {
                $trackingStart = $receivedDay;
            }
            if (($b['source'] ?? 'initial') !== 'initial' && $addDelta($receivedDay, (int) ($b['originalQuantity'] ?? 0))) {
                $received += (int) ($b['originalQuantity'] ?? 0);
            }
            $expiryRaw = (string) ($b['expiryDate'] ?? '');
            if ($expiryRaw !== '' && strtotime($expiryRaw) !== false) {
                $expiredOn = date('Y-m-d', strtotime($expiryRaw . ' +1 day'));
                $lostQty = ($b['archived'] ?? false) ? (int) ($b['archivedQuantity'] ?? 0) : (int) ($b['quantity'] ?? 0);
                if ($lostQty > 0 && $receivedDay !== '' && $receivedDay < $expiredOn && $addDelta($expiredOn, -$lostQty)) {
                    $expired += $lostQty;
                }
            }
        }

        foreach ($pharmacyOrderDocs as $doc) {
            $f = $doc['fields'];
            if (($f['status'] ?? '') !== 'dispensed') {
                continue;
            }
            $qty = $f['dispensedQuantity'] ?? null;
            if (!is_int($qty) && !(is_string($qty) && ctype_digit($qty))) {
                continue;
            }
            $inventoryId = (string) ($f['dispensedInventoryId'] ?? '');
            if ($inventoryId !== $item['id']) {
                // Older dispenses predate dispensedInventoryId — only
                // safe to attribute by name when no other doc shares it.
                if ($inventoryId !== '' || $sharedName || !hc_item_names_match($item['name'], (string) ($f['itemName'] ?? ''))) {
                    continue;
                }
            }
            if ($addDelta(substr((string) ($f['dispensedDate'] ?? ''), 0, 10), -(int) $qty)) {
                $dispensed += (int) $qty;
            }
        }

        foreach ($removalsByName[$item['name']] ?? [] as $r) {
            if ($sharedName) {
                if ($r['date'] > $windowStart && $r['date'] <= $today && ($blockedBefore === null || $r['date'] > $blockedBefore)) {
                    $blockedBefore = $r['date'];
                }
                continue;
            }
            if ($addDelta($r['date'], -$r['qty'])) {
                $removed += $r['qty'];
            }
        }

        // Walk back: stock at the end of day d = today's stock minus
        // every real change recorded after d.
        $values = [];
        $running = (int) $item['currentStock'];
        $cursor = $today;
        for ($i = count($dates) - 1; $i >= 0; $i--) {
            $running -= $deltaByDay[$cursor] ?? 0; // undo the day after $dates[$i]
            $day = $dates[$i];
            $known = $trackingStart !== null && $day >= $trackingStart
                && ($blockedBefore === null || $day >= $blockedBefore)
                && $running >= 0;
            $values[$i] = $known ? $running : null;
            $cursor = $day;
        }
        ksort($values);

        return [
            'dates' => $dates,
            'values' => array_values($values),
            'available' => count(array_filter($values, fn ($v) => $v !== null)) > 0,
            'received' => $received,
            'dispensed' => $dispensed,
            'removed' => $removed,
            'expired' => $expired,
            'startStock' => $values[0] ?? null,
        ];
    }
}

if (!function_exists('hc_stock_projection_detail')) {
    /**
     * Full real detail for ONE real inventory item (resolved by its own
     * doc id, not name — see $sharedName below) — the data behind the
     * "Projected Stock Decline" card's summary indicators, chart, and
     * recommendation.
     *
     * Average daily consumption comes ONLY from real dispensed-quantity
     * data: pharmacy_orders docs for this item whose status is
     * 'dispensed' AND whose 'dispensedQuantity' field is a real number —
     * NEVER from order/prescription event counts (hc_order_frequency_breakdown()
     * is a frequency signal, not a units-consumed one; conflating the
     * two is exactly what this function is built to avoid). 'dispensedQuantity'
     * is the field both real dispensing endpoints
     * (api/dispense-pharmacy-order.php, api/dispense-without-prescription.php)
     * actually write on a 'dispensed' doc — a bare 'quantity' field is
     * never written by either one, so reading that instead (as this
     * function used to) meant every real dispense ever made through the
     * app silently never counted here. Most pharmacy_orders docs today
     * still have no recorded dispensed quantity at all though (this
     * facility's pharmacy workflow has very little real history yet),
     * so most items will still honestly come back with
     * insufficientData = true rather than a fabricated rate — the chart
     * still renders (a flat line at the item's real current stock) but
     * is clearly marked as not a real forecast.
     *
     * pharmacy_orders has no itemId field, only itemName — so dispensed-
     * quantity matching is still necessarily name-based (hc_item_names_match()).
     * When two or more real inventory docs share the exact same name
     * (a real, confirmed case in this system — e.g. two separate
     * "Metronidazole 500 mg Tablet" batches with different stock
     * counts), their real order history can't be told apart by name
     * alone, so $sharedName (passed in by the caller, which can see the
     * whole real inventory) marks the detail as combined across every
     * same-named item rather than silently attributing one batch's
     * entire order history to a specific one.
     *
     * @param array{id: string, name: string, itemType: string, currentStock: int, minLevel: int, maxLevel: int, unit: string} $item
     */
    function hc_stock_projection_detail(array $item, array $pharmacyOrderDocs, int $forecastDays, bool $sharedName = false): array
    {
        $qtySum = 0;
        $qtyDocs = 0;
        $earliestDate = null;
        $latestDate = null;
        foreach ($pharmacyOrderDocs as $doc) {
            $f = $doc['fields'];
            $name = $f['itemName'] ?? '';
            if ($name === '' || !hc_item_names_match($item['name'], $name)) {
                continue;
            }
            if (($f['status'] ?? '') !== 'dispensed') {
                continue;
            }
            $qty = $f['dispensedQuantity'] ?? null;
            if (!is_int($qty) && !(is_string($qty) && ctype_digit($qty))) {
                continue; // not a real, usable number on this doc
            }
            $date = ($f['dispensedDate'] ?? '') !== '' ? $f['dispensedDate'] : ($f['orderedDate'] ?? '');
            if ($date === '') {
                continue;
            }
            $qtySum += (int) $qty;
            $qtyDocs++;
            if ($earliestDate === null || $date < $earliestDate) {
                $earliestDate = $date;
            }
            if ($latestDate === null || $date > $latestDate) {
                $latestDate = $date;
            }
        }

        $insufficientData = $qtyDocs === 0;
        $avgDailyConsumption = null;
        if (!$insufficientData) {
            $spanDays = $earliestDate === $latestDate ? 1 : ((int) ((strtotime($latestDate) - strtotime($earliestDate)) / 86400) + 1);
            $avgDailyConsumption = round($qtySum / max(1, $spanDays), 2);
        }

        $currentStock = $item['currentStock'];
        $minLevel = $item['minLevel'];

        $estimatedDaysRemaining = ($avgDailyConsumption !== null && $avgDailyConsumption > 0)
            ? (int) floor($currentStock / $avgDailyConsumption)
            : null;

        // Out-of-stock and low-stock are real facts derivable from
        // currentStock vs minLevel alone — they don't need consumption
        // data, so they're checked BEFORE insufficientData. Only
        // "critical" (an estimated days-remaining) genuinely needs real
        // consumption data; "insufficient_data" is the honest fallback
        // only once stock already looks fine by its own threshold but
        // there's no way to confirm it'll stay that way.
        if ($currentStock <= 0) {
            $stockStatus = 'out_of_stock';
        } elseif ($estimatedDaysRemaining !== null && $estimatedDaysRemaining <= 7) {
            $stockStatus = 'critical';
        } elseif ($currentStock <= $minLevel) {
            $stockStatus = 'low';
        } elseif ($insufficientData) {
            $stockStatus = 'insufficient_data';
        } else {
            $stockStatus = 'healthy';
        }

        // One shared x-axis: $historyDays real past days, today, then the
        // forecast period. 'actual' fills the past + today (today is the
        // real currentStock), 'projected' starts at today so the two
        // lines meet there; each is null wherever it doesn't apply.
        $historyDays = 7;
        $history = hc_stock_history_actual($item, $pharmacyOrderDocs, $historyDays, $sharedName);
        $labels = [];
        $dates = [];
        $actual = [];
        $projected = [];
        foreach ($history['dates'] as $idx => $day) {
            $dates[] = $day;
            $labels[] = date('M j', strtotime($day));
            $actual[] = $history['values'][$idx];
            $projected[] = null;
        }
        $todayIndex = count($labels);
        for ($i = 0; $i <= $forecastDays; $i++) {
            $dates[] = date('Y-m-d', strtotime("+$i days"));
            $labels[] = date('M j', strtotime("+$i days"));
            $actual[] = $i === 0 ? $currentStock : null;
            $decline = $avgDailyConsumption !== null ? $avgDailyConsumption * $i : 0;
            $projected[] = max(0, round($currentStock - $decline, 1));
        }

        // Same deterministic template text assets/js/stock-projection.js's
        // renderRecommendation() used to build client-side, now built
        // here instead and rephrased by hc_ai_recommendation_text() (falls
        // back to this exact template unchanged if AI is unavailable) —
        // see includes/shared/ai_recommendations.php.
        $templateBody = match ($stockStatus) {
            'out_of_stock' => $item['name'] . ' is currently out of stock. Reorder immediately to avoid disruption.',
            'critical' => $item['name'] . ' is projected to run out in about ' . $estimatedDaysRemaining . ' day(s) at its current usage pace. Reordering soon is recommended.',
            'low' => 'Current stock of ' . $item['name'] . ' (' . $currentStock . ' ' . $item['unit'] . ') is at or below its reorder level (' . $minLevel . ' ' . $item['unit'] . '). Consider placing a reorder.',
            'insufficient_data' => 'There isn\'t enough real dispensing data yet to estimate how fast ' . $item['name'] . ' is being used. Monitor its stock manually until more usage is recorded.',
            default => $item['name'] . ' currently has sufficient stock. No action needed right now.',
        };
        // Real last-7-days movement, so the recommendation reflects what
        // actually happened, not only the forward projection. Omitted
        // entirely when there's no reconstructable history.
        $historyFacts = null;
        if ($history['available']) {
            $historyFacts = [
                'days' => $historyDays,
                'stockAtStartOfPeriod' => $history['startStock'],
                'unitsDispensed' => $history['dispensed'],
                'unitsReceived' => $history['received'],
                'unitsRemovedByAdjustment' => $history['removed'],
                'unitsLostToExpiry' => $history['expired'],
            ];
            require_once __DIR__ . '/../firestore/medicines.php'; // hc_qty_unit()
            $moved = [];
            foreach (['dispensed' => 'dispensed', 'received' => 'received', 'removed' => 'removed by adjustment', 'expired' => 'expired'] as $key => $verb) {
                if ($history[$key] > 0) {
                    $moved[] = hc_qty_unit($history[$key], $item['unit']) . ' ' . $verb;
                }
            }
            $templateBody .= $moved !== []
                ? ' Over the past ' . $historyDays . ' days: ' . implode(', ', $moved) . '.'
                : ' Stock has not moved in the past ' . $historyDays . ' days.';
        }
        require_once __DIR__ . '/ai_recommendations.php';
        $recommendationText = hc_ai_recommendation_text('stock_projection', [
            'item' => $item['name'],
            'itemType' => $item['itemType'],
            'stockStatus' => $stockStatus,
            'currentStock' => $currentStock,
            'minLevel' => $minLevel,
            'unit' => $item['unit'],
            'estimatedDaysRemaining' => $estimatedDaysRemaining,
            'avgDailyConsumption' => $avgDailyConsumption,
            'projectedStockAtEndOfForecast' => end($projected),
            'forecastDays' => $forecastDays,
            'last7Days' => $historyFacts,
        ], $templateBody);

        return [
            'id' => $item['id'],
            'name' => $item['name'],
            'itemType' => $item['itemType'],
            'unit' => $item['unit'],
            'currentStock' => $currentStock,
            'minLevel' => $minLevel,
            'maxLevel' => $item['maxLevel'],
            'avgDailyConsumption' => $avgDailyConsumption,
            'insufficientData' => $insufficientData,
            'sharedName' => $sharedName,
            'estimatedDaysRemaining' => $estimatedDaysRemaining,
            'stockStatus' => $stockStatus,
            'forecastDays' => $forecastDays,
            'labels' => $labels,
            'dates' => $dates,
            'actual' => $actual,
            'projected' => $projected,
            'todayIndex' => $todayIndex,
            'historyDays' => $historyDays,
            'historyAvailable' => $history['available'],
            'recommendationText' => $recommendationText,
        ];
    }
}

if (!function_exists('hc_medicine_vaccine_shortage')) {
    /**
     * @param array $allInventoryItems hc_get_inventory_items() rows for BOTH types, each tagged with 'itemType' — always system-wide (see this file's header comment).
     * @param array $pharmacyOrderDocs Raw pharmacy_orders docs, already scoped by the caller (system-wide or one facility's own).
     * @param array $medicationDocs Raw medications docs, same scoping as $pharmacyOrderDocs.
     */
    function hc_medicine_vaccine_shortage(array $allInventoryItems, array $pharmacyOrderDocs, array $medicationDocs): array
    {
        $items = [];
        foreach ($allInventoryItems as $item) {
            $orderDates = hc_predictive_order_dates_for_item($item['name'], $pharmacyOrderDocs, $medicationDocs);
            $daily30 = hc_last_n_days($orderDates, 30);
            $ordersLast30 = array_sum($daily30['values']);
            $ratePerDay = $ordersLast30 / 30; // orders/prescriptions per day — a real frequency proxy, not true units consumed

            $daysUntilStockout = $ratePerDay > 0 ? (int) floor($item['currentStock'] / $ratePerDay) : null;
            $alreadyOut = $item['currentStock'] <= 0;
            // A real, CURRENT fact — already at or under this item's own
            // configured reorder trigger (the same 'minLevel' field the
            // Medicine & Vaccine Inventory page's own "Low Stock" badge
            // is computed from, see api/adjust-medicine-stock.php's own
            // comment) — independent of order/prescription pace. Without
            // this, an item with real low stock but little/no recent
            // order history (ratePerDay === 0, so daysUntilStockout is
            // null) was invisible here even though it's genuinely at
            // risk right now.
            $belowReorderLevel = !$alreadyOut && $item['currentStock'] <= $item['minLevel'];

            $severity = null;
            if ($alreadyOut) {
                $severity = 'critical';
            } elseif ($daysUntilStockout !== null && $daysUntilStockout <= 7) {
                $severity = 'critical';
            } elseif ($belowReorderLevel) {
                $severity = 'warning';
            } elseif ($daysUntilStockout !== null && $daysUntilStockout <= 30) {
                $severity = 'warning';
            }

            $items[] = $item + [
                'ordersLast30' => $ordersLast30,
                'ratePerDay' => $ratePerDay,
                'daysUntilStockout' => $daysUntilStockout,
                'alreadyOut' => $alreadyOut,
                'belowReorderLevel' => $belowReorderLevel,
                'severity' => $severity,
                'suggestedReorderQty' => match (true) {
                    $alreadyOut => max(1, $item['reorderLevel'] * 2),
                    // Below its own real reorder trigger — the thin
                    // rate-based 30-day projection alone can badly
                    // undersell the real need when order history is
                    // sparse (e.g. Ibuprofen: real pace projects needing
                    // only ~2 more units over 30 days, even though it's
                    // already 10 under its own reorder level) — take
                    // whichever of the two real signals suggests more.
                    $belowReorderLevel => max(
                        $ratePerDay > 0 ? max(0, (int) ceil(($ratePerDay * 30) - $item['currentStock'])) : 0,
                        max(1, $item['reorderLevel'] - $item['currentStock'])
                    ),
                    $ratePerDay > 0 => max(0, (int) ceil(($ratePerDay * 30) - $item['currentStock'])),
                    default => 0,
                },
            ];
        }
        usort($items, function ($a, $b) {
            $aUrgency = $a['alreadyOut'] ? -1 : ($a['daysUntilStockout'] ?? PHP_INT_MAX);
            $bUrgency = $b['alreadyOut'] ? -1 : ($b['daysUntilStockout'] ?? PHP_INT_MAX);

            return $aUrgency <=> $bUrgency;
        });

        $atRisk = array_values(array_filter($items, fn ($i) => $i['severity'] !== null));
        $medicinesAtRisk = count(array_filter($atRisk, fn ($i) => $i['itemType'] === 'medicine' && !$i['alreadyOut']));
        $vaccinesAtRisk = count(array_filter($atRisk, fn ($i) => $i['itemType'] === 'vaccine' && !$i['alreadyOut']));
        $alreadyOutCount = count(array_filter($items, fn ($i) => $i['alreadyOut']));

        // The per-item stock-decline chart ("Projected Stock Decline"
        // card) used to live here, built from $items' own ratePerDay
        // (an order/prescription EVENT-COUNT rate) — moved out to its
        // own hc_stock_projection_detail(), which uses real dispensed
        // QUANTITY data instead (see that function's own comment on
        // why event counts and units consumed are not the same thing).
        // The old "All At-Risk Items" multi-line chart that used to live
        // here too (built from $stillStocked, a since-removed variable)
        // was removed outright — once an item could be flagged at-risk
        // purely for being below its own reorder level (no real order
        // rate required), that chart mostly drew flat, uninformative
        // lines rather than real declines; the single-item "Projected
        // Stock Decline" card is honest about that case per-item instead.

        // Order/prescription frequency — EVERY real medicine/vaccine
        // currently in the system's own inventory (not just whichever
        // few happen to have the most order history), with orders
        // (pharmacy_orders) and prescriptions (medications) kept as
        // separate real counts — see hc_order_frequency_breakdown()'s
        // own comment. Default window matches $items' own 'ordersLast30'
        // (same 30-day cutoff), so this is the same real numbers that
        // function already computed, just also split by source collection.
        // Rendered as the "Order/Prescription Frequency" card's top-5
        // list + "View All Items" modal (assets/js/order-frequency.js),
        // not a chart — api/get-order-frequency.php calls this same
        // helper again for that card's own date-range filter.
        $orderFrequencyBreakdown = hc_order_frequency_breakdown($allInventoryItems, $pharmacyOrderDocs, $medicationDocs, 30);

        $predictionCards = [
            ['label' => 'Medicines Projected to Stock Out (≤30 Days)', 'icon' => 'bi-capsule', 'iconBg' => '#FDECDD', 'iconColor' => '#E8710A',
                'value' => (string) $medicinesAtRisk, 'sub' => 'Based on recent order pace', 'trendUp' => null],
            ['label' => 'Vaccines Projected to Stock Out (≤30 Days)', 'icon' => 'bi-droplet-half', 'iconBg' => '#E3F6FB', 'iconColor' => '#12A6C6',
                'value' => (string) $vaccinesAtRisk, 'sub' => 'Based on recent order pace', 'trendUp' => null],
            ['label' => 'Already Out of Stock', 'icon' => 'bi-exclamation-octagon-fill', 'iconBg' => '#FCE4E4', 'iconColor' => '#D93025',
                'value' => (string) $alreadyOutCount, 'sub' => 'Needs immediate reorder', 'trendUp' => null],
        ];

        $recommendations = [];
        foreach (array_slice($atRisk, 0, 6) as $item) {
            // "Already below its reorder level" (a real, CURRENT fact)
            // takes priority over a distant rate-based projection — an
            // item can have real but thin order history that projects a
            // technically-true but misleading far-off date (e.g.
            // "~1,350 days") while it's already under its own real
            // reorder trigger right now.
            if ($item['alreadyOut']) {
                $when = 'is already out of stock';
            } elseif ($item['belowReorderLevel']) {
                $when = 'is already below its reorder level (' . number_format($item['currentStock']) . ' / ' . number_format($item['minLevel']) . ' ' . $item['unit'] . ')';
            } elseif ($item['daysUntilStockout'] !== null) {
                $when = 'is projected to run out around ' . date('M j, Y', strtotime("+{$item['daysUntilStockout']} days"));
            } else {
                $when = 'needs attention';
            }
            $recommendations[] = [
                'type' => $item['severity'],
                'icon' => $item['itemType'] === 'vaccine' ? 'bi-droplet-half' : 'bi-capsule',
                'title' => 'Reorder ' . $item['name'],
                'body' => ucfirst($item['name']) . ' ' . $when . ' at the current order pace (~' . round($item['ratePerDay'] * 7, 1) . '/week). Current stock: ' . number_format($item['currentStock']) . '. Suggested reorder: ~' . hc_reorder_quantity_label($item['suggestedReorderQty'], $item['unit'], $item['piecesPerBox'] ?? 0) . '.',
            ];
        }

        $riskRows = array_map(function ($i) {
            $meta = hc_predictive_severity_meta($i['severity']);
            if ($i['alreadyOut']) {
                $desc = 'Out of stock now';
            } elseif ($i['belowReorderLevel']) {
                $desc = 'Below reorder level (' . number_format($i['currentStock']) . ' / ' . number_format($i['minLevel']) . ' ' . $i['unit'] . ')';
            } elseif ($i['daysUntilStockout'] !== null) {
                $desc = $i['daysUntilStockout'] . ' day(s) to projected stockout';
            } else {
                $desc = 'Needs attention';
            }

            // The standalone number badge next to $desc: real days-left
            // when that's what $desc is actually about, otherwise the
            // real unit shortfall (minLevel - currentStock) — never the
            // OTHER signal's number when it isn't the one $desc
            // describes (e.g. Ibuprofen's real-but-misleading ~1,350
            // days shouldn't show next to a "Below reorder level" desc).
            $value = match (true) {
                $i['alreadyOut'] => 0,
                $i['belowReorderLevel'] => max(0, $i['minLevel'] - $i['currentStock']),
                default => $i['daysUntilStockout'] ?? 0,
            };

            return $meta + ['label' => $i['name'], 'desc' => $desc, 'value' => $value];
        }, $atRisk);

        return compact('items', 'atRisk', 'medicinesAtRisk', 'vaccinesAtRisk', 'alreadyOutCount', 'orderFrequencyBreakdown', 'predictionCards', 'recommendations', 'riskRows');
    }
}

// =======================================================================
// 6.3.3 — Inventory Replenishment Schedule
// =======================================================================

if (!function_exists('hc_predictive_has_pending_request')) {
    /** Does any pending/approved stock_requests doc already cover $itemName? */
    function hc_predictive_has_pending_request(string $itemName, array $stockRequests): bool
    {
        foreach ($stockRequests as $req) {
            if (!in_array($req['status'], ['pending', 'approved'], true)) {
                continue;
            }
            foreach ($req['items'] as $line) {
                if (hc_item_names_match($itemName, (string) ($line['name'] ?? ''))) {
                    return true;
                }
            }
        }

        return false;
    }
}

if (!function_exists('hc_inventory_replenishment')) {
    /**
     * @param array $shortageItems The 'items' array from hc_medicine_vaccine_shortage() — always the same system-wide inventory regardless of caller.
     * @param array $stockRequests hc_get_all_stock_requests()-shaped rows — the ONE genuinely facility-scopeable input here (real 'facility' field), already filtered by the caller.
     */
    function hc_inventory_replenishment(array $shortageItems, array $stockRequests): array
    {
        // "Needs reorder" = whatever hc_medicine_vaccine_shortage() already
        // flagged at-risk (its own 'severity' !== null) — already out,
        // ≤30 real days to projected stockout, OR already below its own
        // real reorder level with no order/prescription history to
        // project a date from (see that function's own 'belowReorderLevel'
        // comment). Was alreadyOut-or-daysUntilStockout-only before,
        // which silently missed that third real case.
        $needingReorder = array_values(array_filter($shortageItems, fn ($i) => $i['severity'] !== null));
        $earliestStockout = null;
        foreach ($needingReorder as $i) {
            if ($i['alreadyOut'] || $i['daysUntilStockout'] === null) {
                continue; // no real order-rate history to project an exact date from
            }
            $date = date('Y-m-d', strtotime("+{$i['daysUntilStockout']} days"));
            if ($earliestStockout === null || $date < $earliestStockout) {
                $earliestStockout = $date;
            }
        }
        $pendingRequestsCount = count(array_filter($stockRequests, fn ($r) => $r['status'] === 'pending'));

        $rankedItems = array_slice($needingReorder, 0, 8);
        $rankedMax = $rankedItems === [] ? 1 : (max(array_column($rankedItems, 'currentStock')) ?: 1);

        $gapAlerts = [];
        foreach ($needingReorder as $i) {
            $daysLeft = $i['alreadyOut'] ? 0 : $i['daysUntilStockout'];
            // A real alreadyOut/≤30-day item with no projectable date
            // (belowReorderLevel only) is already a current problem —
            // never skipped by the ≤14-day window, which only exists to
            // exclude items with a real, further-out projected date.
            if ($daysLeft !== null && $daysLeft > 14) {
                continue;
            }
            if (!hc_predictive_has_pending_request($i['name'], $stockRequests)) {
                $gapAlerts[] = $i;
            }
        }

        // Real weekly stock_request volume by status, last 8 real weeks
        // present in the data (not a fixed calendar window).
        $weekBuckets = [];
        foreach ($stockRequests as $r) {
            if ($r['requestedAtRaw'] === '') {
                continue;
            }
            $weekLabel = date('M j', strtotime('monday this week', strtotime($r['requestedAtRaw'])));
            $weekBuckets[$weekLabel] ??= ['pending' => 0, 'approved' => 0, 'released' => 0, 'rejected' => 0, 'sortKey' => date('Y-m-d', strtotime('monday this week', strtotime($r['requestedAtRaw'])))];
            $weekBuckets[$weekLabel][$r['status']] = ($weekBuckets[$weekLabel][$r['status']] ?? 0) + 1;
        }
        uasort($weekBuckets, fn ($a, $b) => strcmp($a['sortKey'], $b['sortKey']));
        $weekBuckets = array_slice($weekBuckets, -8, null, true);
        $requestVolume = [
            'labels' => array_keys($weekBuckets),
            'datasets' => [
                ['label' => 'Pending', 'data' => array_column($weekBuckets, 'pending'), 'color' => '#E8710A'],
                ['label' => 'Approved', 'data' => array_column($weekBuckets, 'approved'), 'color' => '#1E8E3E'],
                ['label' => 'Released', 'data' => array_column($weekBuckets, 'released'), 'color' => '#8B5CF6'],
                ['label' => 'Rejected', 'data' => array_column($weekBuckets, 'rejected'), 'color' => '#D93025'],
            ],
        ];

        $predictionCards = [
            ['label' => 'Items Needing Reorder This Month', 'icon' => 'bi-box-seam-fill', 'iconBg' => '#FDECDD', 'iconColor' => '#E8710A',
                'value' => (string) count($needingReorder), 'sub' => 'Medicines + vaccines combined', 'trendUp' => null],
            ['label' => 'Next Projected Stockout Date', 'icon' => 'bi-calendar-event-fill', 'iconBg' => '#FCE4E4', 'iconColor' => '#D93025',
                'value' => $earliestStockout !== null ? date('M j, Y', strtotime($earliestStockout)) : '—',
                'sub' => $earliestStockout !== null ? 'Earliest across all items' : 'Nothing imminent', 'trendUp' => null],
            ['label' => 'Pending Requests Awaiting Approval', 'icon' => 'bi-hourglass-split', 'iconBg' => '#F1E8FD', 'iconColor' => '#8B5CF6',
                'value' => (string) $pendingRequestsCount, 'sub' => 'Real stock requests', 'trendUp' => null],
        ];

        $recommendations = [];
        foreach (array_slice($gapAlerts, 0, 6) as $item) {
            if ($item['alreadyOut']) {
                $target = 'as soon as possible';
            } elseif ($item['daysUntilStockout'] !== null) {
                $target = 'by ' . date('M j, Y', strtotime("+{$item['daysUntilStockout']} days"));
            } else {
                $target = 'soon — it is already below its reorder level';
            }
            $recommendations[] = [
                'type' => 'critical',
                'icon' => 'bi-clipboard2-x-fill',
                'title' => 'No replenishment in the pipeline — ' . $item['name'],
                'body' => 'Projected to run low ' . $target . ' with no pending or approved stock request currently covering it. Submit a request for ~' . hc_reorder_quantity_label($item['suggestedReorderQty'], $item['unit'], $item['piecesPerBox'] ?? 0) . '.',
            ];
        }

        $riskRows = array_map(function ($i) {
            $meta = hc_predictive_severity_meta('critical');

            return $meta + ['label' => $i['name'], 'desc' => 'No pending/approved reorder on file', 'value' => $i['alreadyOut'] ? 0 : ($i['daysUntilStockout'] ?? 0)];
        }, $gapAlerts);

        return compact('needingReorder', 'earliestStockout', 'pendingRequestsCount', 'rankedItems', 'rankedMax', 'gapAlerts', 'requestVolume', 'predictionCards', 'recommendations', 'riskRows');
    }
}

// =======================================================================
// 6.3.4 — Patient Consultation Trends by Barangay
// =======================================================================

if (!function_exists('hc_barangay_consultation_trends')) {
    /**
     * @param array $consultations hc_get_all_consultations()-shaped rows, already scoped by the caller.
     * @param array $patientBarangayById patientId => real barangay string.
     */
    function hc_barangay_consultation_trends(array $consultations, array $patientBarangayById): array
    {
        $barangayDates = array_fill_keys(HC_COVERED_BARANGAYS, []);
        foreach ($consultations as $c) {
            $bgy = $patientBarangayById[$c['patientId']] ?? '';
            if (isset($barangayDates[$bgy])) {
                $barangayDates[$bgy][] = $c['dateTime'];
            }
        }

        $barangays = [];
        foreach ($barangayDates as $barangay => $dates) {
            $daily30 = hc_last_n_days($dates, 30);
            $total30 = array_sum($daily30['values']);
            $firstHalf = array_sum(array_slice($daily30['values'], 0, 15));
            $secondHalf = array_sum(array_slice($daily30['values'], 15));
            $arrow = $secondHalf > $firstHalf ? 'up' : ($secondHalf < $firstHalf ? 'down' : 'flat');

            $fit = hc_forecast_linear_fit($daily30['values']);
            $forecast7 = hc_forecast_project($fit, 30, 7);
            $forecastTotal = array_sum($forecast7);
            $past7Total = array_sum(array_slice($daily30['values'], -7));
            $growthPct = ($fit['hasSignal'] && $past7Total > 0) ? round((($forecastTotal - $past7Total) / $past7Total) * 100) : null;

            $barangays[] = ['barangay' => $barangay, 'total30' => $total30, 'arrow' => $arrow, 'hasSignal' => $fit['hasSignal'], 'forecastTotal' => $forecastTotal, 'past7Total' => $past7Total, 'growthPct' => $growthPct];
        }
        usort($barangays, fn ($a, $b) => $b['total30'] <=> $a['total30']);
        $max = $barangays === [] ? 1 : (max(array_column($barangays, 'total30')) ?: 1);

        $rising = array_values(array_filter($barangays, fn ($b) => $b['growthPct'] !== null && $b['growthPct'] >= 20));
        usort($rising, fn ($a, $b) => $b['growthPct'] <=> $a['growthPct']);
        $fastestGrowing = $rising[0] ?? null;

        // Combined actual-vs-forecast across all 11 covered barangays.
        $allDates = array_merge(...array_values($barangayDates));
        $daily30 = hc_last_n_days($allDates, 30);
        $fit = hc_forecast_linear_fit($daily30['values']);
        $forecast7 = hc_forecast_project($fit, 30, 7);
        $forecastTotal = array_sum($forecast7);
        $daily14 = hc_last_n_days($allDates, 14);
        $forecastTrend = [
            'labels' => array_merge($daily14['labels'], array_map(fn ($i) => date('M j', strtotime('+' . ($i + 1) . ' days')), range(0, 6))),
            'actual' => array_merge($daily14['values'], array_fill(0, 7, null)),
            'forecast' => array_merge(array_fill(0, 13, null), [end($daily14['values'])], $forecast7),
        ];

        $predictionCards = [
            ['label' => 'Fastest-Growing Barangay', 'icon' => 'bi-graph-up-arrow', 'iconBg' => '#E4F7EA', 'iconColor' => '#1E8E3E',
                'value' => $fastestGrowing !== null ? $fastestGrowing['barangay'] : '—',
                'sub' => $fastestGrowing !== null ? ('+' . $fastestGrowing['growthPct'] . '% projected') : 'Not enough history yet', 'trendUp' => true],
            ['label' => 'Total Consultations (Next 7 Days)', 'icon' => 'bi-people-fill', 'iconBg' => '#E8F0FE', 'iconColor' => '#1A73E8',
                'value' => $fit['hasSignal'] ? number_format($forecastTotal) : '—', 'sub' => 'All 11 covered barangays combined', 'trendUp' => null],
        ];

        $recommendations = [];
        foreach (array_slice($rising, 0, 6) as $b) {
            $recommendations[] = [
                'type' => 'insight',
                'icon' => 'bi-graph-up-arrow',
                'title' => 'Rising consultation demand — Barangay ' . $b['barangay'],
                'body' => 'Consultations are trending up ~' . $b['growthPct'] . '% (from ' . $b['past7Total'] . ' in the past week to a projected ' . $b['forecastTotal'] . ' next week). Consider additional outreach or scheduling capacity for this barangay.',
            ];
        }

        $riskRows = array_map(function ($b) {
            $meta = hc_predictive_severity_meta('watch');
            return $meta + ['label' => 'Barangay ' . $b['barangay'], 'desc' => 'Rising consultation demand', 'value' => $b['growthPct'] . '%'];
        }, $rising);

        return compact('barangays', 'max', 'rising', 'fastestGrowing', 'forecastTrend', 'predictionCards', 'recommendations', 'riskRows');
    }
}
