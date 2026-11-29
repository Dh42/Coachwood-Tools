/*
 * PO Stats page: the two weekly charts (units accepted, dollars sent).
 * Ported from the old page's inline script. The charts use the shared chart
 * theme (resources/js/chart-theme.js), which recolours them in place when the
 * theme changes; they are never destroyed and recreated. The date presets are
 * plain links rendered by the view, so no script is needed for them.
 *
 * Data comes from <script type="application/json" id="po-stats-data">:
 * { labels: ['2026-03-02', ...], units: [...], dollars: [...] }, one entry per
 * week (Monday of the delivery window start).
 */
import { themedChart } from '../chart-theme';

const dataEl = document.getElementById('po-stats-data');
const DATA = dataEl ? JSON.parse(dataEl.textContent) : null;

if (DATA && DATA.labels.length) {
    const weekLabel = (iso) => new Date(`${iso}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    const dollars = (v, digits = 0) => `$${Number(v).toLocaleString(undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits })}`;

    function weeklyChart(id, values, format) {
        const el = document.getElementById(id);
        if (!el) return null;

        return themedChart(el, {
            type: 'line',
            data: {
                labels: DATA.labels,
                datasets: [{ data: values, borderWidth: 2, tension: 0.2, pointRadius: values.length > 26 ? 0 : 2, fill: false }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            title: (items) => `Week of ${weekLabel(DATA.labels[items[0].dataIndex])}`,
                            label: (item) => format.tooltip(item.parsed.y),
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: {
                            maxTicksLimit: 8,
                            maxRotation: 0,
                            callback(value) {
                                return weekLabel(this.getLabelForValue(value));
                            },
                        },
                    },
                    y: {
                        beginAtZero: true,
                        ticks: { callback: (v) => format.axis(v) },
                    },
                },
            },
        });
    }

    weeklyChart('po-stats-units-chart', DATA.units, {
        axis: (v) => Number(v).toLocaleString(),
        tooltip: (v) => `${Number(v).toLocaleString()} units`,
    });
    weeklyChart('po-stats-dollars-chart', DATA.dollars, {
        axis: (v) => dollars(v),
        tooltip: (v) => dollars(v, 2),
    });
}
