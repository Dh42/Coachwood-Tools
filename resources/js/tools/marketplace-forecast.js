/*
 * Marketplace Forecast's Sales-In tab, ported from the old page's inline
 * script. The behaviour is the same:
 * - clicking an ASIN or its arrow loads its detail (?ajax=1) into a row under
 *   it, and updates the address so the page can be reloaded or shared
 * - the adjustment and ramp forms, and their remove buttons, post and swap in
 *   the re-rendered detail
 * New here: the row's month cells update after a change (the page reloads if
 * a ramp added or removed a month column), the search box narrows the rows,
 * an open row stays under its row when the table is sorted, and success and
 * failure show as toasts.
 *
 * Sorting is <x-data-table>'s (resources/js/data-table.js). Page data comes
 * from <script type="application/json" id="marketplace-forecast-config">.
 */
const configEl = document.getElementById('marketplace-forecast-config');
if (configEl) {
    init(JSON.parse(configEl.textContent));
}

function format(template, values) {
    return Object.entries(values).reduce((text, [key, value]) => text.replaceAll(`:${key}`, value), template);
}

function init(config) {
    const { t } = config;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const wrapper = document.getElementById('mkt-salesin-data-table');
    const tableWrap = wrapper?.querySelector('.table-wrap');
    const table = tableWrap?.querySelector('table');
    const tbody = table?.tBodies[0];
    if (!tbody) return;

    const asinRows = () => Array.from(tbody.querySelectorAll('tr[data-asin]'));
    const detailRow = () => document.getElementById('mkt-detail-row');
    const findRow = (asin) => asinRows().find((r) => r.dataset.asin === asin);

    // The open detail keeps to the visible width of the table's scroll area.
    const trackWidth = () => tableWrap.style.setProperty('--mkt-wrap-width', `${tableWrap.clientWidth}px`);
    trackWidth();
    new ResizeObserver(trackWidth).observe(tableWrap);

    // ---- Search ----

    const search = document.getElementById('mkt-salesin-search');
    const rowsStatus = wrapper.querySelector('[data-rows-status]');

    function applySearch() {
        const term = (search?.value ?? '').trim().toLowerCase();
        const rows = asinRows();
        let shown = 0;
        rows.forEach((row) => {
            const visible = !term || row.cells[0].textContent.toLowerCase().includes(term);
            row.hidden = !visible;
            if (visible) shown++;
        });
        const detail = detailRow();
        if (detail) detail.hidden = detail.previousElementSibling?.hidden ?? false;
        if (rowsStatus) rowsStatus.textContent = shown === rows.length ? '' : format(t.rowsShown, { shown, total: rows.length });
    }
    search?.addEventListener('input', applySearch);

    // data-table.js sorts every body row, the open detail included: put it
    // back under its row.
    wrapper.addEventListener('click', (event) => {
        const detail = detailRow();
        const selected = tbody.querySelector('tr[data-asin].is-selected');
        if (event.target.closest('.sort-btn') && detail && selected) selected.after(detail);
    });

    // ---- The open ASIN ----

    function setExpanded(row, expanded) {
        row.classList.toggle('is-selected', expanded);
        row.querySelectorAll('.mkt-row-link[aria-expanded]').forEach((link) => link.setAttribute('aria-expanded', String(expanded)));
    }

    function closeDetail() {
        detailRow()?.remove();
        tbody.querySelectorAll('tr[data-asin].is-selected').forEach((row) => setExpanded(row, false));
    }

    function detailUrl(asin) {
        const url = new URL(config.indexUrl, location.origin);
        url.searchParams.set('tab', 'sales_in');
        url.searchParams.set('asin', asin);
        url.searchParams.set('ajax', '1');
        return url;
    }

    function pageUrl(asin) {
        const url = new URL(config.indexUrl, location.origin);
        url.searchParams.set('tab', 'sales_in');
        if (asin) url.searchParams.set('asin', asin);
        return url;
    }

    function detailContent() {
        return document.getElementById('mkt-detail-content');
    }

    async function openDetail(row) {
        closeDetail();
        setExpanded(row, true);

        const tr = document.createElement('tr');
        tr.id = 'mkt-detail-row';
        tr.className = 'hover:bg-transparent';
        const cell = document.createElement('td');
        cell.colSpan = 100;
        cell.className = 'whitespace-normal bg-bg p-4';
        const content = document.createElement('div');
        content.id = 'mkt-detail-content';
        content.className = 'sticky left-4 w-[calc(var(--mkt-wrap-width,100%)-2rem)]';
        content.setAttribute('aria-busy', 'true');
        const loading = document.createElement('p');
        loading.className = 'muted';
        loading.textContent = t.loading;
        content.append(loading);
        cell.append(content);
        tr.append(cell);
        row.after(tr);

        try {
            const response = await fetch(detailUrl(row.dataset.asin), { headers: { Accept: 'text/html' } });
            if (!response.ok) throw new Error(String(response.status));
            content.innerHTML = await response.text();
        } catch {
            loading.textContent = t.loadFailed;
        } finally {
            content.removeAttribute('aria-busy');
        }
    }

    tbody.addEventListener('click', (event) => {
        const link = event.target.closest('.mkt-row-link');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.button === 1) return;
        event.preventDefault();

        const row = link.closest('tr[data-asin]');
        if (row.classList.contains('is-selected')) {
            history.pushState({}, '', pageUrl(null));
            closeDetail();
            return;
        }
        history.pushState({}, '', pageUrl(row.dataset.asin));
        openDetail(row);
    });

    // ---- Adjustments and ramps ----

    function sameMonths(keys) {
        return JSON.stringify(keys ?? []) === JSON.stringify(config.monthKeys ?? []);
    }

    // Swap in the re-rendered detail and row. A ramp can add or drop a month
    // column, which only a reload can show.
    function applyResult(body) {
        if (!sameMonths(body.month_keys)) {
            window.toast?.(t.monthsChanged, 'info');
            location.assign(pageUrl(body.asin));
            return;
        }
        const content = detailContent();
        if (content) content.innerHTML = body.html;
        const row = findRow(body.asin);
        if (row && body.row_html) {
            const holder = document.createElement('tbody');
            holder.innerHTML = body.row_html.trim();
            const fresh = holder.querySelector('tr[data-asin]');
            if (fresh) {
                fresh.hidden = row.hidden;
                row.replaceWith(fresh);
            }
        }
        if (body.message) window.toast?.(body.message, 'good');
    }

    async function post(url, data) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            body: data,
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            const message = Object.values(body.errors ?? {})[0]?.[0] ?? body.message;
            throw new Error(message || t.saveFailed);
        }
        return body;
    }

    tbody.addEventListener('submit', async (event) => {
        const form = event.target.closest('[data-mkt-form]');
        if (!form) return;
        event.preventDefault();

        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        const url = form.dataset.mktForm === 'ramp' ? config.rampUrl : config.adjustmentUrl;

        try {
            applyResult(await post(url, new FormData(form)));
        } catch (error) {
            window.toast?.(error.message || t.saveFailed, 'bad');
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    });

    tbody.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-mkt-remove]');
        if (!button) return;
        event.preventDefault();
        button.disabled = true;

        try {
            applyResult(await post(button.dataset.mktRemove, new FormData()));
        } catch (error) {
            window.toast?.(error.message || t.saveFailed, 'bad');
            button.disabled = false;
        }
    });

    // ---- Back, forward and a shared address ----

    function openFromAddress() {
        const asin = new URLSearchParams(location.search).get('asin');
        const row = asin ? findRow(asin) : null;
        if (row) {
            openDetail(row);
        } else {
            closeDetail();
        }
    }

    window.addEventListener('popstate', openFromAddress);
    openFromAddress();
}
