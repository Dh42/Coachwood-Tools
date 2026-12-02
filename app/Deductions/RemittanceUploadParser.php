<?php

namespace App\Deductions;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Throwable;

/**
 * Reads a Vendor Central remittance export (CSV or Excel): the fallback when
 * the Finance Remittance API isn't available (spec 12.1).
 *
 * Amazon doesn't document the export's columns, so they're found by name
 * from the lists below (case and punctuation ignored), in the first ten
 * rows. An invoice number and an amount are required. A file missing them is
 * refused with the column names it does have, so a new wording can be added
 * here rather than guessed.
 *
 * Lines are grouped into payments by payment number, or by payment date when
 * the file has no payment number.
 */
final class RemittanceUploadParser
{
    public const COLUMNS = [
        'payment_number' => ['payment number', 'payment no', 'payment #', 'payment id', 'remittance number'],
        'payment_date' => ['payment date', 'paid date', 'remittance date'],
        'invoice_number' => ['invoice number', 'invoice no', 'invoice #', 'invoice id', 'invoice'],
        'invoice_date' => ['invoice date', 'invoice issue date'],
        'invoice_type' => ['invoice type', 'transaction type', 'type'],
        'description' => ['description', 'invoice description', 'transaction description', 'reason'],
        'amount' => ['invoice amount', 'total amount', 'amount', 'gross amount'],
        'terms_discount' => ['terms discount taken', 'discount taken', 'terms discount'],
        'amount_paid' => ['amount paid', 'net amount paid', 'paid amount', 'net amount'],
        'vendor_code' => ['vendor code', 'vendor'],
        'po_number' => ['po number', 'purchase order', 'purchase order number', 'po'],
        'currency' => ['currency', 'currency code'],
    ];

    public const REQUIRED = ['invoice_number', 'amount'];

    /**
     * @return list<array{header: array<string, mixed>, lines: list<array<string, mixed>>}>
     *
     * @throws RuntimeException with a message for the page
     */
    public function parse(string $path, ?string $originalName = null): array
    {
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
        } catch (Throwable) {
            throw new RuntimeException(__('The file couldn\'t be read as CSV or Excel.'));
        }
        $rows = $sheet->toArray(null, true, false, false);

        [$headerRow, $map] = $this->findHeader($rows);
        if (! isset($map['payment_number']) && ! isset($map['payment_date'])) {
            throw new RuntimeException(__('No payment number or payment date column. Columns found: :cols.', ['cols' => $this->columnList($rows[$headerRow] ?? [])]));
        }

        $payments = [];
        foreach (array_slice($rows, $headerRow + 1) as $row) {
            $value = fn (string $field) => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';
            $invoice = $value('invoice_number');
            $amount = self::number($value('amount'));
            if ($invoice === '' || $amount === null) {
                continue;
            }
            $paymentDate = self::date($value('payment_date'));
            $paymentNumber = $value('payment_number');
            $key = $paymentNumber !== '' ? $paymentNumber : 'date:'.($paymentDate ?? 'unknown');
            if (! isset($payments[$key])) {
                if ($paymentDate === null && $paymentNumber === '') {
                    continue;
                }
                $payments[$key] = ['header' => [
                    'source_key' => 'upload:'.$key, 'source' => 'upload', 'unique_payment_id' => null,
                    'payment_number' => $paymentNumber !== '' ? mb_substr($paymentNumber, 0, 60) : null,
                    'payment_date' => $paymentDate, 'payment_amount' => 0.0, 'currency' => $value('currency') ?: null,
                    'remittance_status' => null, 'payment_method' => null, 'line_count' => 0, 'vendor_codes' => null,
                ], 'lines' => []];
            }
            $paid = self::number($value('amount_paid'));
            $terms = self::number($value('terms_discount'));
            $payments[$key]['header']['payment_date'] ??= $paymentDate;
            $payments[$key]['header']['payment_amount'] += $paid ?? $amount;
            $payments[$key]['header']['line_count']++;
            $payments[$key]['lines'][] = [
                'invoice_number' => mb_substr($invoice, 0, 80), 'invoice_date' => self::date($value('invoice_date')),
                'invoice_type' => mb_substr($value('invoice_type'), 0, 40) ?: null, 'description' => mb_substr($value('description'), 0, 255) ?: null,
                'payment_terms' => null, 'vendor_code' => mb_substr($value('vendor_code'), 0, 20) ?: null, 'po_number' => mb_substr($value('po_number'), 0, 40) ?: null,
                'amount' => $amount, 'tax_amount' => null, 'withholding_amount' => null, 'terms_discount' => $terms !== null ? abs($terms) : null,
                'amount_paid' => $paid, 'currency' => $value('currency') ?: null,
            ];
        }

        $payments = array_values(array_filter($payments, fn ($p) => $p['header']['payment_date'] !== null));
        if ($payments === []) {
            throw new RuntimeException(__('No lines with an invoice number, an amount and a payment date were found under the header row.'));
        }

        return $payments;
    }

    /** @return array{0: int, 1: array<string, int>} header row index, field => column index */
    private function findHeader(array $rows): array
    {
        foreach (array_slice($rows, 0, 10, true) as $index => $row) {
            $map = [];
            foreach ($row as $col => $cell) {
                $name = self::normalise((string) $cell);
                foreach (self::COLUMNS as $field => $names) {
                    if (! isset($map[$field]) && in_array($name, $names, true)) {
                        $map[$field] = $col;
                        break;
                    }
                }
            }
            if (count(array_intersect_key($map, array_flip(self::REQUIRED))) === count(self::REQUIRED)) {
                return [$index, $map];
            }
        }

        throw new RuntimeException(__('No invoice number and amount columns in the first ten rows. Columns found: :cols.', ['cols' => $this->columnList($rows[0] ?? [])]));
    }

    private function columnList(array $row): string
    {
        $names = array_values(array_filter(array_map(fn ($c) => trim((string) $c), $row), fn ($c) => $c !== ''));

        return $names === [] ? __('none') : mb_substr(implode(', ', $names), 0, 400);
    }

    private static function normalise(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9#]+/', ' ', mb_strtolower($name))));
    }

    /** "(1,234.50)", "-1234.5", "$1,234.50", "1 234,50" → float */
    public static function number(string $value): ?float
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $negative = str_starts_with($value, '(') && str_ends_with($value, ')') || str_contains($value, '-');
        $digits = preg_replace('/[^0-9.,]/', '', $value);
        if (preg_match('/,\d{2}$/', $digits) && ! str_contains($digits, '.')) {
            $digits = str_replace(',', '.', $digits);
        }
        $digits = str_replace(',', '', $digits);
        if ($digits === '' || ! is_numeric($digits)) {
            return null;
        }

        return ($negative ? -1 : 1) * (float) $digits;
    }

    private static function date(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
            return CarbonImmutable::create(1899, 12, 30)->addDays((int) $value)->toDateString();
        }
        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
