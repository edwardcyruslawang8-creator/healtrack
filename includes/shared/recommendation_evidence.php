<?php
/**
 * =====================================================================
 * Recommendation Evidence (includes/shared/recommendation_evidence.php)
 * ---------------------------------------------------------------------
 * "Where did this recommendation come from?" — backs the View Evidence
 * modal on the Predictive & Prescriptive recommendation cards
 * (admin/facility_analytics.php, subadmin/predictive_analytics.php) via
 * api/get-recommendation-evidence.php.
 *
 * For ONE stored risk_alerts doc it rebuilds, from the SAME facility
 * inputs (hc_risk_load_facility_inputs()) and the SAME rules that raised
 * the alert (disease-cluster 14-day tiers, the 30-day consultation trend
 * projection, the 7-day service-demand windows):
 *   - sources:  which HEALTrack module each input comes from
 *               (consultations, medical records, lab / X-ray requests,
 *               the patient's registered barangay)
 *   - calc:     the inputs, the rule that fired, a recomputed-vs-stored
 *               check, and today's reading
 *   - records:  the individual source records (date, record reference,
 *               what was recorded, and where to find it in HEALTrack:
 *               Patient Management › <patient name> › tab)
 *   - diseases: which diseases / complaints make up the numbers
 *
 * Everything is rebuilt AS OF the evaluation the recommendation's numbers
 * come from (hc_reco_basis()): an alert counting down to resolution keeps
 * the recommendation of its last at-risk evaluation, so showing today's
 * data alone would not explain it. Today's reading is shown next to it.
 *
 * Staff-only (admin/subadmin): the records' "where to find it" path names
 * the patient so staff can look the record up and check it.
 * =====================================================================
 */

require_once __DIR__ . '/risk_alerts.php';        // hc_risk_load_facility_inputs(), hc_risk_config(), hc_risk_shift_date()

require_once __DIR__ . '/forecast_helpers.php';   // hc_forecast_linear_fit(), hc_forecast_project()

const HC_RECO_EVIDENCE_TYPES = ['disease_cluster', 'consultation_forecast', 'consultation_demand', 'lab_request_demand', 'xray_request_demand'];
const HC_RECO_EVIDENCE_MAX_RECORDS = 60;

if (!function_exists('hc_reco_short_ref')) {
    function hc_reco_short_ref(string $id): string
    {
        return $id === '' ? '—' : strtoupper(substr($id, 0, 8));
    }
}

if (!function_exists('hc_reco_fmt_date')) {
    function hc_reco_fmt_date(string $ymd, bool $year = false): string
    {
        return date($year ? 'M j, Y' : 'M j', strtotime($ymd));
    }
}

if (!function_exists('hc_reco_top_counts')) {
    /** label => count, highest first, case-insensitive grouping, blanks as "(not recorded)". */
    function hc_reco_top_counts(array $labels, int $limit = 8): array
    {
        $counts = [];
        $display = [];
        foreach ($labels as $l) {
            $l = trim((string) $l);
            $key = $l === '' ? '' : mb_strtolower($l);
            $display[$key] ??= $l === '' ? '(not recorded)' : $l;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, $limit, true) as $key => $n) {
            $out[] = ['label' => $display[$key], 'count' => $n];
        }

        return $out;
    }
}

if (!function_exists('hc_reco_basis')) {
    /**
     * The evaluation the recommendation's numbers come from: the latest
     * one that still found the risk ("detected" or "Risk persists").
     * Later "within normal thresholds" evaluations keep the alert open
     * while it counts down to resolution, without changing what the
     * recommendation says.
     *
     * @return array{date: string, value: float|null}
     */
    function hc_reco_basis(array $alert): array
    {
        $date = (string) ($alert['detectedDate'] ?? '');
        $value = $alert['currentValue'] ?? null;
        foreach ($alert['events'] ?? [] as $e) {
            $kind = (string) ($e['kind'] ?? '');
            $confirmed = $kind === 'detected' || ($kind === 'evaluated' && ($e['note'] ?? '') === 'Risk persists');
            if ($confirmed && (string) ($e['date'] ?? '') >= $date) {
                $date = (string) $e['date'];
                $value = $e['value'] ?? null;
            }
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = (string) ($alert['lastEvaluationDate'] ?? date('Y-m-d'));
        }

        return ['date' => $date, 'value' => $value === null ? null : (float) $value];
    }
}

if (!function_exists('hc_reco_days')) {
    /** Daily counts for the $n days ending on $end (inclusive), oldest first. */
    function hc_reco_days(array $rawDates, int $n, string $end): array
    {
        $counts = array_fill(0, $n, 0);
        $labels = [];
        $index = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $d = hc_risk_shift_date($end, -$i);
            $labels[] = hc_reco_fmt_date($d);
            $index[$d] = $n - 1 - $i;
        }
        foreach ($rawDates as $raw) {
            $day = substr((string) $raw, 0, 10);
            if (isset($index[$day])) {
                $counts[$index[$day]]++;
            }
        }

        return ['labels' => $labels, 'values' => $counts];
    }
}

if (!function_exists('hc_reco_locator')) {
    /**
     * "Where can this record be found in HEALTrack?" — the screen path to
     * each source record, by the patient's name: Patient Management ›
     * <patient> › History (or Laboratory & X-ray), plus the record's own
     * reference so staff can look it up and check it.
     *
     * @return array{consultation: callable, record: callable, lab: callable, xray: callable}
     */
    function hc_reco_locator(array $in): array
    {
        $types = hc_consultation_type_meta();
        $names = array_column(hc_get_all_patients_summary(), 'name', 'id');
        $path = function (string $patientId, string $tab = '') use ($names): string {
            $name = trim((string) ($names[$patientId] ?? ''));

            return 'Patient Management › ' . ($name !== '' ? $name : 'Patient (no name saved)') . ($tab !== '' ? ' › ' . $tab : '');
        };

        // Medical records (diagnoses) are saved with their consultation:
        // same patient, same day. Index consultations to point to it.
        $byPatientDay = [];
        foreach ($in['consultations'] as $c) {
            $k = $c['patientId'] . '|' . substr((string) $c['dateTime'], 0, 10);
            // Prefer a completed visit — those are the ones listed in History.
            if (!isset($byPatientDay[$k]) || ($c['status'] === 'completed' && $byPatientDay[$k]['status'] !== 'completed')) {
                $byPatientDay[$k] = $c;
            }
        }

        $consultation = function (array $c) use ($types, $path): array {
            $day = substr((string) $c['dateTime'], 0, 10);
            $code = $c['consultationCode'] !== '' ? $c['consultationCode'] : hc_reco_short_ref($c['id']);
            $typeLabel = $types[$c['consultationType']]['label'] ?? $c['consultationType'];
            if ($c['status'] === 'completed' && in_array($c['consultationType'], ['walk_in', 'follow_up'], true)) {
                return ['path' => $path($c['patientId'], 'History'), 'note' => $code . ' · ' . $typeLabel . ' · ' . hc_reco_fmt_date($day, true)];
            }

            return [
                'path' => $path($c['patientId']),
                'note' => $code . ' · ' . $typeLabel . ' · ' . ucfirst((string) $c['status'])
                    . ($c['status'] !== 'completed' ? ' (not in History yet — History only shows finished visits)' : ' (not in History — History only shows walk-in and follow-up visits)'),
            ];
        };

        return [
            'consultation' => $consultation,
            'record' => function (string $patientId, string $day) use ($byPatientDay, $consultation, $path): array {
                $c = $byPatientDay[$patientId . '|' . $day] ?? null;

                return $c !== null ? $consultation($c) : [
                    'path' => $path($patientId, 'Overview'),
                    'note' => 'Check-up record of ' . hc_reco_fmt_date($day, true),
                ];
            },
            'lab' => fn (array $d) => [
                'path' => $path((string) ($d['fields']['patientId'] ?? ''), 'Laboratory & X-ray'),
                'note' => (string) ($d['fields']['testName'] ?? 'Laboratory request'),
            ],
            'xray' => fn (array $d) => [
                'path' => $path((string) ($d['fields']['patientId'] ?? ''), 'Laboratory & X-ray'),
                'note' => (string) ($d['fields']['examName'] ?? 'X-ray request'),
            ],
        ];
    }
}

if (!function_exists('hc_reco_sources')) {
    /** The "Where this data comes from" panel: which module holds each input. */
    function hc_reco_sources(string $riskType, string $facility, string $barangay, bool $linkable): array
    {
        $reports = fn (string $page, string $label) => $linkable ? ['label' => $label, 'href' => BASE_URL . '/subadmin/' . $page] : null;
        $patients = [
            'icon' => 'bi-geo-alt-fill',
            'label' => 'Barangay',
            'text' => 'The barangay comes from each patient\'s home address saved in Patient Management. These patients all live in ' . $barangay . '.',
            'link' => $reports('patient_management.php', 'Open Patient Management'),
        ];

        $main = match ($riskType) {
            'disease_cluster' => [
                ['icon' => 'bi-file-earmark-medical', 'label' => 'Doctors\' diagnoses', 'text' => 'Taken from the diagnosis the doctor wrote at each check-up at ' . $facility . '. If no diagnosis was written, the patient\'s main complaint is used instead.',
                    'link' => $reports('medical_history_reports.php', 'Open Medical History Reports')],
                ['icon' => 'bi-journal-medical', 'label' => 'How the disease is recognized', 'text' => 'The diagnosis is matched to a disease using the list in the Disease Registry. That list also decides whether a case is confirmed, probable, suspected, or based on symptoms only.', 'link' => null],
            ],
            'lab_request_demand', 'xray_request_demand' => [
                ['icon' => 'bi-droplet-fill', 'label' => $riskType === 'lab_request_demand' ? 'Lab test requests' : 'X-ray requests',
                    'text' => 'Every ' . ($riskType === 'lab_request_demand' ? 'lab test' : 'X-ray') . ' requested at ' . $facility . ', counted on the day it was requested. Each one is in the patient\'s profile under Laboratory & X-ray.',
                    'link' => $reports('lab_xray_reports.php', 'Open Lab & X-ray Reports')],
            ],
            default => [
                ['icon' => 'bi-clipboard2-pulse', 'label' => 'Consultations', 'text' => 'Every consultation recorded at ' . $facility . ', whether finished or not, counted on the day of the visit. Each one is in the patient\'s profile; finished walk-in and follow-up visits are under the History tab.',
                    'link' => $reports('consultation_reports.php', 'Open Consultation Reports')],
            ],
        };

        return array_merge($main, [$patients]);
    }
}

if (!function_exists('hc_reco_check')) {
    /** Recomputed-vs-stored comparison for the calc panel. */
    function hc_reco_check(?float $live, ?float $stored, string $unit): array
    {
        $fmt = fn ($v) => $v === null ? '—' : (rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') . $unit);

        return [
            'live' => $fmt($live),
            'stored' => $fmt($stored),
            'match' => $stored === null ? null : ($live !== null && abs($live - $stored) < 0.5),
        ];
    }
}

if (!function_exists('hc_reco_evidence')) {
    /**
     * @param array $alert risk_alerts doc fields
     * @return array evidence payload, or ['error' => string]
     */
    function hc_reco_evidence(array $alert, bool $linkable = false): array
    {
        $riskType = (string) ($alert['riskType'] ?? '');
        if (!in_array($riskType, HC_RECO_EVIDENCE_TYPES, true)) {
            return ['error' => 'Evidence is available for barangay-based recommendations only.'];
        }
        $facility = (string) ($alert['facility'] ?? '');
        $barangay = (string) ($alert['barangayName'] ?? '');
        if ($facility === '' || $barangay === '') {
            return ['error' => 'This recommendation has no facility or barangay on record.'];
        }

        $in = hc_risk_load_facility_inputs($facility);
        $basis = hc_reco_basis($alert);
        $today = (new DateTime('now', hc_risk_tz()))->format('Y-m-d');
        $normals = (int) ($alert['consecutiveNormal'] ?? 0);
        $required = (int) ($alert['requiredNormalEvaluations'] ?? 0);

        $status = ($alert['status'] ?? '') === 'RESOLVED'
            ? 'Closed on ' . hc_risk_format_ts($alert['resolvedAt'] ?? null) . ' — the numbers went back to normal.'
            : ($normals > 0
                ? 'Still open, but the numbers have been normal on ' . $normals . ' of the ' . $required . ' daily checks needed. It closes by itself after ' . $required . ' normal checks.'
                : 'Still open — the numbers were still high at the last daily check.');
        // Plain-language name of the alert type for the summary chips.
        $typeLabels = [
            'disease_cluster' => 'Disease outbreak watch',
            'consultation_forecast' => 'Expected rise in consultations',
            'consultation_demand' => 'Sudden rise in consultations',
            'lab_request_demand' => 'Sudden rise in lab requests',
            'xray_request_demand' => 'Sudden rise in X-ray requests',
        ];

        $base = [
            'alert' => [
                'title' => (string) ($alert['recommendation']['title'] ?? ($alert['label'] ?? '')),
                'body' => (string) ($alert['recommendation']['body'] ?? ''),
                // The rule's own statement for the basis evaluation, rebuilt
                // here (not read back from the doc), next to the AI phrasing.
                'ruleStatement' => hc_reco_rule_statement($alert, $in, $basis),
                'riskTypeLabel' => $typeLabels[$riskType] ?? (string) (hc_risk_types()[$riskType]['label'] ?? $riskType),
                'riskType' => $riskType,
                'barangay' => $barangay,
                'subject' => (string) ($alert['subject'] ?? ''),
                'severity' => (string) ($alert['severity'] ?? ''),
                'basis' => (string) ($alert['basis'] ?? ''),
                'monitoringPeriod' => (string) ($alert['monitoringPeriod'] ?? ''),
                'detected' => hc_risk_format_ts($alert['detectedAt'] ?? null),
                'lastEvaluated' => hc_risk_format_ts($alert['lastEvaluatedAt'] ?? null),
                'basisDate' => hc_reco_fmt_date($basis['date'], true),
                'status' => $status,
            ],
            'generatedAt' => hc_risk_format_ts(hc_risk_now()),
            'sources' => hc_reco_sources($riskType, $facility, $barangay, $linkable),
            'linkable' => $linkable,
        ];
        $loc = hc_reco_locator($in);

        return $base + match ($riskType) {
            'disease_cluster' => hc_reco_evidence_disease($alert, $in, $barangay, $basis, $today, $loc),
            'consultation_forecast' => hc_reco_evidence_forecast($in, $barangay, $basis, $today, $loc),
            default => hc_reco_evidence_demand($in, $barangay, $riskType, $basis, $today, $loc),
        };
    }
}

if (!function_exists('hc_reco_rule_statement')) {
    /**
     * The deterministic recommendation text the alert's own observe
     * function produces for the basis evaluation — what the AI was asked
     * to phrase. '' when that observation cannot be reproduced exactly
     * (records changed since), rather than showing a different number.
     */
    function hc_reco_rule_statement(array $alert, array $in, array $basis): string
    {
        $type = (string) $alert['riskType'];
        $b = (string) $alert['barangayName'];
        if ($type === 'disease_cluster') {
            $pt1 = hc_disease_demand_forecast($in['recordDocs'], $in['consultations'], $in['barangayById'], $in['ageById']);
            $w = hc_reco_disease_window($pt1['notifiableCases'], (string) $alert['subject'], $b, $basis['date']);
            $obs = $w['count14'] < 2 ? [] : hc_risk_observe_disease(['riskAlerts' => [[
                'barangay' => $b, 'category' => (string) $alert['subject'], 'severity' => $w['tier'], 'count14' => $w['count14'],
            ]]], $basis['date']);
        } elseif ($type === 'consultation_forecast') {
            [$by] = hc_risk_dates_by_barangay($in['consultations'], fn ($c) => $c['dateTime'], fn ($c) => $c['patientId'], $in['barangayById']);
            $r = hc_reco_forecast_row($by[$b] ?? [], $basis['date']);
            $obs = hc_risk_observe_consultation_forecast(['barangays' => [[
                'barangay' => $b, 'hasSignal' => $r['fit']['hasSignal'], 'growthPct' => $r['growthPct'], 'forecastTotal' => $r['forecastTotal'], 'past7Total' => $r['past7Total'],
            ]]]);
        } else {
            [$rows, $dateOf, $patientOf] = match ($type) {
                'lab_request_demand' => [$in['labDocs'], fn ($d) => $d['fields']['orderedDate'] ?? '', fn ($d) => $d['fields']['patientId'] ?? ''],
                'xray_request_demand' => [$in['xrayDocs'], fn ($d) => $d['fields']['orderedDate'] ?? '', fn ($d) => $d['fields']['patientId'] ?? ''],
                default => [$in['consultations'], fn ($c) => $c['dateTime'], fn ($c) => $c['patientId']],
            };
            [$by, $earliest] = hc_risk_dates_by_barangay($rows, $dateOf, $patientOf, $in['barangayById']);
            $obs = hc_risk_observe_service_demand($type, $by, $earliest, $basis['date']);
        }
        foreach ($obs as $o) {
            if ($o['barangayName'] === $b && !empty($o['recommendation']['body'])
                && $basis['value'] !== null && abs((float) $o['value'] - $basis['value']) < 0.5) {
                return (string) $o['recommendation']['body'];
            }
        }

        return '';
    }
}

/* ------------------------------------------------------------------ */
/* Disease cluster: "Rising <disease> cases — Barangay X"             */
/* ------------------------------------------------------------------ */

if (!function_exists('hc_reco_disease_window')) {
    /**
     * hc_disease_demand_forecast()'s 14-day tiers, for the window ending
     * on $asOf (its own cutoffs: date >= asOf-14 and date >= asOf-7).
     */
    function hc_reco_disease_window(array $cases, string $category, string $barangay, string $asOf): array
    {
        $cutoff14 = hc_risk_shift_date($asOf, -14);
        $cutoff7 = hc_risk_shift_date($asOf, -7);
        $byBarangay = [];
        $unmapped = 0;
        $focus = [];
        $focusAll = [];
        foreach ($cases as $c) {
            if ($c['date'] === '' || $c['date'] < $cutoff14 || $c['date'] > $asOf) {
                continue;
            }
            if ($c['barangay'] === $barangay) {
                $focusAll[] = $c['category'];
            }
            if (strcasecmp($c['category'], $category) !== 0) {
                continue;
            }
            if ($c['barangay'] === '') {
                $unmapped++;
                continue;
            }
            $byBarangay[$c['barangay']] = ($byBarangay[$c['barangay']] ?? 0) + 1;
            if ($c['barangay'] === $barangay) {
                $focus[] = $c;
            }
        }
        usort($focus, fn ($a, $b) => strcmp($b['date'], $a['date']));
        $count14 = count($focus);
        $recent7 = count(array_filter($focus, fn ($c) => $c['date'] >= $cutoff7));
        $prior7 = $count14 - $recent7;

        return [
            'cutoff14' => $cutoff14, 'byBarangay' => $byBarangay, 'unmapped' => $unmapped,
            'focus' => $focus, 'focusAll' => $focusAll,
            'count14' => $count14, 'recent7' => $recent7, 'prior7' => $prior7,
            'tier' => match (true) {
                $count14 >= 6 && $recent7 > $prior7 => 'Critical',
                $count14 >= 4 => 'Elevated',
                $count14 >= 2 => 'Watch',
                default => 'Below every tier',
            },
        ];
    }
}

if (!function_exists('hc_reco_evidence_disease')) {
    function hc_reco_evidence_disease(array $alert, array $in, string $barangay, array $basis, string $today, array $loc): array
    {
        $category = (string) ($alert['subject'] ?? '');
        $pt1 = hc_disease_demand_forecast($in['recordDocs'], $in['consultations'], $in['barangayById'], $in['ageById']);
        $w = hc_reco_disease_window($pt1['notifiableCases'], $category, $barangay, $basis['date']);
        $now = hc_reco_disease_window($pt1['notifiableCases'], $category, $barangay, $today);

        $classLabels = ['confirmed' => 'Confirmed', 'probable' => 'Probable', 'suspected' => 'Suspected', 'symptom_only' => 'Symptoms only'];
        $window = hc_reco_fmt_date($w['cutoff14']) . ' – ' . hc_reco_fmt_date($basis['date'], true);
        $level = fn (string $tier) => $tier === 'Below every tier' ? 'Normal (no alert)' : $tier;

        return [
            'calc' => [
                'window' => $window . ' (14 days)',
                'rows' => [
                    ['Cases in these 14 days', $w['count14']],
                    ['Cases in the latest week', $w['recent7']],
                    ['Cases in the week before', $w['prior7']],
                    ['Alert level', $level($w['tier'])],
                ],
                'rule' => '2 or more cases in 14 days = Watch. 4 or more = Elevated. 6 or more and still going up = Critical. If the same patient comes back for the same illness within 14 days, it counts as one case.',
                'check' => hc_reco_check((float) $w['count14'], $basis['value'], ' case(s)'),
                'today' => [
                    'label' => 'Today (' . hc_reco_fmt_date($today) . ')',
                    'value' => $now['count14'] . ' case(s) in the last 14 days — ' . $level($now['tier']),
                ],
            ],
            'series' => [
                'title' => 'Daily ' . $category . ' cases — Barangay ' . $barangay,
                'labels' => hc_reco_days([], 15, $basis['date'])['labels'],
                'actual' => hc_reco_days(array_column($w['focus'], 'date'), 15, $basis['date'])['values'],
                'forecast' => null,
            ],
            'diseases' => [
                'title' => 'All reportable diseases in Barangay ' . $barangay . ' (same 14 days)',
                'rows' => hc_reco_top_counts($w['focusAll'], 10),
            ],
            'records' => [
                'title' => $category . ' cases counted — Barangay ' . $barangay . ', ' . $window,
                'columns' => ['Date', 'Record no.', 'What the doctor wrote', 'Case type'],
                'rows' => array_map(fn ($c) => [
                    'date' => $c['date'],
                    'ref' => hc_reco_short_ref($c['recordId'] ?? ''),
                    'detail' => $c['matchedText'] ?? '',
                    'tag' => $classLabels[$c['caseClassification']] ?? '',
                    'where' => $loc['record']($c['patientId'], $c['date']),
                ], array_slice($w['focus'], 0, HC_RECO_EVIDENCE_MAX_RECORDS)),
                'total' => $w['count14'],
            ],
        ];
    }
}

/* ------------------------------------------------------------------ */
/* Consultation forecast: "Projected rise in consultations — Bgy X"   */
/* ------------------------------------------------------------------ */

if (!function_exists('hc_reco_forecast_row')) {
    /** hc_barangay_consultation_trends()'s per-barangay projection, for the 30 days ending on $asOf. */
    function hc_reco_forecast_row(array $dates, string $asOf): array
    {
        $daily30 = hc_reco_days($dates, 30, $asOf);
        $fit = hc_forecast_linear_fit($daily30['values']);
        $forecast7 = hc_forecast_project($fit, 30, 7);
        $forecastTotal = array_sum($forecast7);
        $past7Total = array_sum(array_slice($daily30['values'], -7));
        $growthPct = ($fit['hasSignal'] && $past7Total > 0) ? round((($forecastTotal - $past7Total) / $past7Total) * 100) : null;

        return [
            'daily30' => $daily30, 'fit' => $fit, 'forecast7' => $forecast7,
            'forecastTotal' => $forecastTotal, 'past7Total' => $past7Total, 'growthPct' => $growthPct,
            'total30' => array_sum($daily30['values']),
        ];
    }
}

if (!function_exists('hc_reco_evidence_forecast')) {
    function hc_reco_evidence_forecast(array $in, string $barangay, array $basis, string $today, array $loc): array
    {
        $asOf = $basis['date'];
        $datesBy = array_fill_keys(HC_COVERED_BARANGAYS, []);
        $focus = [];
        foreach ($in['consultations'] as $c) {
            $bgy = $in['barangayById'][$c['patientId']] ?? '';
            if (isset($datesBy[$bgy])) {
                $datesBy[$bgy][] = $c['dateTime'];
            }
            if ($bgy === $barangay) {
                $focus[] = $c;
            }
        }

        $b = hc_reco_forecast_row($datesBy[$barangay] ?? [], $asOf);
        $t = hc_reco_forecast_row($datesBy[$barangay] ?? [], $today);
        $threshold = (float) hc_risk_config()['forecast']['watch_min_growth_pct'];

        $start30 = hc_risk_shift_date($asOf, -29);
        $start7 = hc_risk_shift_date($asOf, -6);
        $day = fn ($c) => substr((string) $c['dateTime'], 0, 10);
        $last30 = array_filter($focus, fn ($c) => $day($c) >= $start30 && $day($c) <= $asOf);
        $recent = array_values(array_filter($focus, fn ($c) => $day($c) >= $start7 && $day($c) <= $asOf));
        usort($recent, fn ($x, $y) => strcmp((string) $y['dateTime'], (string) $x['dateTime']));

        $labels = array_merge($b['daily30']['labels'], array_map(fn ($i) => hc_reco_fmt_date(hc_risk_shift_date($asOf, $i)), range(1, 7)));
        $pct = fn ($v) => $v === null ? '—' : (($v >= 0 ? '+' : '') . $v . '%');

        return [
            'calc' => [
                'window' => hc_reco_fmt_date($start30) . ' – ' . hc_reco_fmt_date($asOf, true) . ', then a guess for the next 7 days',
                'rows' => [
                    ['Consultations in the last 30 days', $b['total30']],
                    ['Consultations in the last 7 days', $b['past7Total']],
                    ['Expected in the next 7 days', $b['fit']['hasSignal'] ? 'about ' . $b['forecastTotal'] : 'Not enough data to tell'],
                    ['Expected change', $pct($b['growthPct'])],
                    ['Alert when the rise is', '+' . rtrim(rtrim(number_format($threshold, 1), '0'), '.') . '% or more'],
                ],
                'rule' => 'The system looks at how many consultations came from this barangay each day for the last 30 days, follows that trend 7 days ahead, and compares it with the last 7 days. This is only a prediction — it has not happened yet.',
                'check' => hc_reco_check($b['growthPct'] === null ? null : (float) $b['growthPct'], $basis['value'], '%'),
                'today' => [
                    'label' => 'Today (' . hc_reco_fmt_date($today) . ')',
                    'value' => $t['past7Total'] . ' in the last 7 days; ' . ($t['fit']['hasSignal'] ? 'about ' . $t['forecastTotal'] . ' expected next week' . ($t['growthPct'] !== null ? ' (' . $pct($t['growthPct']) . ')' : '') : 'not enough data to tell'),
                ],
            ],
            'series' => [
                'title' => 'Daily consultations — Barangay ' . $barangay . ' (solid = actual, dashed = expected)',
                'labels' => $labels,
                'actual' => array_merge($b['daily30']['values'], array_fill(0, 7, null)),
                'forecast' => $b['fit']['hasSignal'] ? array_merge(array_fill(0, 29, null), [end($b['daily30']['values'])], $b['forecast7']) : null,
            ],
            'diseases' => [
                'title' => 'Why these patients came in — Barangay ' . $barangay . ', last 30 days',
                'rows' => hc_reco_top_counts(array_column($last30, 'chiefComplaint'), 10),
            ],
            'records' => [
                'title' => 'Consultations counted — Barangay ' . $barangay . ', ' . hc_reco_fmt_date($start7) . '–' . hc_reco_fmt_date($asOf),
                'columns' => ['Date', 'Consultation no.', 'Reason for visit', 'Visit type'],
                'rows' => array_map(fn ($c) => [
                    'date' => $day($c),
                    'ref' => $c['consultationCode'] !== '' ? $c['consultationCode'] : hc_reco_short_ref($c['id']),
                    'detail' => $c['chiefComplaint'],
                    'tag' => (hc_consultation_type_meta()[$c['consultationType']]['label'] ?? $c['consultationType']) . ' · ' . ucfirst((string) $c['status']),
                    'where' => $loc['consultation']($c),
                ], array_slice($recent, 0, HC_RECO_EVIDENCE_MAX_RECORDS)),
                'total' => count($recent),
            ],
        ];
    }
}

/* ------------------------------------------------------------------ */
/* Actual 7-day surges: consultations / lab requests / X-ray requests */
/* ------------------------------------------------------------------ */

if (!function_exists('hc_reco_demand_window')) {
    /** hc_risk_observe_service_demand()'s windows for an evaluation on $evalDate (both end the day before). */
    function hc_reco_demand_window(array $rows, callable $dateOf, callable $patientOf, array $barangayById, string $barangay, string $evalDate, int $n): array
    {
        $curStart = hc_risk_shift_date($evalDate, -$n);
        $curEnd = hc_risk_shift_date($evalDate, -1);
        $prevStart = hc_risk_shift_date($evalDate, -2 * $n);
        $prevEnd = hc_risk_shift_date($evalDate, -$n - 1);
        $current = [];
        $previous = 0;
        $byBarangay = [];
        $dates = [];
        foreach ($rows as $r) {
            $day = substr((string) $dateOf($r), 0, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                continue; // same rule as hc_risk_dates_by_barangay()
            }
            $bgy = $barangayById[$patientOf($r)] ?? '';
            if ($day >= $curStart && $day <= $curEnd && $bgy !== '') {
                $byBarangay[$bgy] = ($byBarangay[$bgy] ?? 0) + 1;
            }
            if ($bgy !== $barangay || $day < $prevStart || $day > $curEnd) {
                continue;
            }
            $dates[] = $day;
            if ($day >= $curStart) {
                $current[] = $r;
            } else {
                $previous++;
            }
        }
        usort($current, fn ($a, $b) => strcmp((string) $dateOf($b), (string) $dateOf($a)));
        $cur = count($current);

        return [
            'curStart' => $curStart, 'curEnd' => $curEnd, 'prevStart' => $prevStart, 'prevEnd' => $prevEnd,
            'current' => $current, 'cur' => $cur, 'previous' => $previous, 'byBarangay' => $byBarangay, 'dates' => $dates,
            'pct' => $previous > 0 ? round(($cur - $previous) / $previous * 100) : null,
        ];
    }
}

if (!function_exists('hc_reco_evidence_demand')) {
    function hc_reco_evidence_demand(array $in, string $barangay, string $riskType, array $basis, string $today, array $loc): array
    {
        $n = (int) hc_risk_config()['demand']['window_days'];

        [$rows, $dateOf, $patientOf, $refOf, $detailOf, $tagOf, $noun, $columns] = match ($riskType) {
            'lab_request_demand' => [$in['labDocs'], fn ($d) => $d['fields']['orderedDate'] ?? '', fn ($d) => $d['fields']['patientId'] ?? '',
                fn ($d) => hc_reco_short_ref($d['id']), fn ($d) => (string) ($d['fields']['testName'] ?? 'Lab test'), fn ($d) => (string) ($d['fields']['status'] ?? ''),
                'lab requests', ['Date requested', 'Request no.', 'Test', 'Status']],
            'xray_request_demand' => [$in['xrayDocs'], fn ($d) => $d['fields']['orderedDate'] ?? '', fn ($d) => $d['fields']['patientId'] ?? '',
                fn ($d) => hc_reco_short_ref($d['id']), fn ($d) => trim((string) ($d['fields']['examName'] ?? 'X-ray') . ' ' . (string) ($d['fields']['bodyPart'] ?? '')), fn ($d) => (string) ($d['fields']['status'] ?? ''),
                'X-ray requests', ['Date requested', 'Request no.', 'X-ray', 'Status']],
            default => [$in['consultations'], fn ($c) => $c['dateTime'], fn ($c) => $c['patientId'],
                fn ($c) => $c['consultationCode'] !== '' ? $c['consultationCode'] : hc_reco_short_ref($c['id']), fn ($c) => $c['chiefComplaint'],
                fn ($c) => (hc_consultation_type_meta()[$c['consultationType']]['label'] ?? $c['consultationType']) . ' · ' . ucfirst((string) $c['status']),
                'consultations', ['Date', 'Consultation no.', 'Reason for visit', 'Visit type']],
        };
        $whereOf = match ($riskType) {
            'lab_request_demand' => $loc['lab'],
            'xray_request_demand' => $loc['xray'],
            default => $loc['consultation'],
        };

        $w = hc_reco_demand_window($rows, $dateOf, $patientOf, $in['barangayById'], $barangay, $basis['date'], $n);
        $t = hc_reco_demand_window($rows, $dateOf, $patientOf, $in['barangayById'], $barangay, $today, $n);
        $f = fn ($d) => hc_reco_fmt_date($d);
        $change = fn ($x) => $x['pct'] === null ? ($x['previous'] === 0 && $x['cur'] > 0 ? 'New (none the week before)' : '—') : (($x['pct'] >= 0 ? '+' : '') . $x['pct'] . '%');
        $c = hc_risk_config()['demand'];

        return [
            'calc' => [
                'window' => $f($w['curStart']) . '–' . $f($w['curEnd']) . ' vs ' . $f($w['prevStart']) . '–' . $f($w['prevEnd']),
                'rows' => [
                    ['Week checked (' . $f($w['curStart']) . '–' . $f($w['curEnd']) . ')', $w['cur']],
                    ['Week before that (' . $f($w['prevStart']) . '–' . $f($w['prevEnd']) . ')', $w['previous']],
                    ['Change', $change($w)],
                ],
                'rule' => 'Watch: at least ' . (float) $c['watch_min_pct'] . '% more ' . $noun . ' than the week before, and at least ' . (int) $c['watch_min_increase'] . ' more. Alert: at least ' . (float) $c['alert_min_pct'] . '% more, with ' . (int) $c['alert_min_current'] . ' or more in the week. ' . ((int) $c['min_baseline'] <= 1 ? 'If there were none the week before' : 'If the week before had fewer than ' . (int) $c['min_baseline']) . ', only an Alert-sized jump counts.',
                'check' => hc_reco_check($w['pct'] === null ? null : (float) $w['pct'], $basis['value'], '%'),
                'today' => [
                    'label' => 'Latest week (' . $f($t['curStart']) . '–' . $f($t['curEnd']) . ')',
                    'value' => $t['cur'] . ', compared with ' . $t['previous'] . ' the week before (' . $change($t) . ')',
                ],
            ],
            'series' => [
                'title' => 'Daily ' . $noun . ' — Barangay ' . $barangay,
                'labels' => hc_reco_days([], 2 * $n, $w['curEnd'])['labels'],
                'actual' => hc_reco_days($w['dates'], 2 * $n, $w['curEnd'])['values'],
                'forecast' => null,
            ],
            'diseases' => [
                'title' => ($riskType === 'consultation_demand' ? 'Why these patients came in' : 'What was requested') . ' — Barangay ' . $barangay . ', ' . $f($w['curStart']) . '–' . $f($w['curEnd']),
                'rows' => hc_reco_top_counts(array_map($detailOf, $w['current']), 10),
            ],
            'records' => [
                'title' => ucfirst($noun) . ' counted — Barangay ' . $barangay . ', ' . $f($w['curStart']) . '–' . $f($w['curEnd']),
                'columns' => $columns,
                'rows' => array_map(fn ($r) => [
                    'date' => substr((string) $dateOf($r), 0, 10),
                    'ref' => $refOf($r),
                    'detail' => $detailOf($r),
                    'tag' => $tagOf($r),
                    'where' => $whereOf($r),
                ], array_slice($w['current'], 0, HC_RECO_EVIDENCE_MAX_RECORDS)),
                'total' => $w['cur'],
            ],
        ];
    }
}
