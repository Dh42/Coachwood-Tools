{{-- Pricing Intelligence alert settings: the Price Monitor's page, ported onto the new design (Phase 2 plan, step 3). --}}
@php
    [$cronMinute, $cronHour] = array_pad(explode(' ', $task->cron_expression), 2, '0');
    $sendTime = sprintf('%02d:%02d', (int) $cronHour, (int) $cronMinute);
    $commonTimezones = ['America/Toronto', 'America/Winnipeg', 'America/Edmonton', 'America/Vancouver', 'America/Halifax', 'America/St_Johns', 'UTC'];
    if ($task->timezone && ! in_array($task->timezone, $commonTimezones, true)) {
        $commonTimezones[] = $task->timezone;
    }
@endphp
<x-layouts.app title="Pricing Intelligence alert settings" heading="Alert settings" breadcrumb="Amazon · Pricing Intelligence">
    <x-slot:subtitle>{{ __('The daily price alert email (price-monitor:near-cost-alert, also in Admin > Scheduler): every product in the checked categories, from the latest complete scan, to every recipient below at the set time. Nothing is sent if there are no recipients or categories, or nothing matches that day.') }}</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.index') }}">{{ __('Dashboard') }}</a>
    </x-slot:actions>

    <div class="flex flex-col gap-4">
        @unless ($task->enabled)
            <x-notice tone="info" :title="__('The daily email is off in this app')">
                {{ __('The old app still sends it until Pricing Intelligence moves here, so it stays off here to avoid sending it twice. Changes on this page are kept for then, but the old app\'s settings are copied over them every hour until the move. Send test shows what the email would contain today.') }}
            </x-notice>
        @endunless

        <div class="grid gap-4 lg:grid-cols-5">
            <x-card :title="__('Recipients')" class="lg:col-span-3">
                @if ($recipients->isEmpty())
                    <x-notice tone="warn">{{ __('No recipients: the alert has nobody to send to.') }}</x-notice>
                @else
                    <ul class="member-list">
                        @foreach ($recipients as $recipient)
                            <li>
                                <span>{{ $recipient->email }}</span>
                                <button type="button" class="btn btn-sm" data-modal-open="remove-recipient-{{ $recipient->id }}" aria-label="{{ __('Remove :email', ['email' => $recipient->email]) }}">{{ __('Remove') }}</button>
                                <x-modal id="remove-recipient-{{ $recipient->id }}" :title="__('Remove :email from the price alert?', ['email' => $recipient->email])">
                                    <x-slot:footer>
                                        <button type="button" class="btn" data-modal-close>{{ __('Cancel') }}</button>
                                        <form method="post" action="{{ route('tools.pricing-intelligence.alert-settings.recipients.destroy', $recipient) }}">
                                            @csrf
                                            @method('delete')
                                            <button type="submit" class="btn btn-danger">{{ __('Remove') }}</button>
                                        </form>
                                    </x-slot:footer>
                                </x-modal>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <form method="post" action="{{ route('tools.pricing-intelligence.alert-settings.recipients.store') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <div class="grow">
                        <x-form-field name="email" type="email" :label="__('Add a recipient')" :value="old('email')" placeholder="name@example.com" required />
                    </div>
                    <button type="submit" class="btn btn-primary">{{ __('Add recipient') }}</button>
                </form>
            </x-card>

            <x-card :title="__('Categories')" class="lg:col-span-2">
                <p class="muted text-sm">{{ __('The same groups as the dashboard tiles. A product is listed once under each checked category it falls into.') }}</p>
                <form method="post" action="{{ route('tools.pricing-intelligence.alert-settings.categories.update') }}" class="flex flex-col gap-2">
                    @csrf
                    @method('put')
                    <fieldset class="flex flex-col gap-1">
                        <legend class="sr-only">{{ __('Categories') }}</legend>
                        @foreach ($categoryOptions as $key => $option)
                            <label class="check">
                                <input type="checkbox" name="categories[]" value="{{ $key }}" @checked(in_array($key, $setting->categories ?? [], true))>
                                <span>{{ $option['label'] }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    @error('categories.*')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                    <div><button type="submit" class="btn btn-primary">{{ __('Save categories') }}</button></div>
                </form>
            </x-card>
        </div>

        <div class="grid gap-4 lg:grid-cols-5">
            <x-card :title="__('Send time')" class="lg:col-span-3">
                <p class="muted text-sm">{{ __('When the daily email goes out. Now: :time :tz.', ['time' => $sendTime, 'tz' => $task->timezone ?? config('app.timezone')]) }}</p>
                <form method="post" action="{{ route('tools.pricing-intelligence.alert-settings.schedule.update') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    @method('put')
                    <x-form-field name="send_time" type="time" :label="__('Time')" :value="old('send_time', $sendTime)" required />
                    <div class="field">
                        <label for="timezone">{{ __('Timezone') }}</label>
                        <select class="select" name="timezone" id="timezone">
                            @foreach ($commonTimezones as $tz)
                                <option value="{{ $tz }}" @selected(old('timezone', $task->timezone) === $tz)>{{ $tz }}</option>
                            @endforeach
                        </select>
                        @error('timezone')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="btn btn-primary">{{ __('Save send time') }}</button>
                </form>
            </x-card>

            <x-card :title="__('Send test')" class="lg:col-span-2">
                <p class="muted text-sm">{{ __('Sends the email a real run would send right now, from the checked categories and the latest complete scan, to one address of your choice. The recipient list is not changed.') }}</p>
                <form method="post" action="{{ route('tools.pricing-intelligence.alert-settings.test-send') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <div class="grow">
                        <x-form-field name="test_email" type="email" :label="__('Send to')" :value="old('test_email', auth()->user()?->email)" placeholder="name@example.com" required />
                    </div>
                    <button type="submit" class="btn">{{ __('Send test') }}</button>
                </form>
            </x-card>
        </div>
    </div>
</x-layouts.app>
