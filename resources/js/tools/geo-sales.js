/*
 * Geo Sales Intelligence. The old page's only inline script was its tour,
 * which is now <x-tour-button> (resources/js/tour.js): steps whose element
 * isn't on the current tab are skipped, as the old script did by hand.
 *
 * The old SKU and city tabs submitted the province picker with an inline
 * onchange; that is here. Each form keeps its Show button for when this
 * script hasn't loaded. Sorting, filtering and CSV export are
 * <x-data-table>'s (resources/js/data-table.js).
 */
document.querySelectorAll('[data-geo-autosubmit]').forEach((select) => {
    select.addEventListener('change', () => select.form?.requestSubmit());
});
