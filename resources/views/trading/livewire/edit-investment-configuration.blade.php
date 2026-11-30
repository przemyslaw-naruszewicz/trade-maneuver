<div>
    <header class="page-header">
        <h1 class="page-title">Investment configuration</h1>
        <p class="page-lede">Changes apply only to trade signals evaluated afterwards. Existing orders keep their settings snapshot.</p>
    </header>

    @if ($notice !== null)
        <div class="notice notice-attention mt-8" role="alert" data-save-notice>
            <p>{{ $notice }}</p>
            <a class="btn btn-secondary" href="{{ route('panel.investment-configuration') }}">Reload</a>
        </div>
    @endif

    @if ($investmentConfiguration === null)
        <p class="mt-10 text-sm text-ink-muted">No investment configuration exists yet.</p>
    @else
        <dl class="mt-10 grid grid-cols-[repeat(auto-fit,minmax(min(14rem,100%),1fr))] gap-x-8 gap-y-6" data-read-only-values>
            <div><dt class="caption">Reference</dt><dd class="read-only-value">{{ $investmentConfiguration->reference }}</dd></div>
            <div><dt class="caption">Currency</dt><dd class="read-only-value">{{ $investmentConfiguration->currency }}</dd></div>
            <div><dt class="caption">Brokerage account</dt><dd class="read-only-value">{{ $investmentConfiguration->brokerage_account }}</dd></div>
        </dl>

        <form class="mt-14 grid max-w-3xl gap-10" wire:submit="save" aria-label="Edit the investment configuration">
            <div class="grid grid-cols-[repeat(auto-fit,minmax(min(14rem,100%),1fr))] gap-x-8 gap-y-8">
                <div data-field="order-amount">
                    <label class="field-label" for="order-amount">Order amount</label>
                    @error('orderAmount')
                        <div class="input-addon"><input class="input input-invalid" id="order-amount" inputmode="decimal" wire:model="orderAmount" aria-invalid="true" aria-describedby="order-amount-error"><span class="note">{{ $investmentConfiguration->currency }}</span></div>
                        <p class="field-error" id="order-amount-error">{{ $message }}</p>
                    @else
                        <div class="input-addon"><input class="input" id="order-amount" inputmode="decimal" wire:model="orderAmount"><span class="note">{{ $investmentConfiguration->currency }}</span></div>
                        <p class="field-hint">Greater than zero, with at most two decimal places.</p>
                    @enderror
                </div>
                <div data-field="limit-price-tolerance">
                    <label class="field-label" for="limit-price-tolerance">Limit price tolerance</label>
                    @error('limitPriceTolerance')
                        <div class="input-addon"><input class="input input-invalid" id="limit-price-tolerance" inputmode="decimal" wire:model="limitPriceTolerance" aria-invalid="true" aria-describedby="limit-price-tolerance-error"><span class="note">%</span></div>
                        <p class="field-error" id="limit-price-tolerance-error">{{ $message }}</p>
                    @else
                        <div class="input-addon"><input class="input" id="limit-price-tolerance" inputmode="decimal" wire:model="limitPriceTolerance"><span class="note">%</span></div>
                        <p class="field-hint">From 0 % to 5 % inclusive.</p>
                    @enderror
                </div>
            </div>

            <fieldset @error('authorizedAnalyticsApplications') aria-describedby="authorized-analytics-applications-error" @enderror>
                <legend class="field-label">Authorized analytics applications</legend>
                <div class="border-t border-line">
                    @foreach ($analyticsApplications as $analyticsApplication)
                        <label class="flex min-h-11 cursor-pointer items-center gap-3 border-b border-line text-sm" for="app-{{ $analyticsApplication }}" wire:key="app-{{ $analyticsApplication }}">
                            <input class="size-4 accent-accent" id="app-{{ $analyticsApplication }}" type="checkbox" value="{{ $analyticsApplication }}" wire:model="authorizedAnalyticsApplications">
                            <span class="font-mono">{{ $analyticsApplication }}</span>
                        </label>
                    @endforeach
                </div>
                @error('authorizedAnalyticsApplications')
                    <p class="field-error" id="authorized-analytics-applications-error">{{ $message }}</p>
                @enderror
                <p class="field-hint">Later trade signals from a removed analytics application end with SignalRejected. Existing orders are not affected.</p>
            </fieldset>

            <div class="flex flex-wrap items-center gap-4">
                <button class="btn btn-primary" type="submit">Save changes</button>
            </div>
        </form>
    @endif
</div>
