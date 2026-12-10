<?php

use App\Http\Controllers\Tools\AmazonSalesTracking\GroupManagementController;
use App\Http\Controllers\Tools\AmazonSalesTracking\ReportController as AmazonSalesReportController;
use App\Http\Controllers\Tools\AspTrackerController;
use App\Http\Controllers\Tools\CdqReportController;
use App\Http\Controllers\Tools\ControlCentreController;
use App\Http\Controllers\Tools\DataFoundation\CapabilityRegistryController;
use App\Http\Controllers\Tools\DataFoundation\CatalogReconciliationController;
use App\Http\Controllers\Tools\DataFoundation\DataReliabilityController;
use App\Http\Controllers\Tools\DealFundingController;
use App\Http\Controllers\Tools\DeductionsTrackerController;
use App\Http\Controllers\Tools\FeedbackController;
use App\Http\Controllers\Tools\ForecastAccuracyLabController;
use App\Http\Controllers\Tools\GeoSalesController;
use App\Http\Controllers\Tools\ImageManagerController;
use App\Http\Controllers\Tools\Listings\SellerListingController;
use App\Http\Controllers\Tools\Listings\VendorListingController;
use App\Http\Controllers\Tools\MarketplaceForecastController;
use App\Http\Controllers\Tools\NrpController;
use App\Http\Controllers\Tools\PoCheckerController;
use App\Http\Controllers\Tools\PoClassificationController;
use App\Http\Controllers\Tools\PoForecastController;
use App\Http\Controllers\Tools\PoStatsController;
use App\Http\Controllers\Tools\PpmController;
use App\Http\Controllers\Tools\PriceMonitor\AlertSettingsController as PriceMonitorAlertSettingsController;
use App\Http\Controllers\Tools\PriceMonitor\DashboardController as PriceMonitorDashboardController;
use App\Http\Controllers\Tools\PriceMonitor\PriceEventController;
use App\Http\Controllers\Tools\PriceMonitor\RetailerPriceController;
use App\Http\Controllers\Tools\PriceMonitor\TrendController as PriceMonitorTrendController;
use App\Http\Controllers\Tools\ProductController;
use App\Http\Controllers\Tools\StockForecastController;
use App\Http\Controllers\Tools\StockoutController;
use App\Http\Controllers\Tools\TeamAppStatsController;
use App\Http\Controllers\Tools\TeamSponsorshipController;
use App\Http\Controllers\Tools\WalmartUsAuditController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Tool pages, each behind its own `tool.<slug>` permission (admins pass
// every check). URLs and route names are the old app's.

Route::middleware(['auth', 'permission:tool.team-app-stats'])
    ->prefix('tools/team-app-stats')
    ->name('tools.team-app-stats.')
    ->group(function () {
        Route::get('/', [TeamAppStatsController::class, 'index'])->name('index');
        Route::get('/ga4-data', [TeamAppStatsController::class, 'ga4Data'])->name('ga4-data');
        Route::get('/ga4-realtime', [TeamAppStatsController::class, 'ga4Realtime'])->name('ga4-realtime');
        Route::get('/ga4-sponsor-data', [TeamAppStatsController::class, 'ga4SponsorData'])->name('ga4-sponsor-data');
        Route::get('/social/top-posts', [TeamAppStatsController::class, 'socialTopPosts'])->name('social.top-posts');
        Route::get('/social/top-followed', [TeamAppStatsController::class, 'socialTopFollowed'])->name('social.top-followed');
        Route::get('/social/history', [TeamAppStatsController::class, 'socialHistory'])->name('social.history');
    });

// Team Sponsorship and its Stats page are granted separately: Stats sits
// under the tool's URL but has its own permission.
Route::middleware(['auth', 'permission:tool.team-sponsorship'])
    ->prefix('tools/team-sponsorship')
    ->name('tools.team-sponsorship.')
    ->group(function () {
        Route::get('/', [TeamSponsorshipController::class, 'index'])->name('index');
        Route::post('/search', [TeamSponsorshipController::class, 'search'])->name('search');
        Route::post('/orders', [TeamSponsorshipController::class, 'storeOrder'])->name('orders.store');
    });

Route::middleware(['auth', 'permission:tool.team-sponsorship-stats'])
    ->prefix('tools/team-sponsorship/stats')
    ->name('tools.team-sponsorship.')
    ->group(function () {
        Route::get('/', [TeamSponsorshipController::class, 'stats'])->name('stats');
        Route::get('/export', [TeamSponsorshipController::class, 'exportStats'])->name('stats.export');
    });

Route::middleware(['auth', 'permission:tool.walmart-us-listing-auditor'])
    ->prefix('tools/walmart-us-listing-auditor')
    ->name('tools.walmart-us-listing-auditor.')
    ->group(function () {
        Route::get('/', [WalmartUsAuditController::class, 'index'])->name('index');
        Route::get('/{sku}', [WalmartUsAuditController::class, 'show'])->name('show');
    });

Route::middleware(['auth', 'permission:tool.us-product-reviews'])
    ->get('tools/us-product-reviews', [FeedbackController::class, 'index'])
    ->name('tools.us-product-reviews.index');

// Renamed from Stockout (decision D7). The old URL redirects, keeping any
// date range in the query string.
Route::middleware(['auth', 'permission:tool.biosteel-shopify-lost-sales'])
    ->get('tools/biosteel-shopify-lost-sales', [StockoutController::class, 'index'])
    ->name('tools.biosteel-shopify-lost-sales.index');

// The same page for each other store (config/stockout.php), under that
// store's own tool and permission.
foreach (config('stockout.stores', []) as $lostSalesStore => $lostSalesConfig) {
    Route::middleware(['auth', "permission:tool.{$lostSalesConfig['tool_slug']}"])
        ->get("tools/{$lostSalesConfig['tool_slug']}", [StockoutController::class, 'index'])
        ->defaults('store', $lostSalesStore)
        ->name("tools.{$lostSalesConfig['tool_slug']}.index");
}

Route::get('tools/stockout', fn (Request $request) => redirect()->route('tools.biosteel-shopify-lost-sales.index', $request->query(), 301))
    ->name('tools.stockout.redirect');

// Pricing Intelligence, rebuilt from the Amazon.ca Price Monitor (Phase 2,
// decision 2026-11-29). The old URLs redirect, keeping the query string. The
// products page stays in the old app until Phase 1, so /products redirects to
// the dashboard, which links to it.
Route::middleware(['auth', 'permission:tool.pricing-intelligence'])
    ->prefix('tools/pricing-intelligence')
    ->name('tools.pricing-intelligence.')
    ->group(function () {
        Route::get('/', [PriceMonitorDashboardController::class, 'index'])->name('index');
        Route::get('/export', [PriceMonitorDashboardController::class, 'export'])->name('export');

        Route::get('/events', [PriceEventController::class, 'index'])->name('events.index');
        Route::get('/products/{product}', [PriceEventController::class, 'timeline'])->name('timeline');

        // Retailer prices and matching (Phase 2 step 6).
        Route::get('/retailers', [RetailerPriceController::class, 'index'])->name('retailers.index');
        Route::post('/retailers/prices', [RetailerPriceController::class, 'storeEntry'])->name('retailers.prices.store');
        Route::post('/retailers/prices/import', [RetailerPriceController::class, 'importEntries'])->name('retailers.prices.import');
        Route::get('/retailers/prices/{observation}/evidence', [RetailerPriceController::class, 'evidence'])->whereNumber('observation')->name('retailers.prices.evidence');
        Route::post('/retailers/costco', [RetailerPriceController::class, 'saveCostco'])->name('retailers.costco.save');
        Route::post('/retailers/costco/import', [RetailerPriceController::class, 'importCostco'])->name('retailers.costco.import');
        Route::post('/retailers/matches', [RetailerPriceController::class, 'storeMatch'])->name('retailers.matches.store');
        Route::post('/retailers/matches/{match}/verify', [RetailerPriceController::class, 'verifyMatch'])->whereNumber('match')->name('retailers.matches.verify');
        Route::post('/retailers/matches/{match}/reject', [RetailerPriceController::class, 'rejectMatch'])->whereNumber('match')->name('retailers.matches.reject');
        Route::post('/retailers/matches/{match}/end', [RetailerPriceController::class, 'endMatch'])->whereNumber('match')->name('retailers.matches.end');

        Route::get('/trends', [PriceMonitorTrendController::class, 'index'])->name('trends.index');
        Route::get('/trends/drilldown', [PriceMonitorTrendController::class, 'drilldown'])->name('trends.drilldown');

        Route::get('/alert-settings', [PriceMonitorAlertSettingsController::class, 'index'])->name('alert-settings.index');
        Route::post('/alert-settings/recipients', [PriceMonitorAlertSettingsController::class, 'storeRecipient'])->name('alert-settings.recipients.store');
        Route::delete('/alert-settings/recipients/{recipient}', [PriceMonitorAlertSettingsController::class, 'destroyRecipient'])->name('alert-settings.recipients.destroy');
        Route::put('/alert-settings/categories', [PriceMonitorAlertSettingsController::class, 'updateCategories'])->name('alert-settings.categories.update');
        Route::put('/alert-settings/schedule', [PriceMonitorAlertSettingsController::class, 'updateSchedule'])->name('alert-settings.schedule.update');
        Route::post('/alert-settings/test-send', [PriceMonitorAlertSettingsController::class, 'sendTest'])->name('alert-settings.test-send');
    });

// The old products page moved to Products (decision 2026-11-29).
Route::redirect('tools/price-monitor/products', '/tools/products', 301);

Route::get('tools/price-monitor/{path?}', function (Request $request, string $path = '') {
    $path = in_array($path, ['export', 'trends', 'trends/drilldown', 'alert-settings'], true) ? '/'.$path : '';
    $query = $request->getQueryString();

    return redirect('/tools/pricing-intelligence'.$path.($query ? '?'.$query : ''), 301);
})->where('path', '.*')->name('tools.price-monitor.redirect');

Route::middleware(['auth', 'permission:tool.cdq-report'])
    ->prefix('tools/cdq-report')
    ->name('tools.cdq-report.')
    ->group(function () {
        Route::get('/', [CdqReportController::class, 'index'])->name('index');
        Route::get('/export.csv', [CdqReportController::class, 'exportCsv'])->name('export-csv');
        Route::get('/{asin}', [CdqReportController::class, 'show'])->name('show');
    });

// One ASP tracker tool per store (asp_tracker.stores.*.tool_slug): Canadian
// Protein at /tools/asp-tracker, BioSteel at /tools/asp-tracker-bs.
foreach (config('asp_tracker.stores', []) as $aspStore => $aspConfig) {
    Route::middleware(['auth', "permission:tool.{$aspConfig['tool_slug']}"])
        ->prefix("tools/{$aspConfig['tool_slug']}")
        ->name("tools.{$aspConfig['tool_slug']}.")
        ->group(function () use ($aspStore) {
            Route::get('/', [AspTrackerController::class, 'index'])->defaults('store', $aspStore)->name('index');
            Route::get('/drilldown', [AspTrackerController::class, 'drilldown'])->defaults('store', $aspStore)->name('drilldown');
            Route::get('/export.csv', [AspTrackerController::class, 'exportCsv'])->defaults('store', $aspStore)->name('export-csv');
        });
}

Route::middleware(['auth', 'permission:tool.vc-listings'])
    ->prefix('tools/vc-listings')
    ->name('tools.vc-listings.')
    ->group(function () {
        Route::get('/', [VendorListingController::class, 'index'])->name('index');
        Route::post('/submit', [VendorListingController::class, 'submit'])->name('submit');
        Route::post('/audit/run', [VendorListingController::class, 'auditRun'])->name('audit.run');
        Route::post('/audit/batch', [VendorListingController::class, 'auditBatch'])->name('audit.batch');
        Route::post('/audit/config', [VendorListingController::class, 'auditConfig'])->name('audit.config');
        Route::post('/export/batch', [VendorListingController::class, 'exportBatch'])->name('export.batch');
    });

Route::middleware(['auth', 'permission:tool.sc-listings'])
    ->prefix('tools/sc-listings')
    ->name('tools.sc-listings.')
    ->group(function () {
        Route::get('/', [SellerListingController::class, 'index'])->name('index');
        Route::post('/submit', [SellerListingController::class, 'submit'])->name('submit');
        Route::post('/sync', [SellerListingController::class, 'syncProducts'])->name('sync');
        Route::post('/sync/start', [SellerListingController::class, 'syncStart'])->name('sync.start');
        Route::post('/sync/poll', [SellerListingController::class, 'syncPoll'])->name('sync.poll');
        Route::post('/audit/run', [SellerListingController::class, 'auditRun'])->name('audit.run');
        Route::post('/audit/batch', [SellerListingController::class, 'auditBatch'])->name('audit.batch');
        Route::post('/audit/config', [SellerListingController::class, 'auditConfig'])->name('audit.config');
    });

Route::middleware(['auth', 'permission:tool.vc-image-manager'])
    ->prefix('tools/vc-image-manager')
    ->name('tools.vc-image-manager.')
    ->group(function () {
        Route::get('/', [ImageManagerController::class, 'index'])->name('index');
        Route::post('/upload', [ImageManagerController::class, 'upload'])->name('upload');
        Route::post('/remove', [ImageManagerController::class, 'remove'])->name('remove');
        Route::post('/audit/run', [ImageManagerController::class, 'auditRun'])->name('audit.run');
        Route::post('/audit/batch', [ImageManagerController::class, 'auditBatch'])->name('audit.batch');
    });

// Phase 1 (docs/phase-1-plan.md): the data foundation's two pages.
Route::middleware(['auth', 'permission:tool.data-reliability'])
    ->prefix('tools/data-reliability')
    ->name('tools.data-reliability.')
    ->group(function () {
        Route::get('/', [DataReliabilityController::class, 'index'])->name('index');
        Route::post('/coverage/{coverage}/release', [DataReliabilityController::class, 'release'])->whereNumber('coverage')->name('release');
        Route::get('/capabilities', [CapabilityRegistryController::class, 'index'])->name('capabilities.index');
        Route::get('/capabilities/{key}', [CapabilityRegistryController::class, 'show'])->where('key', '[a-z0-9_.]+')->name('capabilities.show');
    });

Route::middleware(['auth', 'permission:tool.catalog-reconciliation'])
    ->prefix('tools/catalog-reconciliation')
    ->name('tools.catalog-reconciliation.')
    ->group(function () {
        Route::get('/', [CatalogReconciliationController::class, 'index'])->name('index');
        Route::post('/unit-specs/upload', [CatalogReconciliationController::class, 'upload'])->name('unit-specs.upload');
        Route::get('/asins/{asin}/unit-spec', [CatalogReconciliationController::class, 'edit'])->name('unit-spec.edit');
        Route::put('/asins/{asin}/unit-spec', [CatalogReconciliationController::class, 'update'])->name('unit-spec.update');
    });

// Products (decision 2026-11-29: product editing moves here). Writes open once the `products` group moves.
Route::middleware(['auth', 'permission:tool.products'])
    ->prefix('tools/products')
    ->name('tools.products.')
    ->group(function () {
        Route::get('/', [ProductController::class, 'index'])->name('index');
        Route::post('/', [ProductController::class, 'store'])->name('store');
        Route::post('/import', [ProductController::class, 'import'])->name('import');
        Route::get('/{product}/edit', [ProductController::class, 'edit'])->name('edit');
        Route::put('/{product}', [ProductController::class, 'update'])->name('update');
        Route::patch('/{product}/toggle-active', [ProductController::class, 'toggleActive'])->name('toggle-active');
    });

// Phase 3, batch 1: the PO tools, ported (docs/phase-3-batch-1-plan.md).
Route::middleware(['auth', 'permission:tool.po-checker'])
    ->prefix('tools/po-checker')
    ->name('tools.po-checker.')
    ->group(function () {
        Route::get('/', [PoCheckerController::class, 'index'])->name('index');
        Route::post('/upload', [PoCheckerController::class, 'upload'])->name('upload');
        Route::post('/check-batch', [PoCheckerController::class, 'checkBatch'])->name('check-batch');
        Route::post('/refresh-sku', [PoCheckerController::class, 'refreshSku'])->name('refresh-sku');
        Route::post('/save', [PoCheckerController::class, 'saveChanges'])->name('save');
        Route::get('/forecast-template', [PoCheckerController::class, 'downloadForecastTemplate'])->name('forecast-template');
        Route::get('/{import}/export/accepted-xls', [PoCheckerController::class, 'exportAcceptedXls'])->name('export.accepted-xls');
        Route::get('/{import}/export/cin7-csv', [PoCheckerController::class, 'exportCin7Csv'])->name('export.cin7-csv');
        Route::get('/{import}/export/updated-forecast', [PoCheckerController::class, 'exportUpdatedForecast'])->name('export.updated-forecast');
    });

Route::middleware(['auth', 'permission:tool.po-stats'])
    ->prefix('tools/po-stats')
    ->name('tools.po-stats.')
    ->group(function () {
        Route::get('/', [PoStatsController::class, 'index'])->name('index');
        Route::get('/export-csv', [PoStatsController::class, 'exportCsv'])->name('export-csv');
    });

Route::middleware(['auth', 'permission:tool.po-classification'])
    ->prefix('tools/po-classification')
    ->name('tools.po-classification.')
    ->group(function () {
        Route::get('/', [PoClassificationController::class, 'index'])->name('index');
        Route::post('/override', [PoClassificationController::class, 'setOverride'])->name('override');
    });

// Phase 3, batch 2: the margin tools.
Route::middleware(['auth', 'permission:tool.net-realized-price'])
    ->prefix('tools/net-realized-price')
    ->name('tools.net-realized-price.')
    ->group(function () {
        Route::get('/', [NrpController::class, 'index'])->name('index');
        Route::get('/export-csv', [NrpController::class, 'exportCsv'])->name('export-csv');
        Route::post('/rates', [NrpController::class, 'updateRates'])->name('rates.update');
        Route::post('/params', [NrpController::class, 'updateParams'])->name('params.update');
        Route::post('/products/{product:asin}/cogs', [NrpController::class, 'updateCogs'])->name('cogs.update');
    });

Route::middleware(['auth', 'permission:tool.ppm-monitor'])
    ->prefix('tools/ppm-monitor')
    ->name('tools.ppm-monitor.')
    ->group(function () {
        Route::get('/', [PpmController::class, 'index'])->name('index');
        Route::post('/params', [PpmController::class, 'updateParams'])->name('params.update');
        Route::post('/watchlist-params', [PpmController::class, 'updateWatchlistParams'])->name('watchlist-params.update');
        Route::post('/cost-scenarios', [PpmController::class, 'storeCostScenario'])->name('cost-scenarios.store');
        Route::post('/cost-scenarios/{costScenario}', [PpmController::class, 'destroyCostScenario'])->name('cost-scenarios.destroy');
    });

Route::middleware(['auth', 'permission:tool.deal-funding'])
    ->prefix('tools/deal-funding')
    ->name('tools.deal-funding.')
    ->group(function () {
        Route::get('/', [DealFundingController::class, 'index'])->name('index');
        Route::get('/export.csv', [DealFundingController::class, 'exportCsv'])->name('export-csv');
        Route::post('/asks', [DealFundingController::class, 'storeAsk'])->name('asks.store');
        Route::post('/asks/import', [DealFundingController::class, 'importAgreement'])->name('asks.import');
        Route::delete('/asks/{ask}', [DealFundingController::class, 'destroyAsk'])->name('asks.destroy');
    });

// Phase 3, batch 3: the sales views.
Route::middleware(['auth', 'permission:tool.geo-sales'])
    ->get('tools/geo-sales', [GeoSalesController::class, 'index'])
    ->name('tools.geo-sales.index');

Route::middleware(['auth', 'permission:tool.amazon-sales-tracking'])
    ->prefix('tools/amazon-sales-tracking')
    ->name('tools.amazon-sales-tracking.')
    ->group(function () {
        Route::get('/', [AmazonSalesReportController::class, 'index'])->name('index');

        Route::get('/groups', [GroupManagementController::class, 'index'])->name('groups.index');
        Route::post('/groups/dimensions', [GroupManagementController::class, 'storeDimension'])->name('groups.dimensions.store');
        Route::post('/groups', [GroupManagementController::class, 'storeGroup'])->name('groups.store');
        Route::get('/groups/{group}', [GroupManagementController::class, 'show'])->name('groups.show');
        Route::put('/groups/{group}', [GroupManagementController::class, 'update'])->name('groups.update');
        Route::delete('/groups/{group}', [GroupManagementController::class, 'destroy'])->name('groups.destroy');
        Route::post('/groups/{group}/members', [GroupManagementController::class, 'addMembers'])->name('groups.members.add');
        Route::delete('/groups/{group}/members/{asin}', [GroupManagementController::class, 'removeMember'])->name('groups.members.remove');

        Route::get('/products', [GroupManagementController::class, 'products'])->name('products.index');
    });

// Phase 3, batch 4: the forecast tools.
Route::middleware(['auth', 'permission:tool.po-forecasting'])
    ->prefix('tools/po-forecasting')
    ->name('tools.po-forecasting.')
    ->group(function () {
        Route::get('/', [PoForecastController::class, 'index'])->name('index');
        Route::get('/export', [PoForecastController::class, 'export'])->name('export');
        Route::post('/coverage-override', [PoForecastController::class, 'coverageOverride'])->name('coverage-override');
        Route::post('/overstock-override', [PoForecastController::class, 'overstockOverride'])->name('overstock-override');
        Route::post('/velocity-modifiers', [PoForecastController::class, 'addVelocityModifier'])->name('velocity-modifiers.add');
        Route::post('/velocity-modifiers/{velocityModifier}/remove', [PoForecastController::class, 'removeVelocityModifier'])->name('velocity-modifiers.remove');
        Route::post('/month-overrides', [PoForecastController::class, 'addMonthOverride'])->name('month-overrides.add');
        Route::post('/month-overrides/{monthOverride}/clear', [PoForecastController::class, 'clearMonthOverride'])->name('month-overrides.clear');
        Route::post('/bulk-buy-scenarios', [PoForecastController::class, 'addBulkBuyScenario'])->name('bulk-buy-scenarios.add');
        Route::post('/bulk-buy-scenarios/{bulkBuyScenario}/remove', [PoForecastController::class, 'removeBulkBuyScenario'])->name('bulk-buy-scenarios.remove');
        // The corrected simulator (spec 9.3), in shadow until switched here (decision 2026-11-29).
        Route::post('/simulator', [PoForecastController::class, 'setSimulator'])->name('simulator');
    });

Route::middleware(['auth', 'permission:tool.marketplace-forecast'])
    ->prefix('tools/marketplace-forecast')
    ->name('tools.marketplace-forecast.')
    ->group(function () {
        Route::get('/', [MarketplaceForecastController::class, 'index'])->name('index');
        Route::get('/export', [MarketplaceForecastController::class, 'exportSalesIn'])->name('export');
        Route::post('/adjustments', [MarketplaceForecastController::class, 'addAdjustment'])->name('adjustments.add');
        Route::post('/adjustments/{adjustment}/deactivate', [MarketplaceForecastController::class, 'deactivateAdjustment'])->name('adjustments.deactivate');
        Route::post('/ramps', [MarketplaceForecastController::class, 'setRamp'])->name('ramps.set');
        Route::post('/ramps/{ramp}/remove', [MarketplaceForecastController::class, 'removeRamp'])->name('ramps.remove');
        Route::post('/cost-changes', [MarketplaceForecastController::class, 'addCostChange'])->name('cost-changes.add');
        Route::post('/cost-changes/{costChange}/deactivate', [MarketplaceForecastController::class, 'deactivateCostChange'])->name('cost-changes.deactivate');
        Route::post('/derive-ramp-profiles', [MarketplaceForecastController::class, 'deriveRampProfiles'])->name('derive-ramp-profiles');
        Route::post('/eol/run-detection', [MarketplaceForecastController::class, 'runEolDetection'])->name('eol.run-detection');
        Route::post('/eol/review', [MarketplaceForecastController::class, 'reviewEol'])->name('eol.review');
        Route::post('/bulk-buy/opt-in', [MarketplaceForecastController::class, 'bulkBuyOptIn'])->name('bulk-buy.opt-in');
    });

Route::middleware(['auth', 'permission:tool.stock-forecast'])
    ->prefix('tools/stock-forecast')
    ->name('tools.stock-forecast.')
    ->group(function () {
        Route::get('/', [StockForecastController::class, 'index'])->name('index');
        Route::post('/query-inventory-batch', [StockForecastController::class, 'queryInventoryBatch'])->name('query-inventory-batch');
        Route::post('/cin7-params', [StockForecastController::class, 'updateCin7Params'])->name('cin7-params.update');
    });

// Phase 3, batch 5: the forecast engine's Accuracy Lab (decision 2026-11-30).
Route::middleware(['auth', 'permission:tool.forecast-accuracy-lab'])
    ->prefix('tools/forecast-accuracy-lab')
    ->name('tools.forecast-accuracy-lab.')
    ->group(function () {
        Route::get('/', [ForecastAccuracyLabController::class, 'index'])->name('index');
        Route::post('/live-model', [ForecastAccuracyLabController::class, 'setLiveModel'])->name('live-model');
        Route::post('/events', [ForecastAccuracyLabController::class, 'storeEvent'])->name('events.store');
        Route::post('/events/{event}/delete', [ForecastAccuracyLabController::class, 'destroyEvent'])->name('events.destroy');
        Route::post('/events/{event}/confirm', [ForecastAccuracyLabController::class, 'confirmEvent'])->name('events.confirm');
        Route::get('/supply.{format}', [ForecastAccuracyLabController::class, 'exportSupply'])->name('supply');
    });

Route::middleware(['auth', 'permission:tool.control-centre'])
    ->prefix('tools/control-centre')
    ->name('tools.control-centre.')
    ->group(function () {
        Route::get('/', [ControlCentreController::class, 'index'])->name('index');
        Route::get('/incidents/{incident}', [ControlCentreController::class, 'show'])->name('show');
        Route::post('/incidents/{incident}/acknowledge', [ControlCentreController::class, 'acknowledge'])->name('acknowledge');
        Route::post('/incidents/{incident}/owner', [ControlCentreController::class, 'assign'])->name('owner');
        Route::post('/incidents/{incident}/resolve', [ControlCentreController::class, 'resolve'])->name('resolve');
        Route::post('/incidents/{incident}/reopen', [ControlCentreController::class, 'reopen'])->name('reopen');
        Route::post('/rules/{rule}/notify', [ControlCentreController::class, 'startNotifying'])->name('rules.notify');
        Route::post('/rules/{rule}/shadow', [ControlCentreController::class, 'backToShadow'])->name('rules.shadow');
        Route::post('/digest/test', [ControlCentreController::class, 'testDigest'])->name('digest.test');
    });

// Phase 4, batch 2: the Deductions Tracker (spec 12.1).
Route::middleware(['auth', 'permission:tool.deductions-tracker'])
    ->prefix('tools/deductions-tracker')
    ->name('tools.deductions-tracker.')
    ->group(function () {
        Route::get('/', [DeductionsTrackerController::class, 'index'])->name('index');
        Route::post('/lines/{line}', [DeductionsTrackerController::class, 'updateLine'])->name('lines.update');
        Route::post('/rules', [DeductionsTrackerController::class, 'storeRule'])->name('rules.store');
        Route::post('/rules/{rule}', [DeductionsTrackerController::class, 'updateRule'])->name('rules.update');
        Route::post('/rules/{rule}/delete', [DeductionsTrackerController::class, 'destroyRule'])->name('rules.destroy');
        Route::post('/upload', [DeductionsTrackerController::class, 'upload'])->name('upload');
    });
