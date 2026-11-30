<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\DealFundingAsk;
use App\Models\Product;
use App\Services\DealFunding\DealFundingService;
use App\Services\DealFunding\FundingAgreementImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DealFundingController extends Controller
{
    public function index(Request $request, DealFundingService $service): View
    {
        [$days, $reference] = $this->options($request);

        return view('tools.deal-funding.index', [
            'report' => $service->report($days, $reference),
            'days' => $days,
            'reference' => $reference,
            'asks' => DealFundingAsk::with(['product:asin,sku,title', 'createdByUser:id,name'])
                ->orderByDesc('event_date')->orderByDesc('id')->limit(100)->get(),
            'products' => Product::active()->orderBy('title')->get(['asin', 'sku', 'title', 'cost']),
        ]);
    }

    public function exportCsv(Request $request, DealFundingService $service): Response
    {
        [$days, $reference] = $this->options($request);
        $report = $service->report($days, $reference);

        $header = ['ASIN', 'SKU', 'Title', 'Units', 'Revenue', 'ASP', 'Lowest week ASP', 'Highest week ASP', 'List price', '30-day low', 'Amazon cost', 'Amazon margin now', 'Target margin', 'Margin source', 'Reference price'];
        foreach (DealFundingService::TIERS as $pct) {
            array_push($header, "{$pct}% deal price", "{$pct}% funding/unit", "{$pct}% funding % of cost");
        }

        $csv = implode(',', $header)."\n";
        foreach ($report['rows'] as $r) {
            $line = [
                $r['asin'], $r['sku'], '"'.str_replace('"', '""', (string) $r['title']).'"',
                $r['units'], round($r['revenue'], 2), self::num($r['asp']),
                self::num($r['week_min']), self::num($r['week_max']), self::num($r['list_price']), self::num($r['low30']),
                self::num($r['cost']), self::num($r['current_margin'], 4), self::num($r['target_margin'], 4),
                $r['margin_source'] ?? '', self::num($r['reference_price']),
            ];
            foreach ($r['tiers'] as $t) {
                array_push($line, self::num($t['deal_price']), self::num($t['funding_per_unit']), self::num($t['pct_of_cost'], 4));
            }
            $csv .= implode(',', $line)."\n";
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="amazon-deal-funding-'.now()->toDateString().'.csv"',
        ]);
    }

    public function storeAsk(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'asin' => ['required', 'string', Rule::exists('products', 'asin')],
            'event_name' => ['required', 'string', 'max:120'],
            'event_date' => ['required', 'date'],
            'deal_price' => ['required', 'numeric', 'gt:0'],
            'funding_per_unit' => ['required', 'numeric', 'min:0'],
            'cost_at_time' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $cost = $validated['cost_at_time'] ?? Product::where('asin', $validated['asin'])->value('cost');
        if ($cost === null) {
            return back()->withInput()->withErrors(['cost_at_time' => __('This product has no Amazon cost on file — enter the cost Amazon was paying at the time.')]);
        }

        DealFundingAsk::create([...$validated, 'cost_at_time' => $cost, 'created_by' => $request->user()->id]);

        return redirect()->route('tools.deal-funding.index', $request->only('days', 'ref'))->with('status', __('Funding ask logged.'));
    }

    public function importAgreement(Request $request, FundingAgreementImporter $importer): RedirectResponse
    {
        $validated = $request->validate([
            'event_name' => ['required', 'string', 'max:120'],
            'event_start' => ['required', 'date'],
            'event_end' => ['required', 'date', 'after_or_equal:event_start'],
            'agreement' => ['required', 'string', 'max:50000'],
        ]);

        $pairs = $importer->parse($validated['agreement']);
        if ($pairs === []) {
            return back()->withInput()->withErrors(['agreement' => __('No ASIN and dollar amount pairs found. Paste the agreement\'s table, or one "ASIN amount" per line.')]);
        }

        $result = $importer->import($pairs, $validated['event_name'], Carbon::parse($validated['event_start']), Carbon::parse($validated['event_end']), $request->user()->id);

        return redirect()->route('tools.deal-funding.index', $request->only('days', 'ref'))
            ->with('status', trans_choice(':count ask imported.|:count asks imported.', count($result['imported'])))
            ->with('import_skipped', $result['skipped']);
    }

    public function destroyAsk(Request $request, DealFundingAsk $ask): RedirectResponse
    {
        $ask->delete();

        return redirect()->route('tools.deal-funding.index', $request->only('days', 'ref'))->with('status', __('Funding ask removed.'));
    }

    /** @return array{0: int, 1: string} */
    private function options(Request $request): array
    {
        $days = (int) $request->query('days', 90);
        $reference = (string) $request->query('ref', 'asp');

        return [
            in_array($days, DealFundingService::WINDOWS, true) ? $days : 90,
            array_key_exists($reference, DealFundingService::REFERENCES) ? $reference : 'asp',
        ];
    }

    private static function num(?float $value, int $decimals = 2): string
    {
        return $value === null ? '' : (string) round($value, $decimals);
    }
}
