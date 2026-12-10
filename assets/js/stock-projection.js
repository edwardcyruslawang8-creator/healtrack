/* =============================================================
   PROJECTED STOCK DECLINE CARD
   (admin/facility_analytics.php, subadmin/predictive_analytics.php)
   ---------------------------------------------------------------
   window.HCStockProjection.init(idPrefix, config) drives the whole
   "Projected Stock Decline" card: a searchable/keyboard-accessible
   custom dropdown (any real medicine or vaccine, resolved by its own
   real doc id — never by name alone, since two or more real inventory
   docs can share the exact same name in this system), a forecast-
   period select (7/14/30 days), a refresh button, 4 summary
   indicators + a stock-status badge, the chart itself, and a
   recommendation box with a "View in Inventory" link.

   config = {
     items: [{id, name, itemType, label}, ...],   // every real item, PHP-sorted by name
     defaultDetail: {...} | null,                 // includes/shared/predictive_analytics_core.php's hc_stock_projection_detail(), for the page's own default item/period (id, name, itemType, unit, currentStock, minLevel, maxLevel, avgDailyConsumption, insufficientData, sharedName, estimatedDaysRemaining, stockStatus, forecastDays, labels, dates, actual (real past stock, null = no record), projected (null before today), todayIndex, historyDays, historyAvailable)
     apiUrl: '.../api/get-stock-projection.php',  // ?id=&days= -> {success, detail}
     inventoryUrl: '.../medicine_vaccine_inventory.php', // role's own inventory page
   }

   Average daily consumption / days-remaining / stock status all come
   from the server's own hc_stock_projection_detail() — this file only
   renders whatever that function decided, including its honest
   "insufficient_data" state when no real dispensed-quantity history
   exists for an item (true for most real items today — see that
   function's own comment).
   ============================================================= */

/** "500 Tablets", "1 Bottle" — same rule as includes/firestore/medicines.php's hc_qty_unit(). */
function qtyUnit(quantity, unit) {
    const n = Number(quantity) || 0;
    const label = n === 1 || !unit || /s$/i.test(unit) ? unit : (/(x|ch|sh)$/i.test(unit) ? unit + 'es' : unit + 's');
    return n.toLocaleString() + ' ' + label;
}

window.HCStockProjection = (function () {
    const STATUS_META = {
        healthy: { label: 'Healthy', icon: 'bi-check-circle-fill' },
        low: { label: 'Low Stock', icon: 'bi-exclamation-circle-fill' },
        critical: { label: 'Critical', icon: 'bi-exclamation-triangle-fill' },
        out_of_stock: { label: 'Out of Stock', icon: 'bi-x-octagon-fill' },
        insufficient_data: { label: 'Insufficient Data', icon: 'bi-question-circle-fill' },
    };

    function escapeHtml(s) {
        const div = document.createElement('div');
        div.textContent = s == null ? '' : String(s);
        return div.innerHTML;
    }

    function typeColor(itemType) {
        return itemType === 'vaccine' ? '#12A6C6' : '#5B0A0A';
    }

    function init(idPrefix, config) {
        const dropdown = document.getElementById(idPrefix + 'PSDDropdown');
        if (!dropdown) return; // card not on this page, or empty state (no items at all)

        const dropdownBtn = document.getElementById(idPrefix + 'PSDDropdownBtn');
        const dropdownLabel = document.getElementById(idPrefix + 'PSDDropdownLabel');
        const dropdownPanel = document.getElementById(idPrefix + 'PSDDropdownPanel');
        const dropdownSearch = document.getElementById(idPrefix + 'PSDDropdownSearch');
        const dropdownSeg = document.getElementById(idPrefix + 'PSDDropdownSeg');
        const dropdownList = document.getElementById(idPrefix + 'PSDDropdownList');
        const periodSelect = document.getElementById(idPrefix + 'PSDPeriod');
        const refreshBtn = document.getElementById(idPrefix + 'PSDRefresh');
        const sharedNameNote = document.getElementById(idPrefix + 'PSDSharedNameNote');
        const summaryBox = document.getElementById(idPrefix + 'PSDSummary');
        const legendBox = document.getElementById(idPrefix + 'PSDLegend');
        const chartCanvas = document.getElementById(idPrefix + 'T2StockProjectionChart');
        const recommendationBox = document.getElementById(idPrefix + 'PSDRecommendation');

        const items = config.items || [];
        const apiUrl = config.apiUrl;
        const inventoryUrl = config.inventoryUrl;

        let dropdownCategory = 'all';
        let focusedIndex = -1;
        let currentItemId = config.defaultDetail ? config.defaultDetail.id : null;
        let chart = null;

        // ---------------- dropdown ----------------
        function visibleItems() {
            const term = (dropdownSearch && dropdownSearch.value || '').trim().toLowerCase();
            return items.filter(function (i) {
                if (dropdownCategory !== 'all' && i.itemType !== dropdownCategory) return false;
                if (term && i.name.toLowerCase().indexOf(term) === -1) return false;
                return true;
            });
        }

        function renderDropdownList() {
            const rows = visibleItems();
            focusedIndex = rows.length ? 0 : -1;
            dropdownList.innerHTML = '';
            if (rows.length === 0) {
                const empty = document.createElement('li');
                empty.className = 'psd-dropdown-empty';
                empty.textContent = 'No items match.';
                dropdownList.appendChild(empty);
                return;
            }
            rows.forEach(function (item, idx) {
                const li = document.createElement('li');
                li.className = 'psd-dropdown-item' + (item.id === currentItemId ? ' selected' : '') + (idx === focusedIndex ? ' focused' : '');
                li.setAttribute('role', 'option');
                li.dataset.id = item.id;
                li.innerHTML = '<span class="dot" style="background:' + typeColor(item.itemType) + ';"></span><span>' + escapeHtml(item.label || item.name) + '</span>';
                li.addEventListener('click', function () { selectItem(item.id, item.name); });
                dropdownList.appendChild(li);
            });
        }

        function openDropdown() {
            dropdown.classList.add('open');
            dropdownPanel.hidden = false;
            dropdownBtn.setAttribute('aria-expanded', 'true');
            if (dropdownSearch) {
                dropdownSearch.value = '';
                renderDropdownList();
                dropdownSearch.focus();
            }
        }

        function closeDropdown() {
            dropdown.classList.remove('open');
            dropdownPanel.hidden = true;
            dropdownBtn.setAttribute('aria-expanded', 'false');
        }

        function moveFocus(delta) {
            const rows = dropdownList.querySelectorAll('.psd-dropdown-item');
            if (!rows.length) return;
            focusedIndex = (focusedIndex + delta + rows.length) % rows.length;
            rows.forEach(function (row, idx) { row.classList.toggle('focused', idx === focusedIndex); });
            rows[focusedIndex].scrollIntoView({ block: 'nearest' });
        }

        if (dropdownBtn) {
            dropdownBtn.addEventListener('click', function () {
                if (dropdownPanel.hidden) openDropdown(); else closeDropdown();
            });
        }
        document.addEventListener('click', function (e) {
            if (!dropdown.contains(e.target)) closeDropdown();
        });
        if (dropdownSearch) {
            dropdownSearch.addEventListener('input', renderDropdownList);
            dropdownSearch.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowDown') { e.preventDefault(); moveFocus(1); }
                else if (e.key === 'ArrowUp') { e.preventDefault(); moveFocus(-1); }
                else if (e.key === 'Enter') {
                    e.preventDefault();
                    const rows = dropdownList.querySelectorAll('.psd-dropdown-item');
                    if (focusedIndex >= 0 && rows[focusedIndex]) rows[focusedIndex].click();
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    closeDropdown();
                    dropdownBtn.focus();
                }
            });
        }
        if (dropdownSeg) {
            dropdownSeg.addEventListener('click', function (e) {
                const btn = e.target.closest('.opf-seg-btn');
                if (!btn || !dropdownSeg.contains(btn)) return;
                Array.prototype.forEach.call(dropdownSeg.querySelectorAll('.opf-seg-btn'), function (b) { b.classList.remove('active'); });
                btn.classList.add('active');
                dropdownCategory = btn.getAttribute('data-category') || 'all';
                renderDropdownList();
            });
        }

        function selectItem(id, name) {
            closeDropdown();
            dropdownBtn.focus();
            fetchDetail(id, periodSelect ? periodSelect.value : '30');
        }

        // ---------------- fetch + render ----------------
        function fetchDetail(id, days) {
            if (!id) return;
            fetch(apiUrl + '?id=' + encodeURIComponent(id) + '&days=' + encodeURIComponent(days), { credentials: 'same-origin' })
                .then(function (res) { return res.json(); })
                .then(function (json) {
                    if (!json || !json.success) return;
                    currentItemId = json.detail.id;
                    renderAll(json.detail);
                })
                .catch(function () {
                    // A real network hiccup — leave whatever's already on screen rather than blanking it.
                });
        }

        function renderAll(detail) {
            if (dropdownLabel) dropdownLabel.textContent = detail.name;
            renderSharedNameNote(detail);
            renderSummary(detail);
            renderChart(detail);
            renderRecommendation(detail);
            renderDropdownList(); // refresh the "selected" highlight
        }

        function renderSharedNameNote(detail) {
            if (!sharedNameNote) return;
            sharedNameNote.innerHTML = detail.sharedName
                ? '<div class="psd-shared-name-note"><i class="bi bi-info-circle-fill"></i><span>Another real inventory entry shares this exact name. Stock figures below are for this specific entry, but usage history (orders/prescriptions) can\'t be told apart between them — it\'s combined across every entry named "' + escapeHtml(detail.name) + '".</span></div>'
                : '';
        }

        // Past 32 real days, a bare day count ("1736 days") reads as
        // noise rather than something useful at a glance — switched to
        // whole months once it crosses that threshold. Counts real
        // calendar months from today to today+days (via the Date
        // object's own month/day fields), not days/30 — a flat divisor
        // either over- or under-counts depending on which actual months
        // (28–31 real days each) the stretch happens to run through.
        function formatDaysRemaining(days) {
            if (days <= 32) {
                return days + ' day' + (days === 1 ? '' : 's');
            }
            const today = new Date();
            const future = new Date(today.getTime() + days * 86400000);
            let months = (future.getFullYear() - today.getFullYear()) * 12 + (future.getMonth() - today.getMonth());
            if (future.getDate() < today.getDate()) months--; // that final month isn't complete yet
            months = Math.max(1, months);
            return months + ' month' + (months === 1 ? '' : 's');
        }

        function renderSummary(detail) {
            if (!summaryBox) return;
            const meta = STATUS_META[detail.stockStatus] || STATUS_META.insufficient_data;
            const avgText = detail.avgDailyConsumption !== null
                ? detail.avgDailyConsumption + ' ' + detail.unit + '/day'
                : 'Insufficient Data';
            const daysText = detail.estimatedDaysRemaining !== null
                ? formatDaysRemaining(detail.estimatedDaysRemaining)
                : 'Insufficient Data';

            summaryBox.innerHTML =
                '<div class="psd-status-row" style="grid-column:1 / -1;">' +
                    '<span></span>' +
                    '<span class="psd-status-badge psd-status-' + detail.stockStatus + '"><span class="dot"></span>' + meta.label + '</span>' +
                '</div>' +
                tile('Current Stock', qtyUnit(detail.currentStock, detail.unit)) +
                tile('Reorder Level', qtyUnit(detail.minLevel, detail.unit)) +
                tile('Avg. Daily Consumption', avgText, detail.avgDailyConsumption === null) +
                tile('Est. Days Remaining', daysText, detail.estimatedDaysRemaining === null);
        }

        function tile(label, value, muted) {
            return '<div class="psd-summary-tile"><span class="psd-summary-tile-label">' + label + '</span><span class="psd-summary-tile-value' + (muted ? ' muted' : '') + '">' + escapeHtml(value) + '</span></div>';
        }

        // Vertical dashed "Today" marker between the real history and the
        // projection. Reads the index from chart.options so it follows
        // every re-render without re-registering.
        const todayLinePlugin = {
            id: 'psdTodayLine',
            afterDatasetsDraw: function (c) {
                const idx = c.options.plugins.psdTodayLine && c.options.plugins.psdTodayLine.index;
                if (idx === null || idx === undefined) return;
                const x = c.scales.x.getPixelForValue(idx);
                const area = c.chartArea;
                const ctx = c.ctx;
                ctx.save();
                ctx.strokeStyle = '#6B7280';
                ctx.lineWidth = 1;
                ctx.setLineDash([4, 4]);
                ctx.beginPath();
                ctx.moveTo(x, area.top + 14);
                ctx.lineTo(x, area.bottom);
                ctx.stroke();
                ctx.setLineDash([]);
                ctx.fillStyle = '#6B7280';
                ctx.font = '600 11px ' + (getComputedStyle(c.canvas).fontFamily || 'sans-serif');
                ctx.textAlign = 'center';
                ctx.textBaseline = 'top';
                ctx.fillText('Today', x, area.top);
                ctx.restore();
            },
        };

        function renderChart(detail) {
            if (!chartCanvas || typeof Chart === 'undefined') return;

            const rootStyle = getComputedStyle(document.documentElement);
            const gridColor = rootStyle.getPropertyValue('--adm-border').trim() || '#ECEDF3';
            const tickColor = rootStyle.getPropertyValue('--adm-text-muted').trim() || '#6B7280';

            // Older payloads (no history fields) still render as before.
            const todayIndex = typeof detail.todayIndex === 'number' ? detail.todayIndex : 0;
            const actual = detail.actual || detail.labels.map(function () { return null; });
            const historyDays = detail.historyDays || 7;

            const reorderLine = detail.labels.map(function () { return detail.minLevel; });
            const values = detail.projected.concat(actual, [detail.minLevel]).filter(function (v) { return v !== null && v !== undefined; });
            const vMin = Math.min.apply(null, values);
            const vMax = Math.max.apply(null, values);
            const pad = Math.max(1, (vMax - vMin) * 0.15);
            const yMin = Math.max(0, Math.floor(vMin - pad));
            const yMax = Math.ceil(vMax + pad);

            // Insufficient data -> the line is flat (no real decline could
            // be computed), so it's drawn plainly (solid gray, "Current
            // stock") instead of looking like a real forecast.
            const projectedStyle = detail.insufficientData
                ? { label: 'Current stock (no forecast — insufficient usage data)', kind: 'Current (no forecast)', borderColor: '#9AA0AC', backgroundColor: '#9AA0AC22', borderDash: [] }
                : { label: 'Projected stock', kind: 'Projected', borderColor: '#D93025', backgroundColor: '#D9302533', borderDash: [6, 4] };

            if (legendBox) {
                const historyItem = detail.historyAvailable
                    ? '<span><span class="dot" style="background:#1A73E8;"></span> Historical stock (past ' + historyDays + ' days)</span>'
                    : '<span><span class="dot" style="background:#1A73E8;opacity:.35;"></span> Historical stock (no recorded history)</span>';
                const projectedItem = detail.insufficientData
                    ? '<span><span class="dot" style="background:#9AA0AC;"></span> Current stock (flat — no usage data)</span>'
                    : '<span><span class="dot dashed" style="color:#D93025;"></span> Projected stock</span>';
                legendBox.innerHTML = historyItem + projectedItem + '<span><span class="dot dashed" style="color:#E8710A;"></span> Reorder level</span>';
            }

            if (chart) {
                chart.data.labels = detail.labels;
                chart.data.datasets[0].data = actual;
                chart.data.datasets[1].label = projectedStyle.label;
                chart.data.datasets[1].data = detail.projected;
                chart.data.datasets[1].borderColor = projectedStyle.borderColor;
                chart.data.datasets[1].backgroundColor = projectedStyle.backgroundColor;
                chart.data.datasets[1].borderDash = projectedStyle.borderDash;
                chart.data.datasets[1].kind = projectedStyle.kind;
                chart.data.datasets[2].data = reorderLine;
                chart.options.plugins.psdTodayLine.index = todayIndex;
                chart.options.scales.y.title.text = 'Stock (' + detail.unit + ')';
                chart.$psdUnit = detail.unit;
                chart.options.scales.y.min = yMin;
                chart.options.scales.y.max = yMax;
                chart.update();
                return;
            }

            chart = new Chart(chartCanvas, {
                type: 'line',
                plugins: [todayLinePlugin],
                data: {
                    labels: detail.labels,
                    datasets: [
                        {
                            label: 'Historical stock', data: actual, kind: 'Actual',
                            borderColor: '#1A73E8', backgroundColor: '#1A73E8',
                            borderWidth: 2, tension: 0.2, pointRadius: 2.5, pointHoverRadius: 4, fill: false, spanGaps: false,
                        },
                        {
                            label: projectedStyle.label, data: detail.projected, kind: projectedStyle.kind,
                            borderColor: projectedStyle.borderColor, backgroundColor: projectedStyle.backgroundColor,
                            borderWidth: 2, borderDash: projectedStyle.borderDash, tension: 0.2, pointRadius: 0, fill: true,
                        },
                        {
                            label: 'Reorder level', data: reorderLine, kind: 'Threshold',
                            borderColor: '#E8710A', borderWidth: 1.5, borderDash: [3, 3], pointRadius: 0, fill: false,
                        },
                    ],
                },
                options: {
                    responsive: true, maintainAspectRatio: false,
                    layout: { padding: { top: 6 } },
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: { display: false }, // custom legend in HTML
                        psdTodayLine: { index: todayIndex },
                        tooltip: {
                            // Today has both an actual and a projected point
                            // (where the two lines meet) — show the actual one.
                            filter: function (item) {
                                if (item.raw === null || item.raw === undefined) return false;
                                const todayIdx = item.chart.options.plugins.psdTodayLine.index;
                                return !(item.datasetIndex === 1 && item.dataIndex === todayIdx);
                            },
                            callbacks: {
                                title: function (items) {
                                    if (!items.length) return '';
                                    const idx = items[0].dataIndex;
                                    const todayIdx = items[0].chart.options.plugins.psdTodayLine.index;
                                    return items[0].label + (idx === todayIdx ? ' (Today)' : '');
                                },
                                label: function (ctx) {
                                    const unit = ctx.chart.$psdUnit || '';
                                    if (ctx.datasetIndex === 2) return 'Reorder level: ' + ctx.formattedValue + ' ' + unit;
                                    return ctx.dataset.kind + ' stock: ' + ctx.formattedValue + ' ' + unit;
                                },
                            },
                        },
                    },
                    scales: {
                        y: {
                            beginAtZero: false, min: yMin, max: yMax,
                            grid: { color: gridColor }, ticks: { color: tickColor, precision: 0 },
                            title: { display: true, text: 'Stock (' + detail.unit + ')', color: tickColor, font: { size: 11 } },
                        },
                        x: {
                            grid: { display: false }, ticks: { color: tickColor, maxTicksLimit: 8 },
                            title: { display: true, text: 'Date', color: tickColor, font: { size: 11 } },
                        },
                    },
                },
            });
            chart.$psdUnit = detail.unit;

            // Same hidden-Bootstrap-tab 0×0 problem predictive-analytics.js's
            // own createdCharts tracker solves for its charts — this card's
            // chart isn't part of that tracker (it's created later, on
            // demand), so it gets its own resize listener.
            document.addEventListener('shown.bs.tab', function () {
                if (chart) chart.resize();
            });
        }

        function renderRecommendation(detail) {
            if (!recommendationBox) return;
            const needsReplenishment = ['out_of_stock', 'critical', 'low'].indexOf(detail.stockStatus) !== -1;
            // The server (hc_stock_projection_detail(), via ai_recommendations.php)
            // already builds this text itself — AI-phrased from the exact
            // same real facts the switch below used to hardcode, falling
            // back to that same template unchanged if AI is unavailable.
            // The switch stays only as a defensive fallback for the
            // unlikely case the field is ever missing from the response.
            let text = detail.recommendationText;
            if (!text) {
                switch (detail.stockStatus) {
                    case 'out_of_stock':
                        text = detail.name + ' is currently out of stock. Reorder immediately to avoid disruption.';
                        break;
                    case 'critical':
                        text = detail.name + ' is projected to run out in about ' + detail.estimatedDaysRemaining + ' day(s) at its current usage pace. Reordering soon is recommended.';
                        break;
                    case 'low':
                        text = 'Current stock of ' + detail.name + ' (' + detail.currentStock + ' ' + detail.unit + ') is at or below its reorder level (' + detail.minLevel + ' ' + detail.unit + '). Consider placing a reorder.';
                        break;
                    case 'insufficient_data':
                        text = 'There isn\'t enough real dispensing data yet to estimate how fast ' + detail.name + ' is being used. Monitor its stock manually until more usage is recorded.';
                        break;
                    default:
                        text = detail.name + ' currently has sufficient stock. No action needed right now.';
                }
            }

            const href = inventoryUrl + '?q=' + encodeURIComponent(detail.name) + '&vq=' + encodeURIComponent(detail.name);
            recommendationBox.innerHTML =
                '<p class="psd-recommendation-text"><span class="an-ai-badge" title="Phrased by AI (Google Gemini, with Groq as a fallback) from this item\'s own real stock data — falls back to standard rule-based guidance if AI is unavailable."><i class="bi bi-stars"></i> AI-Assisted</span> ' + escapeHtml(text) + '</p>' +
                (needsReplenishment
                    ? '<a class="psd-recommendation-btn" href="' + href + '"><i class="bi bi-box-seam"></i> View in Inventory</a>'
                    : '<a class="psd-recommendation-btn" href="' + href + '" style="background:var(--adm-bg);color:var(--adm-text);"><i class="bi bi-box-seam"></i> View in Inventory</a>');
        }

        // ---------------- period + refresh ----------------
        if (periodSelect) {
            periodSelect.addEventListener('change', function () {
                fetchDetail(currentItemId, periodSelect.value);
            });
        }
        if (refreshBtn) {
            refreshBtn.addEventListener('click', function () {
                refreshBtn.classList.add('spinning');
                fetchDetail(currentItemId, periodSelect ? periodSelect.value : '30');
                setTimeout(function () { refreshBtn.classList.remove('spinning'); }, 600);
            });
        }

        // ---------------- initial render ----------------
        if (config.defaultDetail) {
            renderAll(config.defaultDetail);
        }
    }

    return { init: init };
})();
