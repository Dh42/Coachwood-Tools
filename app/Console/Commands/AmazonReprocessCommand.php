<?php

namespace App\Console\Commands;

use App\Amazon\Ingestion\IngestionPipeline;
use App\Amazon\Ingestion\SourceRegistry;
use App\Amazon\Ingestion\Window;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Reads the documents already saved for one source again, with the current
 * parser, and publishes them through the pipeline as new ledger requests
 * (source_system `reprocess`). For a parser fix: nothing is fetched from
 * Amazon. Oldest first, so the newest document still wins.
 */
class AmazonReprocessCommand extends Command
{
    protected $signature = 'amazon:reprocess
        {source : The source key, e.g. data-kiosk-daily}
        {--from= : Only documents covering this day (Y-m-d) or later}
        {--to= : Only documents covering this day (Y-m-d) or earlier}';

    protected $description = 'Re-reads saved Amazon documents with the current parser (no Amazon calls)';

    public function handle(IngestionPipeline $pipeline): int
    {
        $source = SourceRegistry::get((string) $this->argument('source'));
        $requests = DB::table('amazon_report_requests')->where('source_key', $source->key())->where('status', 'done')
            ->where('source_system', '!=', 'reprocess')->whereNotNull('document_path')
            ->when($this->option('from'), fn ($q, $from) => $q->where('requested_to', '>=', $from))
            ->when($this->option('to'), fn ($q, $to) => $q->where('requested_from', '<=', $to))
            ->orderBy('id')->get();

        $this->info(count($requests).' saved document(s) for '.$source->key().'.');
        $missing = 0;
        foreach ($requests as $request) {
            if (! Storage::disk('local')->exists($request->document_path)) {
                $this->warn("  request #{$request->id}: its document is gone; skipped.");
                $missing++;

                continue;
            }
            $result = $pipeline->ingestFile($source, Window::of($request->requested_from, $request->requested_to), $request->document_path, 'reprocess');
            $tally = array_count_values($result['periods']);
            ksort($tally);
            $this->line(sprintf('  #%d %s to %s: %d row(s); periods: %s', $request->id, substr((string) $request->requested_from, 0, 10), substr((string) $request->requested_to, 0, 10), $result['rows'],
                implode(', ', array_map(fn ($s, $n) => "{$n} {$s}", array_keys($tally), $tally))));
        }

        return $missing > 0 ? self::FAILURE : self::SUCCESS;
    }
}
