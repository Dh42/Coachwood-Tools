<?php

namespace App\Http\Controllers\Tools;

use App\Deductions\Categories;
use App\Deductions\DeductionStats;
use App\Deductions\RemittanceStore;
use App\Deductions\RemittanceUploadParser;
use App\Http\Controllers\Controller;
use App\Models\DeductionRule;
use App\Models\NrpDeductionRate;
use App\Models\RemittanceLine;
use App\Services\Nrp\NrpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Deductions Tracker (Phase 4, batch 2; spec 12.1): what Amazon paid and
 * deducted, by month and category, against Net Realized Price's rate boxes,
 * and each deduction's dispute status.
 *
 * Anyone with access sets a line's dispute status and note (disputes are
 * still filed in Vendor Central, decision 2026-12-01). Only admins change a
 * line's category, the categorising rules, or upload an export, since those
 * change the rates [A].
 */
class DeductionsTrackerController extends Controller
{
    public const TABS = ['overview', 'undisputed', 'lines', 'rules', 'sources'];

    public function index(Request $request, DeductionStats $stats): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'overview';
        $data = [
            'tab' => $tab, 'isAdmin' => $request->user()->hasRole('admin'),
            'lastPull' => DB::table('finance_pulls')->where('kind', 'remittances')->whereIn('status', ['ok', 'empty'])->max('finished_at'),
            'hasData' => DB::table('remittances')->exists(),
        ];

        return view('tools.deductions-tracker.index', $data + match ($tab) {
            'overview' => $this->overview($stats),
            'undisputed' => $this->undisputed($request, $stats),
            'lines' => $this->lines($request),
            'rules' => $this->rules(),
            'sources' => $this->sources(),
        });
    }

    /** @return array<string, mixed> */
    private function overview(DeductionStats $stats): array
    {
        $rates = app(NrpService::class)->currentRates();

        return [
            'monthly' => $stats->monthly(12), 'actual' => $stats->actualNrpRates(3),
            'modelled' => collect(Categories::NRP_RATE_KEYS)->mapWithKeys(fn ($k) => [$k => isset($rates[$k]) ? (float) $rates[$k]->rate_pct : null])->all(),
            'modelledBase' => collect($rates)->map(fn (NrpDeductionRate $r) => $r->base_type)->all(),
            'undisputedTotals' => DB::table('remittance_lines')->where('dispute_status', 'undisputed')
                ->selectRaw('category, COUNT(*) AS n, SUM(ABS(amount)) AS total')->groupBy('category')->get()->keyBy('category'),
        ];
    }

    /** @return array<string, mixed> */
    private function undisputed(Request $request, DeductionStats $stats): array
    {
        $category = in_array($request->query('category'), Categories::DEDUCTIONS, true) ? $request->query('category') : null;

        return ['lines' => $stats->undisputed($category), 'category' => $category];
    }

    /** @return array<string, mixed> */
    private function lines(Request $request): array
    {
        $category = array_key_exists((string) $request->query('category'), Categories::LABELS) ? (string) $request->query('category') : null;
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? (string) $request->query('month') : null;
        $search = mb_substr(trim((string) $request->query('q')), 0, 80);

        $lines = RemittanceLine::query()->join('remittances as r', 'r.id', '=', 'remittance_lines.remittance_id')
            ->select('remittance_lines.*', 'r.payment_date', 'r.payment_number', 'r.source')
            ->when($category !== null, fn ($q) => $q->where('remittance_lines.category', $category))
            ->when($month !== null, fn ($q) => $q->whereBetween('r.payment_date', [$month.'-01', date('Y-m-t', strtotime($month.'-01'))]))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('remittance_lines.invoice_number', 'like', '%'.$search.'%')
                ->orWhere('remittance_lines.description', 'like', '%'.$search.'%')->orWhere('r.payment_number', 'like', '%'.$search.'%')))
            ->orderByDesc('r.payment_date')->orderBy('remittance_lines.id')
            ->paginate(100)->withQueryString();

        return ['lines' => $lines, 'category' => $category, 'month' => $month, 'search' => $search,
            'months' => DB::table('remittances')->selectRaw('DISTINCT substr(payment_date, 1, 7) AS m')->orderByDesc('m')->limit(24)->pluck('m')];
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'rules' => DeductionRule::orderBy('priority')->orderBy('id')->get(),
            'uncategorised' => DB::table('remittance_lines')->where('category', 'other')->where('category_source', 'rule')
                ->selectRaw('description, invoice_type, COUNT(*) AS n, SUM(ABS(amount)) AS total')->groupBy('description', 'invoice_type')
                ->orderByDesc('total')->limit(50)->get(),
        ];
    }

    /** @return array<string, mixed> */
    private function sources(): array
    {
        return [
            'pulls' => DB::table('finance_pulls')->orderByDesc('id')->limit(20)->get(),
            'uploads' => DB::table('deduction_uploads')->leftJoin('users', 'users.id', '=', 'deduction_uploads.uploaded_by')
                ->orderByDesc('deduction_uploads.id')->limit(10)->get(['deduction_uploads.*', 'users.name as uploader']),
            'counts' => ['api' => DB::table('remittances')->where('source', 'api')->count(), 'upload' => DB::table('remittances')->where('source', 'upload')->count()],
            'promotions' => DB::table('promotion_performance')->count(), 'coupons' => DB::table('coupon_performance')->count(),
        ];
    }

    public function updateLine(Request $request, RemittanceLine $line): RedirectResponse
    {
        $data = $request->validate([
            'dispute_status' => ['nullable', Rule::in(array_keys(Categories::DISPUTE_STATUSES))],
            'dispute_note' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', Rule::in(array_keys(Categories::LABELS))],
        ]);

        if (($data['category'] ?? null) !== null && $data['category'] !== $line->category) {
            abort_unless($request->user()->hasRole('admin'), 403);
            $line->fill(['category' => $data['category'], 'category_source' => 'manual', 'deduction_rule_id' => null,
                'nrp_rate_key' => in_array($data['category'], Categories::CONTRACTUAL, true) ? $line->nrp_rate_key : null]);
            if ($line->dispute_updated_by === null) {
                $line->dispute_status = Categories::initialDisputeStatus($data['category']);
            }
        }
        if ($line->isDeduction() && array_key_exists('dispute_status', $data) && $data['dispute_status'] !== null
            && ($data['dispute_status'] !== $line->dispute_status || ($data['dispute_note'] ?? null) !== $line->dispute_note)) {
            $line->fill(['dispute_status' => $data['dispute_status'], 'dispute_note' => $data['dispute_note'] ?? null,
                'dispute_updated_by' => $request->user()->id, 'dispute_updated_at' => now()]);
        }
        $line->save();

        return back()->with('status', __('Line :inv saved.', ['inv' => $line->invoice_number ?? '#'.$line->line_no]));
    }

    public function storeRule(Request $request, RemittanceStore $store): RedirectResponse
    {
        $this->adminOnly($request);
        DeductionRule::create($this->validateRule($request) + ['created_by' => $request->user()->id, 'active' => true]);
        $changed = $store->recategorize();

        return redirect()->route('tools.deductions-tracker.index', ['tab' => 'rules'])->with('status', trans_choice('Rule added. :n line changed category.|Rule added. :n lines changed category.', $changed, ['n' => $changed]));
    }

    public function updateRule(Request $request, DeductionRule $rule, RemittanceStore $store): RedirectResponse
    {
        $this->adminOnly($request);
        $rule->update($this->validateRule($request) + ['active' => $request->boolean('active')]);
        $changed = $store->recategorize();

        return redirect()->route('tools.deductions-tracker.index', ['tab' => 'rules'])->with('status', trans_choice('Rule saved. :n line changed category.|Rule saved. :n lines changed category.', $changed, ['n' => $changed]));
    }

    public function destroyRule(Request $request, DeductionRule $rule, RemittanceStore $store): RedirectResponse
    {
        $this->adminOnly($request);
        $rule->delete();
        $changed = $store->recategorize();

        return redirect()->route('tools.deductions-tracker.index', ['tab' => 'rules'])->with('status', trans_choice('Rule removed. :n line changed category.|Rule removed. :n lines changed category.', $changed, ['n' => $changed]));
    }

    public function upload(Request $request, RemittanceUploadParser $parser, RemittanceStore $store): RedirectResponse
    {
        $this->adminOnly($request);
        $request->validate(['file' => ['required', 'file', 'max:20480', 'mimes:csv,txt,xlsx,xls']]);
        $file = $request->file('file');

        try {
            $payments = $parser->parse($file->getRealPath(), $file->getClientOriginalName());
        } catch (RuntimeException $e) {
            return redirect()->route('tools.deductions-tracker.index', ['tab' => 'sources'])->with('error', $e->getMessage());
        }

        $uploadId = DB::table('deduction_uploads')->insertGetId(['filename' => mb_substr($file->getClientOriginalName(), 0, 255), 'uploaded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $rows = 0;
        $skipped = 0;
        foreach ($payments as $payment) {
            // The API's copy of a payment wins over an upload of it.
            if ($payment['header']['payment_number'] !== null && DB::table('remittances')->where('source', 'api')->where('payment_number', $payment['header']['payment_number'])->exists()) {
                $skipped++;

                continue;
            }
            $store->save($payment['header'] + ['upload_id' => $uploadId], $payment['lines']);
            $rows += count($payment['lines']);
        }
        DB::table('deduction_uploads')->where('id', $uploadId)->update(['row_count' => $rows, 'remittance_count' => count($payments) - $skipped]);

        return redirect()->route('tools.deductions-tracker.index', ['tab' => 'sources'])->with('status',
            __(':p payment(s) with :r line(s) read from the file.', ['p' => count($payments) - $skipped, 'r' => $rows])
            .($skipped > 0 ? ' '.__(':s already came from Amazon\'s API and were left as they are.', ['s' => $skipped]) : ''));
    }

    /** @return array<string, mixed> */
    private function validateRule(Request $request): array
    {
        return $request->validate([
            'field' => ['required', Rule::in(array_keys(DeductionRule::FIELDS))],
            'match' => ['required', Rule::in(array_keys(DeductionRule::MATCHES))],
            'pattern' => ['required', 'string', 'max:80'],
            'category' => ['required', Rule::in(Categories::DEDUCTIONS)],
            'nrp_rate_key' => ['nullable', Rule::in(array_diff(Categories::NRP_RATE_KEYS, ['early_pay']))],
            'priority' => ['required', 'integer', 'min:1', 'max:9999'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function adminOnly(Request $request): void
    {
        abort_unless($request->user()->hasRole('admin'), 403);
    }
}
