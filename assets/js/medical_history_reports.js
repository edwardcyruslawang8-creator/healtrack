/* =============================================================
   MEDICAL HISTORY REPORTS JS
   (subadmin/medical_history_reports.php, admin/facility_analytics.php's
   Medical History tab)
   ---------------------------------------------------------------
   Draws the charts of includes/shared/_medical_history_summary_view.php
   from window.MEDICAL_HISTORY_DATA:
     - one horizontal ranked bar per category (conditions, allergies,
       surgeries, family history) — unique patients per label;
     - a stacked horizontal bar per barangay for conditions and
       allergies (top 5 labels as series).
   Wrapped in window.initReportPageCharts() like every sibling report
   page, so assets/js/ajax-report-nav.js can rebuild the charts after a
   filter swap. Old Chart instances are destroyed first.
   ============================================================= */
var __medicalHistoryCharts = []; // var, not let: ajax-tab-nav.js re-injects this file on each tab visit

function initReportPageCharts() {
    __medicalHistoryCharts.forEach(function (c) { c.destroy(); });
    __medicalHistoryCharts = [];

    // This page's charts only — see consultation_reports.js for why.
    if (!document.querySelector('[id^="mhChart-"], [id^="mhBarangayChart-"]')) return;

    const data = window.MEDICAL_HISTORY_DATA;
    if (!data || typeof Chart === 'undefined') {
        document.querySelectorAll('.mhr-bar-box.is-loading').forEach(function (b) { b.classList.remove('is-loading'); });
        return;
    }

    const rootStyle = getComputedStyle(document.documentElement);
    const gridColor = rootStyle.getPropertyValue('--adm-border').trim() || '#ECEDF3';
    const tickColor = rootStyle.getPropertyValue('--adm-text-muted').trim() || '#6B7280';
    const surface = rootStyle.getPropertyValue('--adm-card').trim() || '#FFFFFF';

    // One hue per category; the barangay series use the app's usual
    // categorical order (same colors as the report doughnuts).
    const categoryColors = { conditions: '#D93025', allergies: '#E8710A', surgeries: '#8B5CF6', family: '#1A73E8' };
    const seriesColors = ['#1A73E8', '#E8710A', '#1E8E3E', '#8B5CF6', '#12A6C6'];

    function patientsLabel(n) { return n + (n === 1 ? ' patient' : ' patients'); }

    // Surgeries and family history get the fuller treatment: patient
    // count at the end of each bar, an x-axis title, wrapped long names,
    // and (family) a click that opens that condition's relationship
    // breakdown below the chart.
    const richCharts = { surgeries: true, family: true };
    const scopePatients = data.scopePatients || 0;

    function wrapLabel(text, max) {
        if (text.length <= max) return text;
        const lines = [];
        let line = '';
        text.split(' ').forEach(function (word) {
            if (line && (line + ' ' + word).length > max) { lines.push(line); line = word; }
            else line = line ? line + ' ' + word : word;
        });
        if (line) lines.push(line);
        return lines;
    }

    const barValueLabels = {
        id: 'mhBarValueLabels',
        afterDatasetsDraw: function (chart) {
            const ctx = chart.ctx;
            const meta = chart.getDatasetMeta(0);
            ctx.save();
            ctx.font = '600 11px ' + (Chart.defaults.font.family || 'sans-serif');
            ctx.fillStyle = tickColor;
            ctx.textBaseline = 'middle';
            meta.data.forEach(function (bar, i) {
                ctx.fillText(Number(chart.data.datasets[0].data[i]).toLocaleString(), bar.x + 6, bar.y);
            });
            ctx.restore();
        },
    };

    function openFamilyBreakdown(index) {
        const item = document.querySelector('.mhr-fh-item[data-mh-family="' + index + '"]');
        if (!item) return;
        item.open = true;
        item.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        item.classList.add('is-flash');
        setTimeout(function () { item.classList.remove('is-flash'); }, 1200);
    }

    Object.keys(data.charts || {}).forEach(function (key) {
        const canvas = document.getElementById('mhChart-' + key);
        const set = data.charts[key];
        if (!canvas || !set.values.length) return;
        const rich = !!richCharts[key];
        const maxValue = Math.max.apply(null, set.values);

        __medicalHistoryCharts.push(new Chart(canvas, {
            type: 'bar',
            data: {
                labels: set.labels,
                datasets: [{
                    data: set.values,
                    backgroundColor: categoryColors[key] || '#1A73E8',
                    hoverBackgroundColor: categoryColors[key] || '#1A73E8',
                    borderRadius: 4,
                    borderSkipped: 'start',
                    barThickness: rich ? 18 : 16,
                }],
            },
            plugins: rich ? [barValueLabels] : [],
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                layout: rich ? { padding: { right: 8 } } : {},
                // Hover/click anywhere on a row, so even a 1-patient bar is easy to hit.
                interaction: rich ? { mode: 'y', intersect: false } : undefined,
                onClick: key === 'family' ? function (evt, elements) {
                    if (elements.length) openFamilyBreakdown(elements[0].index);
                } : undefined,
                onHover: key === 'family' ? function (evt, elements) {
                    evt.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                } : undefined,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            title: function (items) { return set.labels[items[0].dataIndex]; },
                            label: function (ctx) {
                                if (!rich) return patientsLabel(ctx.parsed.x) + ' (' + set.pcts[ctx.dataIndex] + '% of patients)';
                                return patientsLabel(ctx.parsed.x);
                            },
                            afterLabel: function (ctx) {
                                if (!rich) return '';
                                return set.pcts[ctx.dataIndex] + '% of ' + Number(scopePatients).toLocaleString() + ' patients in this view';
                            },
                            footer: function () { return key === 'family' ? 'Click to see relationships' : ''; },
                        },
                    },
                },
                scales: {
                    x: {
                        beginAtZero: true,
                        // Headroom so the count after the longest bar fits.
                        suggestedMax: rich ? Math.ceil(maxValue * 1.12) : undefined,
                        ticks: { color: tickColor, precision: 0 },
                        grid: { color: gridColor },
                        title: rich ? { display: true, text: 'Number of Unique Patients', color: tickColor, font: { size: 11.5, weight: '600' } } : { display: false },
                    },
                    y: {
                        ticks: {
                            color: tickColor,
                            autoSkip: false,
                            callback: rich ? function (value) { return wrapLabel(String(this.getLabelForValue(value)), 24); } : undefined,
                        },
                        grid: { display: false },
                    },
                },
            },
        }));
        if (canvas.parentElement) canvas.parentElement.classList.remove('is-loading');
    });

    Object.keys(data.barangay || {}).forEach(function (key) {
        const canvas = document.getElementById('mhBarangayChart-' + key);
        const set = data.barangay[key];
        if (!canvas || !set.labels.length) return;

        __medicalHistoryCharts.push(new Chart(canvas, {
            type: 'bar',
            data: {
                labels: set.labels,
                datasets: set.series.map(function (s, i) {
                    return {
                        label: s.label,
                        data: s.values,
                        backgroundColor: seriesColors[i % seriesColors.length],
                        borderColor: surface,
                        borderWidth: 1,
                        barThickness: 16,
                    };
                }),
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'top', align: 'start', labels: { color: tickColor, boxWidth: 10, boxHeight: 10, font: { size: 11 } } },
                    tooltip: {
                        mode: 'index',
                        intersect: false,
                        callbacks: {
                            label: function (ctx) { return ctx.dataset.label + ': ' + patientsLabel(ctx.parsed.x); },
                        },
                    },
                },
                scales: {
                    x: { stacked: true, beginAtZero: true, ticks: { color: tickColor, precision: 0 }, grid: { color: gridColor } },
                    y: { stacked: true, ticks: { color: tickColor, autoSkip: false }, grid: { display: false } },
                },
            },
        }));
    });
}

window.initReportPageCharts = initReportPageCharts;
document.addEventListener('DOMContentLoaded', initReportPageCharts);
