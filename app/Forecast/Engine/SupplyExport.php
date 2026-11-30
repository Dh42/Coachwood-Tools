<?php

namespace App\Forecast\Engine;

use App\Models\ForecastParams;
use App\Models\PoBulkBuyScenario;
use App\Models\PoForecastRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Layer 3, the supply export (spec 9.5, decision D2: Amazon only):
 * expected Amazon wholesale units per ASIN per month, mean, low and high,
 * for at least 26 weeks, from the latest live PO forecast run: predicted
 * algorithmic reorders plus the active bulk-buy scenarios. Low and high
 * apply the run's range to the algorithmic part; bulk buys are entered by
 * hand, so they're the same in all three.
 *
 * The first row states the model, the run date and the data completeness.
 * It is decision support: it commits nothing (decision 2026-11-30: a
 * download from the Accuracy Lab).
 */
final class SupplyExport
{
    public const MIN_DAYS = 182;

    /**
     * @return array{statement: string, months: list<string>, rows: list<array{asin: string, sku: ?string, title: ?string, months: array<string, array{0: float, 1: float, 2: float}>}>}|null
     */
    public function build(): ?array
    {
        $run = PoForecastRun::live()->with('parameterVersion')->where('asin_count', '>', 0)->orderByDesc('run_at')->orderByDesc('id')->first();
        if ($run === null) {
            return null;
        }
        $runDay = CarbonImmutable::parse($run->run_at)->startOfDay();
        $horizonDays = max(self::MIN_DAYS, (int) ($run->parameterVersion->horizon_days ?? 0));
        $end = $runDay->addDays($horizonDays);
        $months = [];
        for ($m = $runDay->startOfMonth(); $m->lte($end); $m = $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }

        $bulk = [];
        foreach (PoBulkBuyScenario::where('is_active', true)->get() as $s) {
            $date = $s->expected_date->format('Y-m-d');
            if ($date > $runDay->toDateString() && $date <= $end->toDateString()) {
                $bulk[$s->asin][substr($date, 0, 7)] = ($bulk[$s->asin][substr($date, 0, 7)] ?? 0) + (int) $s->expected_units;
            }
        }

        $products = DB::table('products')->get(['asin', 'sku', 'title'])->keyBy('asin');
        $rows = [];
        foreach ($run->results()->orderBy('asin')->get() as $r) {
            $algorithmic = [];
            foreach ($r->algorithmic_events_json ?? [] as $e) {
                if ($e['date'] <= $end->toDateString()) {
                    $algorithmic[substr($e['date'], 0, 7)] = ($algorithmic[substr($e['date'], 0, 7)] ?? 0) + $e['units'];
                }
            }
            $mid = (float) $r->total_units_mid;
            [$lowRatio, $highRatio] = $mid > 0 ? [(float) $r->total_units_low / $mid, (float) $r->total_units_high / $mid] : [1.0, 1.0];
            $byMonth = [];
            foreach ($months as $m) {
                $a = (float) ($algorithmic[$m] ?? 0);
                $b = (float) ($bulk[$r->asin][$m] ?? 0);
                $byMonth[$m] = [round($a + $b), round($a * $lowRatio + $b), round($a * $highRatio + $b)];
            }
            $p = $products[$r->asin] ?? null;
            $rows[] = ['asin' => $r->asin, 'sku' => $p?->sku, 'title' => $p?->title, 'months' => $byMonth];
        }

        $live = ForecastParams::current()->live_model_key;
        $statement = sprintf(
            'Amazon wholesale units by month. Model: PO forecast, %s simulator, demand from %s. Run #%d of %s, horizon %d days. Data: a run is saved only when every Amazon sales day in its window and the inventory are present. Decision support only: nothing is ordered automatically.',
            $run->simulator ?? 'current', DemandEngine::LABELS[$live] ?? $live, $run->id, $runDay->toDateString(), (int) ($run->parameterVersion->horizon_days ?? 0),
        );

        return ['statement' => $statement, 'months' => $months, 'rows' => $rows];
    }

    /** @return list<list<string|int|float|null>> the statement row, the header, then one row per ASIN */
    public function table(array $export): array
    {
        $header = ['ASIN', 'SKU', 'Title'];
        foreach ($export['months'] as $m) {
            array_push($header, "{$m} mean", "{$m} low", "{$m} high");
        }
        $out = [[$export['statement']], $header];
        foreach ($export['rows'] as $r) {
            $line = [$r['asin'], $r['sku'], $r['title']];
            foreach ($export['months'] as $m) {
                array_push($line, ...$r['months'][$m]);
            }
            $out[] = $line;
        }

        return $out;
    }

    public function csv(array $export): string
    {
        $h = fopen('php://temp', 'r+');
        foreach ($this->table($export) as $line) {
            fputcsv($h, $line, escape: '');
        }
        rewind($h);

        return (string) stream_get_contents($h);
    }

    public function xlsx(array $export): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Supply');
        foreach ($this->table($export) as $r => $line) {
            foreach (array_values($line) as $c => $value) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($c + 1).($r + 1))->setValue($value);
            }
        }
        $sheet->getStyle('A2:'.Coordinate::stringFromColumnIndex(3 + 3 * count($export['months'])).'2')->getFont()->setBold(true);
        $sheet->freezePane('D3');
        $path = tempnam(sys_get_temp_dir(), 'supply');
        (new Xlsx($book))->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
