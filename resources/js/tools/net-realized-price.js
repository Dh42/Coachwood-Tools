/*
 * Net Realized Price, ported from the old page's inline scripts.
 * - Overview: the inline "Our COGS" editor. The pencil swaps the cell for an
 *   input; Enter or the check saves it as JSON, Esc or the cross cancels. The
 *   page reloads after a save so the ⚠ flags and below-COGS counts are worked
 *   out again on the server, not in two places.
 * - Bulk buy calculator: picking a product submits the form so its cost is
 *   filled in. The unit cost is cleared first, because the server only fills
 *   it in when it is blank.
 * The date presets are plain links rendered by the view, and the tour is
 * <x-tour-button>'s, so neither needs a script here.
 *
 * Page text comes from <script type="application/json" id="nrp-config">.
 */
const configEl = document.getElementById('nrp-config');
const config = configEl ? JSON.parse(configEl.textContent) : { t: {} };
const { t } = config;
const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

function format(template, values) {
    return Object.entries(values).reduce((text, [key, value]) => text.replaceAll(`:${key}`, value), template ?? '');
}

function openCogsEditor(cell) {
    const view = cell.querySelector('.nrp-cogs-view');
    if (!view || cell.querySelector('form')) return;

    const template = document.getElementById('nrp-cogs-editor');
    const form = template?.content.firstElementChild?.cloneNode(true);
    if (!form) return;
    const input = form.querySelector('input');
    const save = form.querySelector('[type="submit"]');
    const cancel = form.querySelector('[data-cancel]');
    input.value = cell.dataset.cogs ?? '';
    input.setAttribute('aria-label', format(t.cogsLabel, { asin: cell.dataset.asin ?? '' }));

    const close = () => {
        form.remove();
        view.hidden = false;
        view.querySelector('.nrp-cogs-edit')?.focus();
    };
    cancel.addEventListener('click', close);
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') close();
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const controls = [input, save, cancel];
        controls.forEach((el) => {
            el.disabled = true;
        });
        form.setAttribute('aria-busy', 'true');

        let message = t.saveFailed;
        try {
            const response = await fetch(cell.dataset.url, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({ cogs: input.value === '' ? null : input.value }),
            });
            if (response.ok) {
                window.location.reload();
                return;
            }
            const body = await response.json().catch(() => ({}));
            message = Object.values(body.errors ?? {})[0]?.[0] ?? body.message ?? message;
        } catch {
            // Network failure: keep the generic message.
        }

        controls.forEach((el) => {
            el.disabled = false;
        });
        form.removeAttribute('aria-busy');
        input.setAttribute('aria-invalid', 'true');
        input.title = message;
        window.toast?.(message, 'bad');
        input.focus();
    });

    view.hidden = true;
    cell.append(form);
    input.focus();
    input.select();
}

// Delegated, so it still works after <x-data-table> re-orders the rows.
document.addEventListener('click', (event) => {
    const button = event.target.closest('.nrp-cogs-edit');
    if (!button) return;
    const cell = button.closest('.nrp-cogs-cell');
    if (cell) openCogsEditor(cell);
});

const productPicker = document.querySelector('[data-nrp-autosubmit]');
productPicker?.addEventListener('change', () => {
    const unitCost = productPicker.form?.elements.namedItem('calc_unit_cost');
    if (unitCost && productPicker.value !== '') unitCost.value = '';
    productPicker.form?.requestSubmit();
});
