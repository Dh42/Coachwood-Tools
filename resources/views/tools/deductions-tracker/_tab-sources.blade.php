{{-- The Amazon pulls (deductions:pull, promotions:pull) and the Vendor Central export upload, the fallback (spec 12.1). --}}
@php
    $tone = ['ok' => 'good', 'empty' => 'mute', 'failed' => 'bad', 'running' => 'info', 'stopped' => 'warn'];
    $kinds = ['remittances' => __('Payments (Finance Remittance API)'), 'promotions' => __('Promotion report'), 'coupons' => __('Coupon report')];
@endphp
<x-stat-row id="dt-source-counts" class="stat-row-tight">
    <x-stat-tile :label="__('Payments from Amazon\'s API')" :value="number_format($counts['api'])" />
    <x-stat-tile :label="__('Payments from uploads')" :value="number_format($counts['upload'])" />
    <x-stat-tile :label="__('Promotion rows')" :value="number_format($promotions)" :sub="__('per promotion and ASIN')" />
    <x-stat-tile :label="__('Coupon rows')" :value="number_format($coupons)" :sub="__('per coupon and ASIN')" />
</x-stat-row>

<x-card id="dt-pulls" :title="__('Recent pulls')">
    @if ($pulls->isEmpty())
        <x-empty-state :title="__('No pulls yet')" icon="clock">{{ __('deductions:pull runs at 08:40 UTC and promotions:pull at 08:00 UTC.') }}</x-empty-state>
    @else
        <x-data-table caption="Recent pulls" :filter="false">
            <thead><tr><x-th>{{ __('Started') }}</x-th><x-th>{{ __('What') }}</x-th><x-th>{{ __('Window') }}</x-th><x-th>{{ __('Status') }}</x-th><x-th>{{ __('Counts') }}</x-th><x-th>{{ __('Error') }}</x-th></tr></thead>
            <tbody>
                @foreach ($pulls as $p)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($p->started_at)->format('M j H:i') }}</td>
                        <td>{{ $kinds[$p->kind] ?? $p->kind }}</td>
                        <td class="text-sm">{{ $p->window_from }} – {{ $p->window_to }}</td>
                        <td><x-status-badge :tone="$tone[$p->status] ?? 'mute'">{{ $p->status }}</x-status-badge></td>
                        <td class="text-sm">{{ collect(json_decode((string) $p->counts, true) ?: [])->map(fn ($v, $k) => str_replace('_', ' ', $k).' '.$v)->implode(', ') ?: '—' }}</td>
                        <td class="dt-wrap text-sm">{{ $p->error ?? '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

<x-card id="dt-upload" :title="__('Upload the Vendor Central remittance export')">
    <p class="muted text-sm mt-0">{{ __('Only needed if Amazon\'s API stops working. CSV or Excel, as exported from Vendor Central\'s Payments. A payment already read from the API is left as it is; a payment uploaded twice is replaced, keeping its dispute notes. If the file\'s columns aren\'t recognised, the message lists them.') }}</p>
    @if ($isAdmin)
        <form method="post" action="{{ route('tools.deductions-tracker.upload') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
            @csrf
            <div class="field"><label for="dt-file">{{ __('File') }}</label><input class="input" type="file" id="dt-file" name="file" accept=".csv,.txt,.xlsx,.xls" required></div>
            <button class="btn btn-primary" type="submit">{{ __('Upload') }}</button>
        </form>
    @else
        <p class="text-sm m-0">{{ __('An admin uploads the export.') }}</p>
    @endif
    @if ($uploads->isNotEmpty())
        <x-data-table caption="Uploads" :filter="false" class="mt-3">
            <thead><tr><x-th>{{ __('When') }}</x-th><x-th>{{ __('File') }}</x-th><x-th class="num">{{ __('Payments') }}</x-th><x-th class="num">{{ __('Lines') }}</x-th><x-th>{{ __('By') }}</x-th></tr></thead>
            <tbody>
                @foreach ($uploads as $u)
                    <tr><td>{{ \Illuminate\Support\Carbon::parse($u->created_at)->format('M j, Y H:i') }}</td><td>{{ $u->filename }}</td><td class="num">{{ $u->remittance_count }}</td><td class="num">{{ $u->row_count }}</td><td>{{ $u->uploader ?? '—' }}</td></tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
