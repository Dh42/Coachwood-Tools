/*
 * PO Checker, ported from the old page's inline script. The behaviour is the same:
 * - Check Cin7 stock runs over the import's SKUs in batches of 5, swapping in
 *   each SKU card as it comes back. A SKU whose Cin7 call failed is listed
 *   for a retry with that card's Re-check; the rest of the batch carries on.
 * - Re-check re-runs one SKU, with the Cin7 SKU override typed on its card.
 * - Accepted quantities (and Cin7 SKU overrides) autosave 600 ms after the
 *   last change.
 * - The over-forecast badges and the over-forecast list are recomputed in the
 *   browser as quantities change; Copy puts the list on the clipboard as
 *   tab-separated rows for a spreadsheet.
 * - An internal supply cap shares a lower total out over the PO lines by the
 *   largest-remainder method Cin7StockService::distributeStock() uses.
 * - Details shows or hides a card's batches and lines.
 *
 * Cards are matched by their data-sku (the exact SKU), never a slug of it:
 * a slug made in the browser didn't always agree with the server's
 * Str::slug(), and a re-check then appended a duplicate card.
 *
 * Page data comes from <script type="application/json" id="po-checker-config">.
 */
const configEl = document.getElementById('po-checker-config');
if (configEl) {
    init(JSON.parse(configEl.textContent));
}

function format(template, values) {
    return Object.entries(values).reduce((text, [key, value]) => text.replaceAll(`:${key}`, value), template);
}

function init(config) {
    const { t } = config;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const cardsWrap = document.getElementById('sku-cards');
    if (!cardsWrap) return;

    function post(url, params) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(params),
        });
    }

    function findCard(sku) {
        return cardsWrap.querySelector(`.sku-card[data-sku="${CSS.escape(sku)}"]`);
    }

    function replaceCard(sku, html) {
        const existing = findCard(sku);
        const holder = document.createElement('div');
        holder.innerHTML = html.trim();
        const fresh = holder.firstElementChild;
        if (!fresh) return;
        if (existing) {
            existing.replaceWith(fresh);
        } else {
            cardsWrap.appendChild(fresh);
        }
        updateForecastBanner();
    }

    // ---- Over forecast ----

    const banner = document.getElementById('over-forecast-banner');
    const bannerList = document.getElementById('over-forecast-list');
    let overTsv = '';

    function setForecastBadge(badge, isOver) {
        badge.classList.toggle('tone-bad', isOver);
        badge.classList.toggle('tone-good', !isOver);
        const text = badge.querySelector('.forecast-status-text');
        if (text) text.textContent = isOver ? t.overForecast : t.forecastOk;
        badge.querySelector('path')?.setAttribute('d', isOver ? config.icons.bad : config.icons.good);
    }

    // new_fcst and existing_sum don't change as quantities are edited, only
    // the running total, so this needs no round trip.
    function updateForecastBanner() {
        const overRows = [];
        cardsWrap.querySelectorAll('.sku-card[data-new-fcst]').forEach((card) => {
            const newFcst = parseFloat(card.dataset.newFcst);
            const existingSum = parseFloat(card.dataset.existingSum);
            let accepted = 0;
            card.querySelectorAll('.accepted-qty-input').forEach((input) => {
                accepted += parseInt(input.value, 10) || 0;
            });
            const total = existingSum + accepted;
            const isOver = newFcst > 0 && total > newFcst;

            const badge = card.querySelector('.forecast-status-badge');
            if (badge) setForecastBadge(badge, isOver);

            // Only SKUs this PO adds to: one already over from earlier orders,
            // untouched by this PO, isn't this PO's to report.
            if (isOver && accepted > 0) {
                overRows.push({
                    sku: card.dataset.sku,
                    product: card.querySelector('.sku-product-name')?.textContent.trim() ?? '',
                    forecast: newFcst,
                    already: existingSum,
                    adds: accepted,
                    total,
                    over: total - newFcst,
                });
            }
        });

        if (!banner) return;
        banner.hidden = overRows.length === 0;
        bannerList.replaceChildren(
            ...overRows.map((row) => {
                const item = document.createElement('li');
                item.textContent = format(t.overRow, { sku: row.sku, total: row.total, forecast: row.forecast, over: row.over });
                return item;
            }),
        );
        overTsv = [t.tsvHeader, ...overRows.map((r) => [r.sku, r.product, r.forecast, r.already, r.adds, r.total, r.over])]
            .map((cells) => cells.map((cell) => String(cell).replace(/[\t\r\n]+/g, ' ')).join('\t'))
            .join('\n');
    }

    document.getElementById('copy-over-forecast-btn')?.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(overTsv);
            window.toast?.(t.copied, 'good');
        } catch {
            window.toast?.(t.copyFailed, 'bad');
        }
    });

    // ---- Autosave ----

    const autosaveIndicator = document.getElementById('autosave-indicator');
    let saveTimer = null;
    let hideTimer = null;

    function scheduleSave() {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(saveNow, 600);
    }

    async function saveNow() {
        const accepted = {};
        cardsWrap.querySelectorAll('.accepted-qty-input').forEach((input) => {
            const sku = input.dataset.sku;
            accepted[sku] = accepted[sku] || {};
            accepted[sku][input.dataset.index] = input.value;
        });
        const skuOverride = {};
        cardsWrap.querySelectorAll('.sku-card').forEach((card) => {
            skuOverride[card.dataset.sku] = card.querySelector('.cin7-sku-input')?.value ?? '';
        });

        let ok = false;
        try {
            const response = await post(config.saveUrl, {
                import_id: config.importId,
                accepted: JSON.stringify(accepted),
                sku_override: JSON.stringify(skuOverride),
            });
            ok = response.ok;
        } catch {
            ok = false;
        }

        if (!autosaveIndicator) return;
        clearTimeout(hideTimer);
        autosaveIndicator.hidden = false;
        autosaveIndicator.textContent = ok ? t.saved : t.saveFailed;
        autosaveIndicator.classList.toggle('tone-text-bad', !ok);
        hideTimer = setTimeout(() => {
            autosaveIndicator.hidden = true;
        }, ok ? 1500 : 4000);
    }

    cardsWrap.addEventListener('input', (event) => {
        if (event.target.classList.contains('accepted-qty-input')) {
            scheduleSave();
            updateForecastBanner();
        }
    });

    cardsWrap.addEventListener('change', (event) => {
        if (event.target.classList.contains('cin7-sku-input')) {
            scheduleSave();
        }
    });

    // ---- Re-check one SKU ----

    cardsWrap.addEventListener('click', async (event) => {
        const button = event.target.closest('.refresh-sku-btn');
        if (!button) return;
        const card = button.closest('.sku-card');
        const sku = card.dataset.sku;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');

        try {
            const response = await post(config.refreshSkuUrl, {
                import_id: config.importId,
                amazon_sku: sku,
                cin7_sku: card.querySelector('.cin7-sku-input')?.value ?? '',
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !data.html) {
                throw new Error(data.error || format(t.httpError, { status: response.status }));
            }
            replaceCard(sku, data.html);
        } catch (error) {
            window.toast?.(format(t.refreshFailed, { sku, message: error.message }), 'bad');
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    });

    // ---- Internal supply cap ----

    // Mirrors Cin7StockService::distributeStock(): proportional shares,
    // floored, with the remainder going to the largest fractions.
    function distributeQty(poQtys, fill) {
        const totalQty = poQtys.reduce((a, b) => a + b, 0);
        if (totalQty === 0 || fill <= 0) {
            return poQtys.map(() => 0);
        }
        const capped = Math.min(fill, totalQty);
        const exact = poQtys.map((q) => (q * capped) / totalQty);
        const floored = exact.map(Math.floor);
        const fractional = exact.map((e, i) => e - floored[i]);
        let remainder = Math.round(capped - floored.reduce((a, b) => a + b, 0));
        fractional
            .map((f, i) => [f, i])
            .sort((a, b) => b[0] - a[0])
            .forEach(([, i]) => {
                if (remainder <= 0) return;
                floored[i]++;
                remainder--;
            });
        return floored;
    }

    // A real input event, so autosave and the forecast check run as for typing.
    function setAcceptedQtys(card, newQtys) {
        card.querySelectorAll('.accepted-qty-input').forEach((input, i) => {
            input.value = newQtys[i] ?? 0;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }

    cardsWrap.addEventListener('click', (event) => {
        const applyButton = event.target.closest('.apply-cap-btn');
        const clearButton = event.target.closest('.clear-cap-btn');
        if (!applyButton && !clearButton) return;

        const card = event.target.closest('.sku-card');
        const poQtys = JSON.parse(card.dataset.poQtys || '[]');
        const capInput = card.querySelector('.supply-cap-input');
        const appliedBadge = card.querySelector('.cap-applied-badge');

        if (applyButton) {
            const cap = parseInt(capInput.value, 10);
            if (Number.isNaN(cap) || cap < 0) {
                capInput.focus();
                return;
            }
            setAcceptedQtys(card, distributeQty(poQtys, cap));
            capInput.dataset.applied = '';
            if (appliedBadge) appliedBadge.hidden = false;
        } else {
            capInput.value = '';
            delete capInput.dataset.applied;
            if (appliedBadge) appliedBadge.hidden = true;
            setAcceptedQtys(card, distributeQty(poQtys, parseFloat(card.dataset.eligibleStock || '0')));
        }
    });

    // ---- Details ----

    cardsWrap.addEventListener('click', (event) => {
        const toggle = event.target.closest('.sku-collapse-toggle');
        if (!toggle) return;
        const detail = toggle.closest('.sku-card')?.querySelector('[data-sku-detail]');
        if (!detail) return;
        const expand = toggle.getAttribute('aria-expanded') !== 'true';
        detail.hidden = !expand;
        detail.classList.toggle('show', expand);
        toggle.setAttribute('aria-expanded', String(expand));
    });

    // ---- Check Cin7 stock ----

    const checkButton = document.getElementById('check-stock-btn');
    if (checkButton) {
        const progressWrap = document.getElementById('check-progress-wrap');
        const progressBar = document.getElementById('check-progress-bar');
        const progressCount = document.getElementById('check-progress-count');
        const resultNotice = document.getElementById('check-result-notice');
        const resultText = document.getElementById('check-result-text');

        function showResult(message, tone) {
            resultNotice.style.setProperty('--tone', `var(--${tone})`);
            resultNotice.setAttribute('role', tone === 'bad' ? 'alert' : 'status');
            resultText.textContent = message;
            resultNotice.hidden = false;
        }

        // Every failure path ends with a message and the button back on: the
        // old page's loop had no error handling, so one failed batch froze the
        // bar with the button stuck off, which looked exactly like a hang.
        checkButton.addEventListener('click', async () => {
            progressWrap.hidden = false;
            progressBar.value = 0;
            progressCount.textContent = '';
            resultNotice.hidden = true;
            checkButton.disabled = true;
            checkButton.setAttribute('aria-busy', 'true');
            const failedSkus = [];

            try {
                let offset = 0;
                let done = false;
                while (!done) {
                    const response = await post(config.checkBatchUrl, { import_id: config.importId, offset, batch: 5 });
                    if (!response.ok) {
                        throw new Error(format(t.httpError, { status: response.status }));
                    }
                    const data = await response.json();
                    offset = data.nextOffset;
                    done = data.done || data.processed === 0;

                    (data.skus ?? []).forEach((entry) => replaceCard(String(entry.sku), entry.html));
                    (data.failed ?? []).forEach((sku) => failedSkus.push(String(sku)));

                    const shown = Math.min(offset, data.total);
                    progressBar.value = Math.round((shown / Math.max(1, data.total)) * 100);
                    progressCount.textContent = `${shown} / ${data.total}`;
                }

                if (failedSkus.length) {
                    showResult(format(t.checkSomeFailed, { n: failedSkus.length, skus: failedSkus.join(', ') }), 'warn');
                }
            } catch (error) {
                showResult(format(t.checkFailed, { message: error.message }), 'bad');
            } finally {
                progressWrap.hidden = true;
                checkButton.disabled = false;
                checkButton.removeAttribute('aria-busy');
            }
        });
    }

    updateForecastBanner();
}
