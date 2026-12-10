/* =============================================================
   RECOMMENDATION EVIDENCE MODAL (#recoEvidenceModal)
   ---------------------------------------------------------------
   Markup: includes/shared/recommendation_evidence_modal.php.
   Data:   api/get-recommendation-evidence.php?alertId=
   Opened by any "View evidence & location" button
   (includes/shared/_reco_evidence_btn.php). Shows, for one
   recommendation: the barangay on a map (coloured by the same metric
   the alert used, flagged barangay outlined), the calculation and the
   rule, a recomputed-vs-stored check, the daily series, the diseases /
   complaints behind the number and the source records.

   Leaflet is loaded on first open only. Delegated on `document`
   behind a one-time flag — ajax-tab-nav.js re-injects page scripts.
   ============================================================= */
(function () {
    if (window.__hcRecoEvidenceBound) return;
    window.__hcRecoEvidenceBound = true;

    var LEAFLET_JS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    var LEAFLET_CSS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
    var leafletPromise = null;
    var seq = 0;
    var map = null;
    var chart = null;

    function loadLeaflet() {
        if (window.L && window.L.map) return Promise.resolve();
        if (leafletPromise) return leafletPromise;
        leafletPromise = new Promise(function (resolve, reject) {
            if (!document.querySelector('link[href="' + LEAFLET_CSS + '"]')) {
                var css = document.createElement('link');
                css.rel = 'stylesheet';
                css.href = LEAFLET_CSS;
                document.head.appendChild(css);
            }
            var s = document.createElement('script');
            s.src = LEAFLET_JS;
            s.onload = function () { resolve(); };
            s.onerror = function () { leafletPromise = null; reject(new Error('Map library failed to load')); };
            document.head.appendChild(s);
        });
        return leafletPromise;
    }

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

    // Light → strong blue by share of the highest barangay value.
    function fillFor(value, max) {
        if (!value) return '#E5E7EB';
        var t = max > 0 ? value / max : 0;
        var a = [219, 234, 254], b = [29, 78, 216];
        var c = a.map(function (x, i) { return Math.round(x + (b[i] - x) * (0.25 + 0.75 * t)); });
        return 'rgb(' + c.join(',') + ')';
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

    function renderMap(modal, d) {
        q(modal, '.rev-map-metric').textContent = d.map.metric + (d.map.unmapped ? ' · ' + d.map.unmapped + ' case(s) with no barangay on record are not on the map' : '');
        var el = q(modal, '.rev-map');
        if (map) { map.remove(); map = null; }
        el.innerHTML = '';

        var feats = d.map.geojson.features;
        var max = 0;
        feats.forEach(function (f) { if (f.properties.value > max) max = f.properties.value; });
        var red = cssVar('--adm-red', '#D93025');

        map = L.map(el, { scrollWheelZoom: false, attributionControl: true });
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; OpenStreetMap contributors', maxZoom: 18
        }).addTo(map);

        var focusLayer = null;
        var layer = L.geoJSON(d.map.geojson, {
            style: function (f) {
                var p = f.properties;
                return {
                    color: p.focus ? red : '#475569',
                    weight: p.focus ? 4 : 1,
                    dashArray: p.focus ? null : '3',
                    fillColor: fillFor(p.value, max),
                    fillOpacity: p.focus ? 0.8 : 0.55
                };
            },
            onEachFeature: function (f, lyr) {
                var p = f.properties;
                lyr.bindTooltip(
                    '<strong>' + esc(p.name) + (p.focus ? ' (this recommendation)' : '') + '</strong><br>' +
                    esc(p.value) + ' in this window' + (p.extra ? '<br>' + esc(p.extra) : ''),
                    { sticky: true }
                );
                if (p.focus) focusLayer = lyr;
            }
        }).addTo(map);

        // Count labels on every barangay; the flagged one stands out.
        feats.forEach(function (f) {
            var p = f.properties;
            if (!p.centroid) return;
            L.marker([p.centroid[1], p.centroid[0]], { // centroid is GeoJSON [lng, lat]
                interactive: false,
                icon: L.divIcon({
                    className: 'rev-pin' + (p.focus ? ' rev-pin-focus' : ''),
                    html: '<span class="rev-pin-in">' + (p.focus ? '<i class="bi bi-geo-alt-fill"></i> ' + esc(p.name) + ': ' : '') + '<b>' + esc(p.value) + '</b></span>',
                    iconSize: null
                })
            }).addTo(map);
        });

        // Bootstrap animates the modal in: size the map once it is visible.
        setTimeout(function () {
            if (!map) return;
            map.invalidateSize();
            map.fitBounds(layer.getBounds(), { padding: [10, 10] });
            if (focusLayer) focusLayer.bringToFront();
        }, 60);

        q(modal, '.rev-legend').innerHTML =
            '<span><i class="rev-sw" style="background:#E5E7EB"></i> 0</span>' +
            '<span><i class="rev-sw" style="background:' + fillFor(1, Math.max(max, 1) * 4) + '"></i> low</span>' +
            '<span><i class="rev-sw" style="background:' + fillFor(max || 1, max || 1) + '"></i> highest (' + esc(max) + ')</span>' +
            '<span><i class="rev-sw rev-sw-focus"></i> barangay in this recommendation</span>';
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
        q(modal, '.rev-records thead').innerHTML = '<tr>' + r.columns.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr>';
        q(modal, '.rev-records tbody').innerHTML = r.rows.length ? r.rows.map(function (x) {
            return '<tr><td>' + esc(x.date) + '</td><td class="rev-ref">' + esc(x.ref) + '</td><td>' + esc(x.detail || '—') + '</td><td>' + esc(x.tag || '—') + '</td></tr>';
        }).join('') : '<tr><td colspan="' + r.columns.length + '" class="rev-empty">No records in this window.</td></tr>';
        q(modal, '.rev-rec-foot').textContent = r.total + ' record(s) counted' +
            (r.total > r.rows.length ? ' — showing the latest ' + r.rows.length : '') +
            '. Patient names are not shown; the record reference identifies each record in the system.';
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
        Promise.all([
            fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (res) { return res.json().catch(function () { return { success: false, error: 'Unexpected server response.' }; }); }),
            loadLeaflet().catch(function () { return null; })
        ]).then(function (out) {
            if (mySeq !== seq) return;
            var d = out[0];
            if (!d || !d.success) {
                setState(modal, 'error', (d && d.error) || 'Could not load the evidence.');
                return;
            }
            setState(modal, 'ready');
            renderSummary(modal, d);
            renderCalc(modal, d);
            renderChart(modal, d);
            renderDiseases(modal, d);
            renderRecords(modal, d);
            if (window.L && window.L.map) {
                renderMap(modal, d);
            } else {
                q(modal, '.rev-map').innerHTML = '<p class="rev-empty">The map could not be loaded (no connection to the map service). Barangay: <b>' + esc(d.alert.barangay) + '</b>.</p>';
            }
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
        if (map) { map.remove(); map = null; }
        if (chart) { chart.destroy(); chart = null; }
    });
})();
