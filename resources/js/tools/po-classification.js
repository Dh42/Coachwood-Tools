/*
 * PO Classification, ported from the old page's inline script. The
 * behaviour is the same:
 * - the count tiles filter the table by type, or to POs that need review;
 *   the search box narrows it by PO number
 * - clicking a PO number or its arrow loads that PO (?ajax=1) into a row
 *   under it, and updates the address so the page can be reloaded or shared
 * - the override form posts as JSON and swaps in the re-rendered PO
 * New here: after an override the row's badges and the counts update, and
 * an open PO stays under its row when the table is sorted.
 *
 * Sorting and CSV export are <x-data-table>'s (resources/js/data-table.js).
 * Page data comes from <script type="application/json" id="po-classification-config">.
 */
const configEl = document.getElementById('po-classification-config');
if (configEl) {
    init(JSON.parse(configEl.textContent));
}

function format(template, values) {
    return Object.entries(values).reduce((text, [key, value]) => text.replaceAll(`:${key}`, value), template);
}

function init(config) {
    const { t } = config;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const wrapper = document.getElementById('poc-data-table');
    const tableWrap = wrapper?.querySelector('.table-wrap');
    const table = tableWrap?.querySelector('table');
    const tbody = table?.tBodies[0];
    if (!tbody) return;

    // The open PO keeps to the visible width of the table's scroll area, so
    // its own wide tables scroll inside it instead of widening the page.
    const trackWidth = () => tableWrap.style.setProperty('--poc-wrap-width', `${tableWrap.clientWidth}px`);
    trackWidth();
    new ResizeObserver(trackWidth).observe(tableWrap);

    const poRows = () => Array.from(tbody.querySelectorAll('tr[data-po]'));
    const detailRow = () => document.getElementById('poc-detail-row');

    // ---- Filters: count tiles and PO search ----

    const tiles = Array.from(document.querySelectorAll('#poc-tallies [data-filter]'));
    const search = document.getElementById('poc-search');
    const rowsStatus = wrapper.querySelector('[data-rows-status]');
    let activeFilter = 'all';

    function matchesFilter(row, filter) {
        if (filter === 'all') return true;
        if (filter === 'needs_review') return row.dataset.needsReview === '1';
        return row.dataset.type === filter;
    }

    function applyFilters() {
        const term = (search?.value ?? '').trim().toLowerCase();
        const rows = poRows();
        let shown = 0;
        rows.forEach((row) => {
            const visible = matchesFilter(row, activeFilter) && (!term || row.dataset.po.toLowerCase().includes(term));
            row.hidden = !visible;
            if (visible) shown++;
        });
        const detail = detailRow();
        if (detail) detail.hidden = detail.previousElementSibling?.hidden ?? false;
        if (rowsStatus) {
            rowsStatus.textContent = shown === rows.length ? '' : format(t.rowsShown, { shown, total: rows.length });
        }
    }

    function updateCounts() {
        const rows = poRows();
        tiles.forEach((tile) => {
            const count = rows.filter((row) => matchesFilter(row, tile.dataset.filter)).length;
            const value = tile.querySelector('[data-count]');
            if (value) value.textContent = count.toLocaleString();
        });
    }

    tiles.forEach((tile) => {
        tile.addEventListener('click', () => {
            activeFilter = tile.dataset.filter;
            tiles.forEach((other) => other.setAttribute('aria-pressed', String(other === tile)));
            applyFilters();
        });
    });
    search?.addEventListener('input', applyFilters);

    // data-table.js sorts every body row, the open PO's row included, and
    // exports every visible one. Hide the open PO during an export, and put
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
        const selected = tbody.querySelector('tr[data-po].is-selected');
        if (event.target.closest('.sort-btn') && detail && selected) selected.after(detail);
    });

    // ---- The open PO ----

    function setExpanded(row, expanded) {
        row.classList.toggle('is-selected', expanded);
        row.querySelectorAll('.poc-row-link[aria-expanded]').forEach((link) => link.setAttribute('aria-expanded', String(expanded)));
    }

    function closeDetail() {
        detailRow()?.remove();
        tbody.querySelectorAll('tr[data-po].is-selected').forEach((row) => setExpanded(row, false));
    }

    // Just below the sticky header.
    function scrollToRow(row) {
        const header = table.tHead?.getBoundingClientRect().height ?? 0;
        const top = window.scrollY + row.getBoundingClientRect().top - header - 8;
        window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
        tableWrap.scrollLeft = 0;
    }

    function detailUrl(po) {
        const url = new URL(config.indexUrl, location.origin);
        url.searchParams.set('po', po);
        url.searchParams.set('ajax', '1');
        return url;
    }

    async function openDetail(row) {
        closeDetail();
        setExpanded(row, true);

        const tr = document.createElement('tr');
        tr.id = 'poc-detail-row';
        tr.className = 'hover:bg-transparent';
        const cell = document.createElement('td');
        cell.colSpan = 100;
        cell.className = 'whitespace-normal bg-bg p-4';
        const content = document.createElement('div');
        content.id = 'poc-detail-content';
        content.className = 'sticky left-4 w-[calc(var(--poc-wrap-width,100%)-2rem)]';
        content.setAttribute('aria-busy', 'true');
        const loading = document.createElement('p');
        loading.className = 'muted';
        loading.textContent = t.loading;
        content.append(loading);
        cell.append(content);
        tr.append(cell);
        row.after(tr);

        try {
            const response = await fetch(detailUrl(row.dataset.po), { headers: { Accept: 'text/html' } });
            if (!response.ok) throw new Error(String(response.status));
            content.innerHTML = await response.text();
        } catch {
            loading.textContent = t.loadFailed;
        } finally {
            content.removeAttribute('aria-busy');
        }
        scrollToRow(row);
    }

    tbody.addEventListener('click', (event) => {
        const link = event.target.closest('.poc-row-link');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.button === 1) return;
        event.preventDefault();

        const row = link.closest('tr[data-po]');
        if (row.classList.contains('is-selected')) {
            history.pushState({}, '', location.pathname);
            closeDetail();
            return;
        }
        history.pushState({}, '', link.href);
        openDetail(row);
    });

    // ---- Overrides ----

    const badgeTemplate = document.getElementById('poc-badges');
    const needsReviewBadge = (cell) => cell.querySelector('.tone-bad');

    function badge(key) {
        return badgeTemplate?.content.querySelector(`[data-badge="${key}"]`)?.cloneNode(true) ?? null;
    }

    // The saved PO's data-* attributes say what the row should now show. Any
    // override, even one back to the computed type, clears "needs review".
    function updateRow(detail) {
        const row = poRows().find((r) => r.dataset.po === detail.dataset.po);
        if (!row) return;
        const type = detail.dataset.effectiveType;
        row.dataset.type = type;
        row.dataset.overridden = detail.dataset.overridden;
        if (detail.dataset.overridden === '1') row.dataset.needsReview = '0';

        const cell = row.querySelector('[data-type-cell]');
        const holder = cell?.firstElementChild;
        const typeBadge = badge(type);
        if (holder && typeBadge) {
            const keepNeedsReview = row.dataset.needsReview === '1' ? needsReviewBadge(holder) : null;
            holder.replaceChildren(typeBadge);
            if (row.dataset.overridden === '1') holder.append(badge('overridden'));
            if (keepNeedsReview) holder.append(keepNeedsReview);
            cell.dataset.value = typeBadge.textContent.trim();
        }
        updateCounts();
        applyFilters();
    }

    tbody.addEventListener('submit', async (event) => {
        const form = event.target.closest('[data-override-form]');
        if (!form) return;
        event.preventDefault();

        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        const data = new FormData(form);

        try {
            const response = await fetch(config.overrideUrl, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    po_number: form.dataset.po,
                    override_type: data.get('override_type') || null,
                    reason: data.get('reason'),
                }),
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) {
                const message = Object.values(body.errors ?? {})[0]?.[0] ?? body.message;
                throw new Error(message || t.saveFailed);
            }

            const content = document.getElementById('poc-detail-content');
            if (content) {
                content.innerHTML = body.html;
                const detail = content.querySelector('[data-po-detail]');
                if (detail) updateRow(detail);
            }
            window.toast?.(format(t.saved, { po: body.po_number }), 'good');
        } catch (error) {
            window.toast?.(error.message || t.saveFailed, 'bad');
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    });

    // ---- Back, forward and a shared address ----

    function openFromAddress() {
        const po = new URLSearchParams(location.search).get('po');
        const row = po ? poRows().find((r) => r.dataset.po === po) : null;
        if (row) {
            openDetail(row);
        } else {
            closeDetail();
        }
    }

    window.addEventListener('popstate', openFromAddress);
    openFromAddress();
}
