<?php

namespace App\Console\Commands;

use App\Amazon\Ingestion\IngestionPipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Publishes a quarantined period after a person has checked it (spec 6.1:
 * unexplained large changes are quarantined, not published). The same can
 * be done from the Data Reliability page.
 */
class AmazonIngestReleaseCommand extends Command
{
    protected $signature = 'amazon:ingest-release {coverage : The coverage id shown on Data Reliability}';

    protected $description = 'Publishes one quarantined period of Amazon data from its stored document';

    public function handle(IngestionPipeline $pipeline): int
    {
        $id = (int) $this->argument('coverage');
        $pipeline->release($id);
        $row = DB::table('amazon_ingestion_coverage')->find($id);
        $this->info("Coverage #{$id} ({$row->metric_family}, {$row->period_start}) published as {$row->status}.");

        return self::SUCCESS;
    }
}
