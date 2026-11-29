<?php

namespace App\Services\PurchaseOrders;

use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for the two Cin7 endpoints PO Checker actually reads —
 * both GETs, no writes anywhere (the "send to Cin7" step is a manual CSV
 * import the user does by hand). Built on Laravel's Http facade (not raw
 * curl, unlike the legacy client) so it's fully Http::fake() testable,
 * same reasoning as SpApiClient.
 */
class Cin7Client
{
    /**
     * SerialNumbers — batch/expiry-tracked stock for a SKU, paginated
     * 250/page. Returns the raw decoded rows (each has at least
     * serialnumber/available); parseExpiry()/collateBatches() in
     * Cin7StockService do the interpretation.
     */
    public function fetchBatches(string $cin7Sku): array
    {
        $where = "Code='{$cin7Sku}' AND BranchId=".config('services.cin7.branch_id');
        $all = [];
        $page = 1;

        while (true) {
            $response = Http::withHeaders([
                'Authorization' => 'Basic '.config('services.cin7.api_key'),
                'Content-Type' => 'application/json',
            ])->timeout(15)->get('https://api.cin7.com/api/v1/SerialNumbers', [
                'where' => $where,
                'rows' => 250,
                'page' => $page,
            ]);

            if (! $response->successful()) {
                break;
            }

            $data = $response->json();
            if (! is_array($data) || count($data) === 0) {
                break;
            }

            $all = array_merge($all, $data);
            if (count($data) < 250) {
                break; // last page
            }
            $page++;
        }

        return $all;
    }

    /**
     * Products — fallback for SKUs with no serial/lot tracking at all.
     * Returns available stock for the matching SKU, or null if not found.
     */
    public function fetchNonBatchStock(string $cin7Sku): ?float
    {
        $response = Http::withHeaders([
            'Authorization' => 'Basic '.config('services.cin7.api_key'),
            'Content-Type' => 'application/json',
        ])->timeout(15)->get('https://api.cin7.com/api/v1/Products', [
            'where' => "styleCode='{$cin7Sku}'",
            'rows' => 10,
            'page' => 1,
        ]);

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();
        if (! is_array($data) || empty($data)) {
            return null;
        }

        foreach ($data as $product) {
            foreach ($product['productOptions'] ?? [] as $option) {
                if (strcasecmp(trim($option['code'] ?? ''), $cin7Sku) === 0) {
                    return (float) ($option['stockAvailable'] ?? 0);
                }
            }
        }

        return null;
    }
}
