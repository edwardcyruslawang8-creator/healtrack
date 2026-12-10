/* =============================================================
   RECOMMENDATION EVIDENCE MODAL (#recoEvidenceModal)
   ---------------------------------------------------------------
   Markup: includes/shared/recommendation_evidence_modal.php.
   Data:   api/get-recommendation-evidence.php?alertId=
   Opened by any "View evidence & data source" button
   (includes/shared/_reco_evidence_btn.php). Shows, for one
   recommendation: which HEALTrack module the data comes from, every
   source record with WHERE to open it in HEALTrack (screen path, and
   a direct link for a sub-admin), the calculation and the rule, a
   recomputed-vs-stored check, the diseases / complaints behind the
   number and the daily series.

   Delegated on `document` behind a one-time flag — ajax-tab-nav.js
   re-injects page scripts.
   ============================================================= */
(function () {
    if (window.__hcRecoEvidenceBound) return;
    window.__hcRecoEvidenceBound = true;

    var seq = 0;
    var chart = null;

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function q(modal, sel) { return modal.querySelector(sel); }

    function setState(modal, kind, text) {
        var st = q(modal, '.rev-state');
        var content = q(modal, '.rev-content');
        if (kind === 'ready') {
            st.hidden = true;
            content.hidden = false;
            return;
        }
        content.hidden = true;
        st.hidden = false;
        st.setAttribute('data-rev-state', kind);
        st.innerHTML = kind === 'loading'
            ? '<span class="spinner-border spinner-border-sm"></span> Loading evidence…'
            : '<i class="bi bi-exclamation-triangle"></i> ' + esc(text);
    }

    function cssVar(name, fallback) {
        var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
        return v || fallback;
    }

    /* ---------------- render ---------------- */

    function renderSummary(modal, d) {
        var a = d.alert;
        var sev = (a.severity || '').toLowerCase();
        var basisLabel = a.basis === 'forecast' ? 'Forecast (projected)' : 'Actual records';
        q(modal, '.rev-title').textContent = a.title || 'Recommendation evidence';
        q(modal, '.rev-summary').innerHTML =
            '<div class="rev-chips">' +
                '<span class="rev-chip rev-chip-loc"><i class="bi bi-geo-alt-fill"></i> Barangay ' + esc(a.barangay) + '</span>' +
                (a.subject && a.riskType === 'disease_cluster' ? '<span class="rev-chip"><i class="bi bi-virus"></i> ' + esc(a.subject) + '</span>' : '') +
                '<span class="rev-chip">' + esc(a.riskTypeLabel) + '</span>' +
                (sev ? '<span class="rev-chip rev-sev rev-sev-' + esc(sev) + '">' + esc(a.severity) + '</span>' : '') +
                '<span class="rev-chip">' + esc(basisLabel) + '</span>' +
            '</div>' +
            '<dl class="rev-meta">' +
                '<div><dt>Numbers as of</dt><dd>' + esc(a.basisDate) + ' evaluation</dd></div>' +
                '<div><dt>First detected</dt><dd>' + esc(a.detected) + '</dd></div>' +
                '<div><dt>Last evaluated</dt><dd>' + esc(a.lastEvaluated) + '</dd></div>' +
                '<div class="rev-meta-wide"><dt>Status</dt><dd>' + esc(a.status) + '</dd></div>' +
            '</dl>' +
            '<div class="rev-texts">' +
                '<p><span>Shown on the card' + (a.ruleStatement && a.ruleStatement !== a.body ? ' (AI-phrased)' : '') + '</span>' + esc(a.body) + '</p>' +
                (a.ruleStatement && a.ruleStatement !== a.body
                    ? '<p><span>Rule-based statement for this evaluation</span>' + esc(a.ruleStatement) + '</p>'
                    : '') +
            '</div>';
    }

    function linkHtml(href, text) {
        return '<a href="' + esc(href) + '" target="_blank" rel="noopener">' + esc(text) + ' <i class="bi bi-box-arrow-up-right"></i></a>';
    }

    function renderSources(modal, d) {
        q(modal, '.rev-sources').innerHTML = (d.sources || []).map(function (s) {
            return '<li><i class="bi ' + esc(s.icon) + '"></i><div><strong>' + esc(s.label) + '</strong>' +
                '<p>' + esc(s.text) + '</p>' +
                (s.link ? linkHtml(s.link.href, s.link.label) : '') + '</div></li>';
        }).join('');
    }

    function renderCalc(modal, d) {
        var c = d.calc;
        q(modal, '.rev-window').textContent = 'Window: ' + c.window;
        q(modal, '.rev-calc tbody').innerHTML = c.rows.map(function (r) {
            return '<tr><th scope="row">' + esc(r[0]) + '</th><td>' + esc(r[1]) + '</td></tr>';
        }).join('') + (c.today ? '<tr class="rev-today"><th scope="row">' + esc(c.today.label) + '</th><td>' + esc(c.today.value) + '</td></tr>' : '');

        var ck = c.check || {};
        var cls = ck.match === true ? 'ok' : (ck.match === false ? 'diff' : 'na');
        var msg = ck.match === true
            ? 'Recomputed from today\'s records: <b>' + esc(ck.live) + '</b> — matches the stored value (' + esc(ck.stored) + ').'
            : ck.match === false
                ? 'Recomputed from today\'s records: <b>' + esc(ck.live) + '</b>, stored at evaluation: <b>' + esc(ck.stored) + '</b>. Records in this window were added or edited after the evaluation.'
                : 'Recomputed from today\'s records: <b>' + esc(ck.live) + '</b>.';
        q(modal, '.rev-check').className = 'rev-check rev-check-' + cls;
        q(modal, '.rev-check').innerHTML = '<i class="bi ' + (cls === 'ok' ? 'bi-patch-check-fill' : 'bi-info-circle-fill') + '"></i><span>' + msg + '</span>';
        q(modal, '.rev-rule').innerHTML = '<strong>Rule:</strong> ' + esc(c.rule);
    }

    function renderChart(modal, d) {
        var s = d.series;
        q(modal, '.rev-series-title').textContent = s.title;
        if (chart) { chart.destroy(); chart = null; }
        if (typeof Chart === 'undefined') return;
        var blue = cssVar('--adm-blue', '#1A73E8');
        var red = cssVar('--adm-red', '#D93025');
        var sets = [{
            label: 'Actual', data: s.actual, borderColor: blue, backgroundColor: blue + '33',
            fill: true, tension: 0, pointRadius: 2, spanGaps: false
        }];
        if (s.forecast) {
            sets.push({ label: 'Projected', data: s.forecast, borderColor: red, borderDash: [6, 4], pointRadius: 2, fill: false, tension: 0 });
        }
        chart = new Chart(q(modal, '.rev-chart'), {
            type: 'line',
            data: { labels: s.labels, datasets: sets },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: !!s.forecast, position: 'bottom' } },
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 } },
                    x: { ticks: { maxRotation: 0, autoSkip: true, font: { size: 10 } } }
                }
            }
        });
    }

    function renderDiseases(modal, d) {
        q(modal, '.rev-dis-title').textContent = d.diseases.title;
        var rows = d.diseases.rows || [];
        var max = rows.reduce(function (m, r) { return Math.max(m, r.count); }, 0) || 1;
        q(modal, '.rev-bars').innerHTML = rows.length ? rows.map(function (r) {
            return '<li><span class="rev-bar-label">' + esc(r.label) + '</span>' +
                '<span class="rev-bar-track"><span class="rev-bar-fill" style="width:' + Math.round(r.count / max * 100) + '%"></span></span>' +
                '<span class="rev-bar-n">' + esc(r.count) + '</span></li>';
        }).join('') : '<li class="rev-empty">No records in this window.</li>';
    }

    function renderRecords(modal, d) {
        var r = d.records;
        q(modal, '.rev-rec-title').textContent = r.title;
        q(modal, '.rev-rec-hint').textContent = d.linkable
            ? 'Each record shows where it is found in HEALTrack. "Open" goes straight to it (the patient\'s consent rules still apply).'
            : 'Each record shows where it is found in HEALTrack. These patient screens are opened from the facility\'s sub-admin account.';
        q(modal, '.rev-records thead').innerHTML = '<tr>' + r.columns.concat(['Where to find it in HEALTrack']).map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr>';
        q(modal, '.rev-records tbody').innerHTML = r.rows.length ? r.rows.map(function (x) {
            var w = x.where || {};
            return '<tr><td>' + esc(x.date) + '</td><td class="rev-ref">' + esc(x.ref) + '</td><td>' + esc(x.detail || '—') + '</td><td>' + esc(x.tag || '—') + '</td>' +
                '<td class="rev-where"><span class="rev-path">' + esc(w.path || '—') + '</span>' +
                (w.note ? '<span class="rev-where-note">' + esc(w.note) + '</span>' : '') +
                (w.href ? linkHtml(w.href, 'Open') : '') + '</td></tr>';
        }).join('') : '<tr><td colspan="' + (r.columns.length + 1) + '" class="rev-empty">No records in this window.</td></tr>';
        q(modal, '.rev-rec-foot').textContent = r.total + ' record(s) counted' +
            (r.total > r.rows.length ? ' — showing the latest ' + r.rows.length : '') +
            '. Patient names are not shown here.';
        q(modal, '.rev-foot').textContent = 'Evidence generated ' + d.generatedAt + ' (Philippine Standard Time) from the same records and rules that produced this recommendation.';
    }

    function open(alertId) {
        var modal = document.getElementById('recoEvidenceModal');
        if (!modal || !window.bootstrap) return;
        var mySeq = ++seq;
        setState(modal, 'loading');
        q(modal, '.rev-title').textContent = 'Recommendation evidence';
        bootstrap.Modal.getOrCreateInstance(modal).show();

        var url = modal.getAttribute('data-endpoint') + '?alertId=' + encodeURIComponent(alertId);
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) { return res.json().catch(function () { return { success: false, error: 'Unexpected server response.' }; }); })
            .then(function (d) {
                if (mySeq !== seq) return;
                if (!d || !d.success) {
                    setState(modal, 'error', (d && d.error) || 'Could not load the evidence.');
                    return;
                }
                setState(modal, 'ready');
                renderSummary(modal, d);
                renderSources(modal, d);
                renderCalc(modal, d);
                renderRecords(modal, d);
                renderDiseases(modal, d);
                renderChart(modal, d);
            }).catch(function () {
                if (mySeq === seq) setState(modal, 'error', 'Could not load the evidence. Check your connection and try again.');
            });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-reco-evidence]');
        if (!btn) return;
        e.preventDefault();
        open(btn.getAttribute('data-reco-evidence'));
    });

    document.addEventListener('hidden.bs.modal', function (e) {
        if (e.target.id !== 'recoEvidenceModal') return;
        seq++;
        if (chart) { chart.destroy(); chart = null; }
    });
})();
