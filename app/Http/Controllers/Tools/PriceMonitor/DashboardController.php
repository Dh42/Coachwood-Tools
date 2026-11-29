<?php

namespace App\Http\Controllers\Tools\PriceMonitor;

use App\Http\Controllers\Controller;
use App\Models\Province;
use App\Models\ScanRun;
use App\Services\PriceMonitor\Categorizer;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        [$run, $viewDate, $isLatestView, $availableDates] = $this->resolveRun($request);

        $provinces = Province::orderBy('code')->get();
        $provinceCodes = $provinces->pluck('code')->all();

        $products = $run ? Categorizer::loadProductsForRun($run) : [];

        $rows = [];
        $tally = ['gap' => 0, 'belowcost' => 0, 'nearcost' => 0, 'discounted' => 0, 'slow' => 0, 'thirdParty' => 0, 'ok' => 0, 'none' => 0, 'blocked' => 0];
        foreach ($products as $p) {
            $flags = Categorizer::computeFlags($p);
            $cats = Categorizer::categoriesFor($flags);
            $rows[] = ['p' => $p, 'flags' => $flags, 'cats' => $cats];

            if (in_array('gap', $cats, true)) {
                $tally['gap']++;
            }
            if (in_array('belowcost', $cats, true)) {
                $tally['belowcost']++;
            }
            if (in_array('nearcost', $cats, true)) {
                $tally['nearcost']++;
            }
            if (in_array('discounted', $cats, true)) {
                $tally['discounted']++;
            }
            if (in_array('slow', $cats, true)) {
                $tally['slow']++;
            }
            if (in_array('thirdparty', $cats, true)) {
                $tally['thirdParty']++;
            }
            if (in_array('ok', $cats, true)) {
                $tally['ok']++;
            }
            if (in_array('none', $cats, true)) {
                $tally['none']++;
            }
            if (in_array('blocked', $cats, true)) {
                $tally['blocked']++;
            }
        }

        $curIdx = array_search($viewDate, $availableDates, true);
        $prevDate = ($curIdx !== false && $curIdx > 0) ? $availableDates[$curIdx - 1] : null;
        $nextDate = ($curIdx !== false && $curIdx < count($availableDates) - 1) ? $availableDates[$curIdx + 1] : null;

        return view('tools.pricing-intelligence.dashboard', [
            'run' => $run,
            'viewDate' => $viewDate,
            'isLatestView' => $isLatestView,
            'availableDates' => $availableDates,
            'prevDate' => $prevDate,
            'nextDate' => $nextDate,
            'provinces' => $provinces,
            'provinceCodes' => $provinceCodes,
            'rows' => $rows,
            'tally' => $tally,
            'flaggedCount' => $tally['belowcost'] + $tally['nearcost'] + $tally['discounted'] + $tally['gap'] + $tally['slow'] + $tally['thirdParty'],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $mode = $request->query('export', '');
        abort_unless(in_array($mode, ['flagged', 'all'], true), 404);

        [$run, $viewDate] = $this->resolveRun($request);

        $provinces = Province::orderBy('code')->get();
        $provinceCodes = $provinces->pluck('code')->all();
        $products = $run ? Categorizer::loadProductsForRun($run) : [];

        $filename = 'amazon-ca-by-province-'.$viewDate.($mode === 'all' ? '-all' : '-flagged').'.csv';

        return response()->streamDownload(function () use ($products, $provinces, $provinceCodes, $mode) {
            $fh = fopen('php://output', 'w');

            $head = ['ASIN', 'SKU', 'Title', 'List', 'Cost'];
            foreach ($provinces as $pr) {
                $head[] = "{$pr->code} (price | seller | delivery)";
            }
            fputcsv($fh, $head);

            foreach ($products as $p) {
                $flags = Categorizer::computeFlags($p);
                if ($mode === 'flagged' && ! Categorizer::isFlagged($flags)) {
                    continue;
                }

                $line = [$p['asin'], $p['sku'], $p['title'], $p['list'], $p['cost']];
                foreach ($provinceCodes as $code) {
                    $c = $p['cells'][$code] ?? null;
                    if (! $c) {
                        $line[] = '';
                    } elseif ($c['status'] === 'blocked') {
                        $line[] = 'Bot check';
                    } elseif ($c['price'] === null) {
                        $line[] = 'Unavailable';
                    } else {
                        $bits = [$c['price'], $c['seller']];
                        if ($c['delivery_text']) {
                            $bits[] = $c['delivery_text'].($c['delivery_days'] !== null ? " ({$c['delivery_days']}d)" : '');
                        }
                        $line[] = implode(' | ', $bits);
                    }
                }
                fputcsv($fh, $line);
            }

            fclose($fh);
        }, $filename, ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    /**
     * @return array{0: ?ScanRun, 1: string, 2: bool, 3: array<int, string>}
     */
    private function resolveRun(Request $request): array
    {
        $requestedDate = $request->query('date');
        if ($requestedDate !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate)) {
            $requestedDate = null;
        }

        $run = $requestedDate !== null
            ? ScanRun::firstWhere('run_date', $requestedDate)
            : ScanRun::orderByDesc('run_date')->orderByDesc('id')->first();

        $availableDates = ScanRun::orderBy('run_date')->pluck('run_date')
            ->map(fn ($d) => $d->toDateString())->all();

        $viewDate = $run?->run_date?->toDateString() ?? $requestedDate ?? today()->toDateString();
        $isLatestView = $requestedDate === null;

        return [$run, $viewDate, $isLatestView, $availableDates];
    }
}
