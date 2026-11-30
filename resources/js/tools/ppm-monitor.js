/*
 * Net PPM Monitor. The old page's only inline script was its tour, which is
 * now <x-tour-button> (resources/js/tour.js): steps whose element isn't on
 * the current tab are skipped, as the old script did by hand.
 *
 * New here, on the CRaP watchlist tab: the signal tiles filter the table to
 * the products a signal flags (each row lists its signals in data-flags),
 * together with the text filter. Sorting, CSV export and "copy ASINs" are
 * <x-data-table>'s (resources/js/data-table.js); the export and copy take
 * only the rows left showing.
 */
const wrapper = document.getElementById('ppm-watchlist-data-table');
const tbody = wrapper?.querySelector('table')?.tBodies[0];

if (tbody) {
    const tiles = Array.from(document.querySelectorAll('#ppm-watchlist-tallies [data-flag-filter]'));
    const search = document.getElementById('ppm-watchlist-search');
    const status = wrapper.querySelector('[data-rows-status]');
    let activeFlag = 'all';

    function applyFilters() {
        const term = (search?.value ?? '').trim().toLowerCase();
        const rows = Array.from(tbody.rows);
        let shown = 0;
        rows.forEach((row) => {
            const flags = (row.dataset.flags ?? '').split(' ');
            const visible = (activeFlag === 'all' || flags.includes(activeFlag)) && (!term || row.textContent.toLowerCase().includes(term));
            row.hidden = !visible;
            if (visible) shown++;
        });
        if (status) status.textContent = shown === rows.length ? '' : `${shown} of ${rows.length} products`;
    }

    tiles.forEach((tile) => {
        tile.addEventListener('click', () => {
            activeFlag = tile.dataset.flagFilter;
            tiles.forEach((other) => other.setAttribute('aria-pressed', String(other === tile)));
            applyFilters();
        });
    });
    search?.addEventListener('input', applyFilters);
}
