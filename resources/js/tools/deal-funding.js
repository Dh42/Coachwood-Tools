/*
 * Amazon ASP & Deal Funding, ported from the old page's inline scripts. The
 * behaviour is the same:
 * - the window and "discount off" selectors submit the form when changed
 * - the event estimate in each tier cell (funding per unit × average daily
 *   units × event length × sales lift) updates as the length and lift change
 * - a product's arrow opens its units by price band and by week under its
 *   row; the old page used a Bootstrap collapse row, here the row is cloned
 *   from its <template id="df-detail-{asin}">
 * The tour is <x-tour-button>'s (resources/js/tour.js).
 *
 * Sorting and filtering are <x-data-table>'s (resources/js/data-table.js),
 * which moves and hides every body row, an open detail row included. So an
 * open detail goes back under its product after a sort and follows its
 * product's visibility after a filter.
 */

// ---- Window and reference: submit on change ----

document.querySelectorAll('#df-options-form [data-autosubmit]').forEach((input) => {
    input.addEventListener('change', () => input.form?.requestSubmit());
});

// ---- Event estimate ----

const daysInput = document.getElementById('df-event-days');
const liftInput = document.getElementById('df-event-lift');

if (daysInput && liftInput) {
    const currency = new Intl.NumberFormat('en-CA', { style: 'currency', currency: 'CAD', maximumFractionDigits: 0 });

    const updateEstimates = () => {
        const days = parseFloat(daysInput.value) || 0;
        const lift = parseFloat(liftInput.value) || 0;
        document.querySelectorAll('tr[data-daily-units]').forEach((tr) => {
            const units = parseFloat(tr.dataset.dailyUnits) * days * lift;
            tr.querySelectorAll('.df-event-total').forEach((el) => {
                const total = parseFloat(el.dataset.funding) * units;
                el.textContent = units > 0 ? `≈ ${currency.format(total)} / ${Math.round(units).toLocaleString()} units` : '';
            });
        });
    };

    daysInput.addEventListener('input', updateEstimates);
    liftInput.addEventListener('input', updateEstimates);
    updateEstimates();
}

// ---- Week detail under a product ----

const wrapper = document.getElementById('df-table');
const tableWrap = wrapper?.querySelector('.table-wrap');
const tbody = tableWrap?.querySelector('table')?.tBodies[0];

if (tbody) {
    // The detail keeps to the visible width of the table's scroll area, so
    // it stays in view however far the wide table is scrolled.
    const trackWidth = () => tableWrap.style.setProperty('--df-wrap-width', `${tableWrap.clientWidth}px`);
    trackWidth();
    new ResizeObserver(trackWidth).observe(tableWrap);

    const detailFor = (asin) => tbody.querySelector(`tr[data-df-detail="${CSS.escape(asin)}"]`);
    const productRow = (asin) => tbody.querySelector(`tr[data-asin="${CSS.escape(asin)}"]`);

    function open(button) {
        const asin = button.dataset.dfExpand;
        const template = document.getElementById(`df-detail-${asin}`);
        if (!template) return;

        const tr = document.createElement('tr');
        tr.dataset.dfDetail = asin;
        tr.id = `df-detail-row-${asin}`;
        tr.className = 'hover:bg-transparent';
        const cell = document.createElement('td');
        cell.colSpan = 100;
        cell.className = 'whitespace-normal bg-bg p-4';
        const content = document.createElement('div');
        content.className = 'sticky left-4';
        content.style.width = 'calc(var(--df-wrap-width, 100%) - 2rem)';
        content.append(template.content.cloneNode(true));
        cell.append(content);
        tr.append(cell);
        button.closest('tr').after(tr);

        button.setAttribute('aria-expanded', 'true');
        button.setAttribute('aria-controls', tr.id);
    }

    function close(button) {
        detailFor(button.dataset.dfExpand)?.remove();
        button.setAttribute('aria-expanded', 'false');
        button.removeAttribute('aria-controls');
    }

    tbody.addEventListener('click', (event) => {
        const button = event.target.closest('[data-df-expand]');
        if (!button) return;
        if (button.getAttribute('aria-expanded') === 'true') {
            close(button);
        } else {
            open(button);
        }
    });

    const openDetails = () => Array.from(tbody.querySelectorAll('tr[data-df-detail]'));

    // After a sort: each open detail back under its product.
    wrapper.addEventListener('click', (event) => {
        if (!event.target.closest('.sort-btn')) return;
        openDetails().forEach((detail) => productRow(detail.dataset.dfDetail)?.after(detail));
    });

    // After a filter: each open detail shown only with its product.
    wrapper.addEventListener('input', (event) => {
        if (!event.target.matches('[data-table-filter]')) return;
        openDetails().forEach((detail) => {
            detail.hidden = productRow(detail.dataset.dfDetail)?.hidden ?? true;
        });
    });
}
