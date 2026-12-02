<?php

namespace App\Incidents;

use App\Amazon\Ingestion\Coverage;
use App\Amazon\Ingestion\Source;
use App\Forecast\Engine\Backtester;
use App\Models\ExceptionParams;
use App\Models\ForecastRun;
use App\Models\PoForecastRun;
use App\Models\Product;
use App\Services\Nrp\NrpService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What every rule shares on one run, each loaded once and only when a rule
 * asks for it: the active products, contribution per unit, expected units
 * and whether recent sales are complete in the ledger.
 *
 * Contribution per unit is BioSteel's own margin (spec 11.2): Net Realized
 * Price's net per unit over the last 13 weeks, or failing that Amazon's
 * cost price, minus products.cogs. Never Amazon's net PPM.
 */
class Context
{
    /** @var Collection<string, Product>|null */
    private ?Collection $products = null;

    /** @var array<string, float>|null */
    private ?array $netPerUnit = null;

    /** @var array<string, list<array{week_start: string, mean: float}>>|null */
    private ?array $demand = null;

    private ?ForecastRun $demandRun = null;

    /** @var array<string, list<array{date: string, units: float}>>|null */
    private ?array $wholesale = null;

    private ?PoForecastRun $poRun = null;

    /** @var array<string, string>|null */
    private ?array $salesBlocking = null;

    /** @var array<string, int>|null */
    private ?array $families = null;

    public function __construct(
        public readonly CarbonImmutable $today,
        public readonly ExceptionParams $params,
        private readonly NrpService $nrp,
    ) {}

    /** @return Collection<string, Product> active products by ASIN */
    public function products(): Collection
    {
        return $this->products ??= Product::active()->get(['id', 'asin', 'sku', 'title', 'cost', 'cogs'])->keyBy('asin');
    }

    public function product(string $asin): ?Product
    {
        return $this->products()->get($asin);
    }

    /** @return array<string, int> ASIN => product family (product_groups.id) */
    public function families(): array
    {
        return $this->families ??= DB::table('product_group_members')
            ->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
            ->join('product_group_dimensions', 'product_group_dimensions.id', '=', 'product_groups.dimension_id')
            ->where('product_group_dimensions.slug', config('catalog.family_dimension'))
            ->pluck('product_groups.id', 'product_group_members.asin')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * BioSteel's contribution per unit, and what it was worked out from.
     *
     * @return array{value: ?float, basis: string}
     */
    public function contribution(string $asin): array
    {
        $product = $this->product($asin);
        if ($product === null || $product->cogs === null) {
            return ['value' => null, 'basis' => 'no COGS'];
        }
        $this->netPerUnit ??= collect($this->nrp->getResidualByAsin($this->today->subWeeks(13)->toDateString(), $this->today->toDateString()))
            ->filter(fn ($r) => $r['net_per_unit'] !== null)->mapWithKeys(fn ($r) => [$r['asin'] => (float) $r['net_per_unit']])->all();
        if (isset($this->netPerUnit[$asin])) {
            return ['value' => round($this->netPerUnit[$asin] - (float) $product->cogs, 4), 'basis' => 'net realized price less COGS'];
        }
        if ($product->cost !== null) {
            return ['value' => round((float) $product->cost - (float) $product->cogs, 4), 'basis' => 'cost price less COGS (no net realized price)'];
        }

        return ['value' => null, 'basis' => 'no price'];
    }

    /** Money from units × contribution, null when either is unknown. */
    public function contributionOf(string $asin, ?float $units, float $probability = 1.0): ?float
    {
        $c = $this->contribution($asin)['value'];

        return $units === null || $c === null ? null : round($units * $c * $probability, 2);
    }

    /** Evidence quality: halved when contribution is unknown or only from the cost price. */
    public function quality(string $asin, float $base = 1.0): float
    {
        return str_starts_with($this->contribution($asin)['basis'], 'net') ? $base : $base / 2;
    }

    /** Amazon's cost price (what Amazon pays BioSteel) × units, or null. */
    public function wholesaleValue(string $asin, ?float $units): ?float
    {
        $cost = $this->product($asin)?->cost;

        return $units === null || $cost === null ? null : round($units * (float) $cost, 2);
    }

    public function demandRun(): ?ForecastRun
    {
        $this->loadDemand();

        return $this->demandRun;
    }

    /** Expected Amazon retail units over the next $weeks weeks from the live demand model, or null. */
    public function expectedRetailUnits(string $asin, int $weeks): ?float
    {
        $this->loadDemand();
        $rows = array_slice($this->demand[$asin] ?? [], 0, $weeks);

        return $rows === [] ? null : round(array_sum(array_column($rows, 'mean')), 2);
    }

    /** @return list<array{week_start: string, mean: float}> the live demand model's weeks for an ASIN, from this week on */
    public function demandWeeks(string $asin): array
    {
        $this->loadDemand();

        return $this->demand[$asin] ?? [];
    }

    private function loadDemand(): void
    {
        if ($this->demand !== null) {
            return;
        }
        $this->demand = [];
        $this->demandRun = ForecastRun::where('is_live', true)->where('status', 'ok')->whereDate('origin_date', '<=', $this->today->toDateString())
            ->orderByDesc('origin_date')->orderByDesc('id')->first();
        if ($this->demandRun === null) {
            return;
        }
        $from = $this->today->startOfWeek(CarbonImmutable::SUNDAY)->toDateString();
        foreach (DB::table('forecast_result_weeks')->where('run_id', $this->demandRun->id)->where('week_start', '>=', $from)->whereNotNull('mean_units')
            ->orderBy('week_start')->get(['asin', 'week_start', 'mean_units']) as $row) {
            $this->demand[$row->asin][] = ['week_start' => substr((string) $row->week_start, 0, 10), 'mean' => (float) $row->mean_units];
        }
    }

    public function poRun(): ?PoForecastRun
    {
        $this->loadWholesale();

        return $this->poRun;
    }

    /** Expected algorithmic wholesale units between two dates (inclusive) from the live PO forecast run, or null with no run or no row. */
    public function expectedWholesaleUnits(string $asin, CarbonImmutable $from, CarbonImmutable $to): ?float
    {
        $this->loadWholesale();
        if (! array_key_exists($asin, $this->wholesale)) {
            return null;
        }
        $f = $from->toDateString();
        $t = $to->toDateString();

        return (float) collect($this->wholesale[$asin])->filter(fn ($e) => $e['date'] >= $f && $e['date'] <= $t)->sum('units');
    }

    private function loadWholesale(): void
    {
        if ($this->wholesale !== null) {
            return;
        }
        $this->wholesale = [];
        $this->poRun = PoForecastRun::live()->where('run_at', '<=', $this->today->endOfDay())->orderByDesc('run_at')->orderByDesc('id')->first();
        if ($this->poRun === null) {
            return;
        }
        foreach (DB::table('po_forecast_results')->where('run_id', $this->poRun->id)->get(['asin', 'algorithmic_events_json']) as $row) {
            $this->wholesale[$row->asin] = array_map(fn ($e) => ['date' => substr((string) $e['date'], 0, 10), 'units' => (float) $e['units']],
                json_decode((string) $row->algorithmic_events_json, true) ?: []);
        }
    }

    /**
     * Days in the last week of daily sales that aren't usable in the ledger,
     * lagged like the forecast (Amazon's daily sales arrive about 3 days late).
     *
     * @return array<string, string> day => status
     */
    public function salesBlocking(): array
    {
        $to = $this->today->subDays(Backtester::LAG_DAYS);

        return $this->salesBlocking ??= Coverage::blocking('sales_daily', Source::DAY, $to->subDays($this->params->completeness_days - 1), $to);
    }

    public function salesComplete(): bool
    {
        return $this->salesBlocking() === [];
    }
}
