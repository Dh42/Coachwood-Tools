/*
 * Stock Forecast, ported from the old page's inline script. The behaviour is the same:
 * - The risk tiles filter the table to one status (now together with the
 *   text filter). Sorting, CSV export and "copy ASINs" are <x-data-table>'s
 *   (resources/js/data-table.js); the export and copy take only the rows
 *   left showing.
 * - Query Inventory runs the live Cin7 eligible-stock query in batches of 10
 *   over the latest run's products, filling each row's Eligible Stock cell as
 *   its batch comes back. Nothing is saved: the cells are empty again on the
 *   next page load, by design.
 *
 * New here: a failed batch ends with a message and the button back on, as
 * PO Checker's does, and the progress bar says how many products failed.
 *
 * Page data comes from <script type="application/json" id="stock-forecast-config">.
 */
const configEl = document.getElementById('stock-forecast-config');
if (configEl) {
    init(JSON.parse(configEl.textContent));
}

function format(template, values) {
    return Object.entries(values).reduce((text, [key, value]) => text.replaceAll(`:${key}`, value), template);
}

function init(config) {
    const { t } = config;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

    // ---- Risk tiles and text filter ----

    const wrapper = document.getElementById('stock-forecast-data-table');
    const tbody = wrapper?.querySelector('table')?.tBodies[0];
    if (tbody) {
        const tiles = Array.from(document.querySelectorAll('#sf-tally-tiles [data-risk-filter]'));
        const search = document.getElementById('sf-search');
        const status = wrapper.querySelector('[data-rows-status]');
        let activeRisk = 'all';

        const applyFilters = () => {
            const term = (search?.value ?? '').trim().toLowerCase();
            const rows = Array.from(tbody.rows);
            let shown = 0;
            rows.forEach((row) => {
                const visible = (activeRisk === 'all' || row.dataset.risk === activeRisk) && (!term || row.textContent.toLowerCase().includes(term));
                row.hidden = !visible;
                if (visible) shown++;
            });
            if (status) status.textContent = shown === rows.length ? '' : format(t.shown, { shown, total: rows.length });
        };

        tiles.forEach((tile) => {
            tile.addEventListener('click', () => {
                activeRisk = tile.dataset.riskFilter;
                tiles.forEach((other) => other.setAttribute('aria-pressed', String(other === tile)));
                applyFilters();
            });
        });
        search?.addEventListener('input', applyFilters);
    }

    // ---- Cin7 eligible stock ----

    const button = document.getElementById('query-inventory-btn');
    if (!button) return;

    const progressWrap = document.getElementById('query-progress');
    const progressBar = document.getElementById('query-progress-bar');
    const progressText = document.getElementById('query-progress-text');
    const resultNotice = document.getElementById('query-result-notice');
    const resultText = document.getElementById('query-result-text');

    function showResult(message, tone) {
        resultNotice.style.setProperty('--tone', `var(--${tone})`);
        resultNotice.setAttribute('role', tone === 'bad' ? 'alert' : 'status');
        resultText.textContent = message;
        resultNotice.hidden = false;
    }

    function renderEligibleCell(cell, r) {
        cell.replaceChildren();
        if (r.error) {
            const span = Object.assign(document.createElement('span'), { className: 'tone-text-bad', title: r.error, textContent: t.error });
            cell.dataset.value = '';
            cell.appendChild(span);
            return;
        }
        if (r.eligible_stock === null) {
            cell.dataset.value = '';
            cell.appendChild(Object.assign(document.createElement('span'), { className: 'faint', textContent: '—' }));
            return;
        }
        cell.dataset.value = String(r.eligible_stock);
        cell.appendChild(document.createTextNode(Number(r.eligible_stock).toLocaleString()));
        if (r.ineligible_stock > 0) {
            const note = Object.assign(document.createElement('div'), {
                className: 'muted text-xs',
                textContent: format(t.expiring, { n: Number(r.ineligible_stock).toLocaleString(), days: config.threshold }),
            });
            cell.appendChild(note);
        }
    }

    button.addEventListener('click', async () => {
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        resultNotice.hidden = true;
        progressWrap.hidden = false;
        progressBar.value = 0;
        progressText.textContent = '';

        let offset = 0;
        let checked = 0;
        let failed = 0;
        try {
            for (;;) {
                const response = await fetch(config.queryUrl, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ offset, batch: 10 }),
                });
                if (!response.ok) throw new Error(format(t.httpError, { status: response.status }));
                const data = await response.json();
                if (data.error) throw new Error(data.error);

                (data.results ?? []).forEach((r) => {
                    const cell = document.getElementById(`elig-${r.product_id}`);
                    if (cell) renderEligibleCell(cell, r);
                });
                offset = data.nextOffset;
                checked += data.checked;
                failed += data.failed;
                const shown = Math.min(offset, data.total);
                progressBar.value = data.total ? Math.round((shown / data.total) * 100) : 100;
                progressText.textContent = format(t.progress, { done: shown, total: data.total }) + (failed ? format(t.failedCount, { n: failed }) : '');
                if (data.done || data.processed === 0) break;
            }
            showResult(format(t.done, { checked, failed }), failed ? 'warn' : 'good');
        } catch (error) {
            showResult(format(t.stopped, { message: error.message }), 'bad');
        } finally {
            progressWrap.hidden = true;
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    });
}
