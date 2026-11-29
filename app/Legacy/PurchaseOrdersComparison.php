<?php

namespace App\Legacy;

use App\Models\PoClassificationParams;
use App\Models\VcPoLineLatest;
use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Support\Facades\DB;

/**
 * `compare:purchase-orders` (Phase 3, batch 1). Counts and hashes only.
 *
 * - every copied table, hashed on both sides (uploaded files as their MD5)
 * - the classifier: this app's PoClassificationService run on the OLD app's
 *   latest PO lines, holidays and current parameters, line by line against
 *   the old app's stored classification. That proves the port gives the
 *   same answers whatever the two apps' PO pulls look like on the day.
 */
final class PurchaseOrdersComparison
{
    /** @return list<array{section: string, old_rows: int, new_rows: int, old_hash: string, new_hash: string, match: bool}> */
    public function run(): array
    {
        $out = [];
        foreach (PurchaseOrdersImporter::TABLES as $table => $columns) {
            $rows = function (?string $connection) use ($table, $columns) {
                $out = [];
                foreach (DB::connection($connection)->table($table)->orderBy('id')->select($columns)->cursor() as $row) {
                    $row = (array) $row;
                    foreach (['xls_blob', 'forecast_xls_blob'] as $blob) {
                        if (array_key_exists($blob, $row)) {
                            $row[$blob] = $row[$blob] === null ? null : md5((string) $row[$blob]);
                        }
                    }
                    if (isset($row['batches']) && is_string($row['batches'])) {
                        $row['batches'] = json_encode(json_decode($row['batches'], true));
                    }
                    $out[] = RowHasher::normalise($row);
                }

                return $out;
            };
            $out[] = $this->result($table, $rows('legacy'), $rows(null));
        }

        $out[] = $this->classification();

        return $out;
    }

    /** The old app's stored classification against this app's classifier run on the old app's own lines. */
    private function classification(): array
    {
        $legacy = DB::connection('legacy');
        $paramsRow = $legacy->table('po_classification_params')->where('effective_from', '<=', now())->orderByDesc('effective_from')->orderByDesc('id')->first();
        if ($paramsRow === null) {
            return $this->result('classification (no parameters in the old app)', [], []);
        }
        $params = (new PoClassificationParams)->forceFill((array) $paramsRow);
        $holidays = $legacy->table('po_holiday_calendar')->pluck('holiday_date')->mapWithKeys(fn ($d) => [substr((string) $d, 0, 10) => true])->all();

        $model = (new VcPoLineLatest)->setConnection('legacy')->setTable('v_vc_po_lines_latest');
        $lines = $model->newQuery()->orderBy('order_date')->orderBy('po_number')->orderBy('asin')->get();
        $mine = collect((new PoClassificationService)->classify($lines, $params, $holidays)['rows'])
            ->map(fn ($r) => $r['po_number'].'|'.$r['asin'].'|'.$r['line_classification'])->sort()->values()->all();
        $theirs = $legacy->table('po_line_classification')->where('parameter_version_id', $params->id)->get(['po_number', 'asin', 'line_classification'])
            ->map(fn ($r) => $r->po_number.'|'.$r->asin.'|'.$r->line_classification)->sort()->values()->all();

        return $this->result('classification, old app\'s lines (version '.$params->id.')', $theirs, $mine);
    }

    private function result(string $name, array $old, array $new): array
    {
        $oldHash = RowHasher::hash($old);
        $newHash = RowHasher::hash($new);

        return ['section' => $name, 'old_rows' => count($old), 'new_rows' => count($new), 'old_hash' => $oldHash, 'new_hash' => $newHash, 'match' => $oldHash === $newHash];
    }
}
