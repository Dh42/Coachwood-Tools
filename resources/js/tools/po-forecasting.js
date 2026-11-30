/*
 * PO Forecasting, ported from the old page's inline script. The behaviour
 * is the same:
 * - the status tiles filter the matrix; the search box narrows it by ASIN or SKU
 * - clicking an ASIN or its arrow loads that ASIN (?ajax=1) into a row under
 *   it, and updates the address so the page can be reloaded or shared
 * - each form in the open ASIN posts, and the ASIN is re-rendered from the
 *   response; the remove and clear buttons do the same
 * New here: forms post as JSON with validation messages shown as toasts,
 * and an open ASIN stays under its row when the table is sorted.
 *
 * Sorting and CSV export are <x-data-table>'s (resources/js/data-table.js).
 * Page data comes from <script type="application/json" id="po-forecasting-config">.
 */
const configEl = document.getElementById('po-forecasting-config');
if (configEl) {
    init(JSON.parse(configEl.textContent));
}

function format(template, values) {
    return Object.entries(values).reduce((text, [key, value]) => text.replaceAll(`:${key}`, value), template);
}

function init(config) {
    const { t } = config;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const wrapper = document.getElementById('fc-data-table');
    const tableWrap = wrapper?.querySelector('.table-wrap');
    const table = tableWrap?.querySelector('table');
    const tbody = table?.tBodies[0];
    if (!tbody) return;

    // The open ASIN keeps to the visible width of the table's scroll area,
    // so the wide month columns don't stretch it.
    const trackWidth = () => tableWrap.style.setProperty('--fc-wrap-width', `${tableWrap.clientWidth}px`);
    trackWidth();
    new ResizeObserver(trackWidth).observe(tableWrap);

    const asinRows = () => Array.from(tbody.querySelectorAll('tr[data-asin]'));
    const detailRow = () => document.getElementById('fc-detail-row');

    // ---- Filters: status tiles and search ----

    const tiles = Array.from(document.querySelectorAll('#fc-tallies [data-filter]'));
    const search = document.getElementById('fc-search');
    const rowsStatus = wrapper.querySelector('[data-rows-status]');
    let activeFilter = 'all';

    function applyFilters() {
        const term = (search?.value ?? '').trim().toLowerCase();
        const rows = asinRows();
        let shown = 0;
        rows.forEach((row) => {
            const matchesStatus = activeFilter === 'all' || row.dataset.status === activeFilter;
            const matchesTerm = !term || row.dataset.asin.toLowerCase().includes(term) || (row.dataset.sku ?? '').toLowerCase().includes(term);
            row.hidden = !(matchesStatus && matchesTerm);
            if (!row.hidden) shown++;
        });
        const detail = detailRow();
        if (detail) detail.hidden = detail.previousElementSibling?.hidden ?? false;
        if (rowsStatus) {
            rowsStatus.textContent = shown === rows.length ? '' : format(t.rowsShown, { shown, total: rows.length });
        }
    }

    tiles.forEach((tile) => {
        tile.addEventListener('click', () => {
            activeFilter = tile.dataset.filter;
            tiles.forEach((other) => other.setAttribute('aria-pressed', String(other === tile)));
            applyFilters();
        });
    });
    search?.addEventListener('input', applyFilters);

    // data-table.js sorts every body row, the open ASIN's row included, and
    // exports every visible one. Hide the open ASIN during an export, and put
    // it back under its row after a sort.
    wrapper.addEventListener(
        'click',
        (event) => {
            const detail = detailRow();
            if (!detail || !event.target.closest('[data-table-csv]') || detail.hidden) return;
            detail.hidden = true;
            setTimeout(() => {
                detail.hidden = false;
            }, 0);
        },
        true,
    );
    wrapper.addEventListener('click', (event) => {
        const detail = detailRow();
        const selected = tbody.querySelector('tr[data-asin].is-selected');
        if (event.target.closest('.sort-btn') && detail && selected) selected.after(detail);
    });

    // ---- The open ASIN ----

    function setExpanded(row, expanded) {
        row.classList.toggle('is-selected', expanded);
        row.querySelectorAll('.fc-row-link[aria-expanded]').forEach((link) => link.setAttribute('aria-expanded', String(expanded)));
    }

    function closeDetail() {
        detailRow()?.remove();
        tbody.querySelectorAll('tr[data-asin].is-selected').forEach((row) => setExpanded(row, false));
    }

    // Just below the sticky header.
    function scrollToRow(row) {
        const header = table.tHead?.getBoundingClientRect().height ?? 0;
        const top = window.scrollY + row.getBoundingClientRect().top - header - 8;
        window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
        tableWrap.scrollLeft = 0;
    }

    function detailUrl(asin) {
        const url = new URL(config.indexUrl, location.origin);
        url.searchParams.set('asin', asin);
        url.searchParams.set('ajax', '1');
        return url;
    }

    async function loadDetail(asin, content) {
        const response = await fetch(detailUrl(asin), { headers: { Accept: 'text/html' } });
        if (!response.ok) throw new Error(String(response.status));
        content.innerHTML = await response.text();
    }

    async function openDetail(row) {
        closeDetail();
        setExpanded(row, true);

        const tr = document.createElement('tr');
        tr.id = 'fc-detail-row';
        tr.className = 'hover:bg-transparent';
        const cell = document.createElement('td');
        cell.colSpan = 100;
        cell.className = 'whitespace-normal bg-bg p-4';
        const content = document.createElement('div');
        content.id = 'fc-detail-content';
        content.className = 'sticky left-4 w-[calc(var(--fc-wrap-width,100%)-2rem)]';
        content.setAttribute('aria-busy', 'true');
        const loading = document.createElement('p');
        loading.className = 'muted';
        loading.textContent = t.loading;
        content.append(loading);
        cell.append(content);
        tr.append(cell);
        row.after(tr);

        try {
            await loadDetail(row.dataset.asin, content);
        } catch {
            loading.textContent = t.loadFailed;
        } finally {
            content.removeAttribute('aria-busy');
        }
        scrollToRow(row);
    }

    tbody.addEventListener('click', (event) => {
        const link = event.target.closest('.fc-row-link');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.button === 1) return;
        event.preventDefault();

        const row = link.closest('tr[data-asin]');
        if (row.classList.contains('is-selected')) {
            history.pushState({}, '', location.pathname);
            closeDetail();
            return;
        }
        history.pushState({}, '', link.href);
        openDetail(row);
    });

    // ---- Edits in the open ASIN ----

    async function post(url, payload) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            const message = Object.values(body.errors ?? {})[0]?.[0] ?? body.message;
            throw new Error(message || t.saveFailed);
        }
        const content = document.getElementById('fc-detail-content');
        if (content && body.html) content.innerHTML = body.html;
        return body;
    }

    tbody.addEventListener('submit', async (event) => {
        const form = event.target.closest('[data-fc-form]');
        if (!form) return;
        event.preventDefault();

        const url = config.forms[form.dataset.fcForm];
        if (!url) return;
        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');

        try {
            const payload = Object.fromEntries(new FormData(form));
            payload.asin = form.dataset.asin;
            const body = await post(url, payload);
            window.toast?.(format(t.saved, { asin: body.asin }), 'good');
        } catch (error) {
            window.toast?.(error.message || t.saveFailed, 'bad');
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    });

    tbody.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-fc-remove]');
        if (!button) return;
        event.preventDefault();
        button.disabled = true;

        try {
            const body = await post(button.dataset.fcRemove, {});
            window.toast?.(format(t.saved, { asin: body.asin }), 'good');
        } catch (error) {
            window.toast?.(error.message || t.saveFailed, 'bad');
            button.disabled = false;
        }
    });

    // ---- Back, forward and a shared address ----

    function openFromAddress() {
        const asin = new URLSearchParams(location.search).get('asin');
        const row = asin ? asinRows().find((r) => r.dataset.asin === asin) : null;
        if (row) {
            openDetail(row);
        } else {
            closeDetail();
        }
    }

    window.addEventListener('popstate', openFromAddress);
    openFromAddress();
}
