<?php

namespace App\Deductions;

use App\Models\Remittance;
use App\Models\RemittanceLine;
use Illuminate\Support\Facades\DB;

/**
 * Saves a payment and its lines. A payment read again (Amazon finishes an
 * in-progress one, or the same export is uploaded twice) has its lines
 * replaced, and what people set on the old lines is kept: a dispute status
 * and note, and a category chosen by hand. Lines are matched by invoice
 * number and amount.
 *
 * When the API returns a payment that was uploaded earlier (same payment
 * number), the API's copy replaces the upload's, keeping the same fields.
 */
final class RemittanceStore
{
    private ?Categorizer $categorizer = null;

    /**
     * @param  array<string, mixed>  $header  remittances columns, source_key and source included
     * @param  list<array<string, mixed>>  $lines  remittance_lines columns, amount signed
     */
    public function save(array $header, array $lines): Remittance
    {
        return DB::transaction(function () use ($header, $lines) {
            $remittance = Remittance::where('source_key', $header['source_key'])->first();
            $previous = $remittance?->lines()->get() ?? collect();

            $upload = null;
            if ($header['source'] === 'api' && ! empty($header['payment_number'])) {
                $upload = Remittance::where('source_key', 'upload:'.$header['payment_number'])->first();
                if ($upload !== null) {
                    $previous = $previous->concat($upload->lines()->get());
                }
            }

            $remittance ??= new Remittance;
            $remittance->fill($header + ['lines_fetched_at' => now()])->save();

            $kept = [];
            foreach ($previous as $line) {
                $kept[self::matchKey($line->invoice_number, $line->amount)][] = $line;
            }

            RemittanceLine::where('remittance_id', $remittance->id)->delete();
            foreach (array_values($lines) as $i => $line) {
                $line['amount'] = round((float) $line['amount'], 2);
                $row = $line + ['remittance_id' => $remittance->id, 'line_no' => $i + 1] + $this->categorizer()->categorize($line) + ['category_source' => 'rule'];
                $row['dispute_status'] = Categories::initialDisputeStatus($row['category']);

                $key = self::matchKey($line['invoice_number'] ?? null, $line['amount']);
                $old = isset($kept[$key]) ? array_shift($kept[$key]) : null;
                if ($old !== null) {
                    if ($old->category_source === 'manual') {
                        $row = array_merge($row, ['category' => $old->category, 'category_source' => 'manual', 'deduction_rule_id' => null, 'nrp_rate_key' => $old->nrp_rate_key]);
                        $row['dispute_status'] = Categories::initialDisputeStatus($old->category);
                    }
                    if ($old->dispute_updated_by !== null || $old->dispute_note !== null) {
                        $row = array_merge($row, ['dispute_status' => $old->dispute_status, 'dispute_note' => $old->dispute_note,
                            'dispute_updated_by' => $old->dispute_updated_by, 'dispute_updated_at' => $old->dispute_updated_at]);
                    }
                }
                RemittanceLine::create($row);
            }

            $upload?->delete();

            return $remittance;
        });
    }

    /**
     * Runs the rules again on every line not categorised by hand, after a
     * rule changes. A dispute status nobody has set follows the new category.
     *
     * @return int lines whose category changed
     */
    public function recategorize(): int
    {
        $this->categorizer = new Categorizer;
        $changed = 0;
        RemittanceLine::where('category_source', 'rule')->chunkById(500, function ($lines) use (&$changed) {
            foreach ($lines as $line) {
                $result = $this->categorizer->categorize($line->only(['amount', 'description', 'invoice_type', 'invoice_number']));
                $line->fill($result);
                if ($line->dispute_updated_by === null && $line->isDirty('category')) {
                    $line->dispute_status = Categories::initialDisputeStatus($line->category);
                }
                if ($line->isDirty()) {
                    $changed += $line->isDirty('category') ? 1 : 0;
                    $line->save();
                }
            }
        });

        return $changed;
    }

    private function categorizer(): Categorizer
    {
        return $this->categorizer ??= new Categorizer;
    }

    private static function matchKey(?string $invoiceNumber, float|string|null $amount): string
    {
        return mb_strtolower(trim((string) $invoiceNumber)).'|'.number_format((float) $amount, 2, '.', '');
    }
}
