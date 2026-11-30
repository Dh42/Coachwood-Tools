/*
 * Amazon Sales Trends. Ported from the old pages' inline scripts; the
 * behaviour is the same, the colours come from the shared chart theme (and
 * follow light/dark) instead of each chart's own palette:
 * - Group trend: the latest 12 periods (solid), the 12 before them (dashed)
 *   and a year earlier (dotted), so line style as well as colour tells the
 *   three apart; a sparkline per member ASIN
 * - Dimension breakdown: stacked bars, or one line per group indexed to 100
 *   at its first period with sales. The six largest groups in the latest
 *   period are drawn (one per series colour); in the stacked chart the rest
 *   are added together as Other. The old chart drew eight, which ran past
 *   the theme's six series colours.
 * - the trend tab's group picker submits on change
 * - Groups > a group: the product search filters the list as you type
 *
 * Chart data is on each canvas (data-chart / data-values); labels and the
 * metric's number format are in <script type="application/json" id="ast-config">.
 */
import { themedChart } from '../chart-theme';

const configEl = document.getElementById('ast-config');
const config = configEl ? JSON.parse(configEl.textContent) : { money: false, decimals: 0, t: {} };
const t = config.t ?? {};
const TOP_GROUPS = 6;

function fmt(value) {
    if (value === null || value === undefined) return '—';
    const number = Number(value).toLocaleString(undefined, { minimumFractionDigits: config.decimals, maximumFractionDigits: config.decimals });
    return (config.money ? '$' : '') + number;
}

function fmtTick(value) {
    return (config.money ? '$' : '') + Number(value).toLocaleString();
}

const axisX = { grid: { display: false }, ticks: { maxTicksLimit: 8, maxRotation: 0, autoSkip: true } };

// Group trend.
const trendCanvas = document.getElementById('ast-trend-canvas');
if (trendCanvas) {
    const d = JSON.parse(trendCanvas.dataset.chart);
    const line = { borderWidth: 2, tension: 0.25, pointRadius: 0, spanGaps: true };
    themedChart(trendCanvas, {
        type: 'line',
        data: {
            labels: d.labels,
            datasets: [
                { label: t.current, data: d.current, ...line },
                { label: t.priorPeriod, data: d.priorPeriod, ...line, borderWidth: 1.5, borderDash: [6, 4] },
                { label: t.priorYear, data: d.priorYear, ...line, borderWidth: 1.5, borderDash: [2, 3] },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: true, position: 'bottom' },
                tooltip: { callbacks: { label: (item) => `${item.dataset.label}: ${fmt(item.raw)}` } },
            },
            scales: { x: axisX, y: { beginAtZero: true, ticks: { callback: fmtTick } } },
        },
    });
}

// Member sparklines: shape only, no axes or tooltips (the table has the numbers).
document.querySelectorAll('canvas.ast-sparkline').forEach((canvas) => {
    const values = JSON.parse(canvas.dataset.values);
    themedChart(canvas, {
        type: 'line',
        data: { labels: values.map((_, i) => i), datasets: [{ data: values, borderWidth: 1.5, tension: 0.25, pointRadius: 0 }] },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            events: [],
            animation: false,
            plugins: { legend: { display: false }, tooltip: { enabled: false } },
            scales: { x: { display: false }, y: { display: false } },
        },
    });
});

// Dimension breakdown.
const dimensionCanvas = document.getElementById('ast-dimension-canvas');
if (dimensionCanvas) {
    const d = JSON.parse(dimensionCanvas.dataset.chart);
    const lastValue = (values) => {
        const present = values.filter((v) => v !== null);
        return present.length ? present[present.length - 1] : 0;
    };
    const ranked = [...d.series].sort((a, b) => lastValue(b.values) - lastValue(a.values));
    const top = ranked.slice(0, TOP_GROUPS);
    const rest = ranked.slice(TOP_GROUPS);

    let datasets;
    if (d.indexed) {
        datasets = top.map((s) => {
            const values = s.values.map((v) => v ?? 0);
            const base = values.find((v) => v > 0) || null;
            return {
                label: s.name,
                data: base ? values.map((v) => Math.round((v / base) * 1000) / 10) : values.map(() => null),
                borderWidth: 2,
                tension: 0.2,
                pointRadius: 0,
                spanGaps: true,
            };
        });
    } else {
        datasets = top.map((s) => ({ label: s.name, data: s.values.map((v) => v ?? 0) }));
        if (rest.length) {
            const other = d.labels.map((_, i) => rest.reduce((sum, s) => sum + (s.values[i] ?? 0), 0));
            datasets.push({ label: t.other, data: other, toneKey: 'faint' });
        }
    }

    themedChart(dimensionCanvas, {
        type: d.indexed ? 'line' : 'bar',
        data: { labels: d.labels, datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: true, position: 'bottom', labels: { boxWidth: 12 } },
                tooltip: {
                    callbacks: {
                        label: (item) => `${item.dataset.label}: ${d.indexed ? (item.raw ?? '—') : fmt(item.raw)}`,
                    },
                },
            },
            scales: {
                x: { ...axisX, stacked: !d.indexed },
                y: { stacked: !d.indexed, beginAtZero: !d.indexed, ticks: { callback: d.indexed ? (v) => v : fmtTick } },
            },
        },
    });
}

// The trend tab's group picker: show the group as soon as one is picked.
document.querySelectorAll('select[data-autosubmit]').forEach((select) => {
    select.addEventListener('change', () => select.form?.requestSubmit());
});

// Groups > a group: filter the products to add as you type.
const pickerSearch = document.getElementById('ast-picker-search');
const pickerRows = document.querySelectorAll('#ast-picker-rows tbody tr[data-search]');
if (pickerSearch && pickerRows.length) {
    const status = document.getElementById('ast-picker-status');
    const filter = () => {
        const term = pickerSearch.value.trim().toLowerCase();
        let shown = 0;
        pickerRows.forEach((row) => {
            const match = !term || (row.dataset.search ?? '').includes(term);
            row.hidden = !match;
            if (match) shown++;
        });
        if (status) status.textContent = shown === pickerRows.length ? '' : `${shown} of ${pickerRows.length} shown`;
    };
    pickerSearch.addEventListener('input', filter);
}
