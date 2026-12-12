<section class="quote-proposal" aria-label="{{ ctrans('texts.proposal') }}" data-layout="{{ $proposal['configuration']['layout'] }}">
    <style>
        .quote-proposal { --qp-border: #dce3eb; --qp-accent: var(--portal-primary, var(--primary-color, #2563eb)); --qp-soft: #eff6ff; color: #172435; background: #fff; padding: 24px; border: 1px solid var(--qp-border); border-radius: 12px; font: 14px/1.6 system-ui,sans-serif; }
        .quote-proposal * { box-sizing: border-box; }
        .quote-proposal h1,.quote-proposal h2,.quote-proposal h3,.quote-proposal p { margin: 0; }
        .quote-proposal h1 { font-size: 28px; line-height: 1.2; margin-bottom: 12px; }
        .quote-proposal h2,.quote-proposal legend { font-size: 20px; font-weight: 600; }
        .quote-proposal h3 { font-size: 17px; }
        .quote-proposal fieldset { min-width: 0; padding: 0; margin: 28px 0 0; border: 0; }
        .quote-proposal .qp-section { margin-top: 24px; }
        .quote-proposal .qp-muted { color: #526277; }
        .quote-proposal .qp-text { white-space: pre-wrap; overflow-wrap: anywhere; }
        .quote-proposal .qp-plans { display: grid; grid-template-columns: repeat(auto-fit,minmax(min(100%,210px),1fr)); gap: 14px; margin-top: 16px; }
        .quote-proposal .qp-plan { display: flex; flex-direction: column; gap: 12px; padding: 18px; border: 1px solid var(--qp-border); border-radius: 9px; min-width: 0; }
        .quote-proposal .qp-selected { border-color: var(--qp-accent); background: var(--qp-soft); }
        .quote-proposal .qp-price { font-size: 23px; font-weight: 650; font-variant-numeric: tabular-nums; }
        .quote-proposal .qp-badge { font-size: 12px; color: #1e40af; font-weight: 600; }
        .quote-proposal button { font: inherit; min-height: 44px; padding: 8px 13px; border: 1px solid var(--qp-border); border-radius: 6px; background: #fff; color: #172435; }
        .quote-proposal button[aria-pressed=true] { background: var(--qp-accent); border-color: var(--qp-accent); color: #fff; }
        .quote-proposal .qp-select { margin-top: auto; }
        .quote-proposal ul { padding-left: 18px; margin: 0; }
        .quote-proposal .qp-row { display: flex; align-items: baseline; justify-content: space-between; gap: 16px; padding: 12px 0; border-bottom: 1px solid var(--qp-border); }
        .quote-proposal .qp-extra { display: flex; align-items: start; gap: 12px; padding: 12px 0; }
        .quote-proposal input { accent-color: var(--qp-accent); width: 18px; height: 18px; margin-top: 3px; flex-shrink: 0; }
        .quote-proposal .qp-table-wrap { overflow-x: auto; margin-top: 16px; }
        .quote-proposal table { width: 100%; border-collapse: collapse; }
        .quote-proposal th,.quote-proposal td { padding: 12px; border-bottom: 1px solid var(--qp-border); text-align: center; overflow-wrap: anywhere; }
        .quote-proposal th:first-child { text-align: left; }
        .quote-proposal .qp-mobile-features { display: none; }
        .quote-proposal .qp-summary { margin-top: 28px; border-top: 1px solid var(--qp-border); }
        .quote-proposal .qp-list { grid-template-columns: 1fr; }
        @media(max-width:600px) { .quote-proposal { padding: 16px; } .quote-proposal .qp-table-wrap { display: none; } .quote-proposal .qp-mobile-features { display: block; } }
    </style>
    <header>
        <h1>{{ $proposal['configuration']['title'] ?: ctrans('texts.quote') }}</h1>
        @if($proposal['configuration']['introduction'])
            <p class="qp-text qp-muted">{{ $proposal['configuration']['introduction'] }}</p>
        @endif
    </header>

    @if(count($proposal['required']))
        <section class="qp-section" aria-label="{{ ctrans('texts.proposal_always_included') }}">
            <h2>{{ ctrans('texts.proposal_always_included') }}</h2>
            @foreach($proposal['required'] as $item)
                <div class="qp-row"><span><span>{{ $item->product_key ?: strip_tags($item->notes) }}</span><br><span class="qp-muted">{{ $item->quantity }} × {{ $proposal['pricing']['items'][$item->quote_item_id]['unit_price'] }}</span></span><strong>{{ $proposal['pricing']['items'][$item->quote_item_id]['formatted'] }}</strong></div>
            @endforeach
        </section>
    @endif

    @foreach($proposal['groups'] as $group)
        <fieldset wire:key="proposal-group-{{ $group['id'] }}">
            <legend>{{ $group['title'] }}</legend>
            <p class="qp-muted qp-text">{{ $group['description'] }}</p>
            <p class="qp-muted">{{ $group['selection'] === 'single' ? ctrans('texts.proposal_choose_one') : ctrans('texts.proposal_choose_any') }} · {{ $group['required'] ? ctrans('texts.required') : ctrans('texts.optional') }}</p>
            <div class="qp-plans {{ $group['presentation'] === 'list' || $proposal['configuration']['layout'] === 'classic' ? 'qp-list' : '' }}">
                @foreach($group['options'] as $option)
                    <article class="qp-plan {{ $option['selected'] ? 'qp-selected' : '' }}" wire:key="proposal-option-{{ $option['id'] }}">
                        @if(($group['recommended_option_id'] ?? null) === $option['id'])<span class="qp-badge">{{ ctrans('texts.proposal_recommended') }}</span>@endif
                        <h3>{{ $option['title'] }}</h3>
                        <p class="qp-text qp-muted">{{ $option['description'] }}</p>
                        <div><div class="qp-price" data-package-price="{{ $option['id'] }}">{{ $option['price'] }}</div><p class="qp-muted">{{ $proposal['pricing']['includes_tax'] ? ctrans('texts.proposal_price_includes_tax') : ctrans('texts.proposal_price_excludes_tax') }}</p></div>
                        <details><summary>{{ ctrans('texts.proposal_package_contents') }}</summary>@foreach($option['items'] as $item)<div class="qp-row"><span>{{ $item->product_key ?: strip_tags($item->notes) }} × {{ $item->quantity }}</span><span>{{ $proposal['pricing']['items'][$item->quote_item_id]['formatted'] }}</span></div>@endforeach</details>
                        @if(count($group['features']))
                            <ul class="{{ $group['presentation'] === 'comparison' ? 'qp-mobile-features' : '' }}">
                                @foreach($group['features'] as $feature)
                                    @php($value = $option['features'][$feature['id']] ?? false)
                                    <li>{{ $feature['label'] }}: {{ is_bool($value) ? ($value ? '✓' : '—') : $value }}</li>
                                @endforeach
                            </ul>
                        @endif
                        <button type="button" class="qp-select" aria-pressed="{{ $option['selected'] ? 'true' : 'false' }}" data-proposal-option="{{ $option['id'] }}" @if($interactive) wire:click="choosePackage(@js($option['id']))" wire:loading.attr="disabled" @endif>
                            {{ $option['selected'] ? ctrans('texts.selected') : ctrans('texts.select') }} {{ $option['title'] }}
                        </button>
                    </article>
                @endforeach
            </div>
            @if($group['presentation'] === 'comparison' && count($group['features']))
                <div class="qp-table-wrap"><table aria-label="{{ $group['title'] }}"><thead><tr><th scope="col">{{ ctrans('texts.proposal_features') }}</th>@foreach($group['options'] as $option)<th scope="col">{{ $option['title'] }}</th>@endforeach</tr></thead><tbody>
                    @foreach($group['features'] as $feature)
                        <tr><th scope="row">{{ $feature['label'] }}</th>@foreach($group['options'] as $option)@php($value = $option['features'][$feature['id']] ?? false)<td>{{ is_bool($value) ? ($value ? '✓' : '—') : $value }}</td>@endforeach</tr>
                    @endforeach
                </tbody></table></div>
            @endif
        </fieldset>
    @endforeach

    @if(count($proposal['extras']))
        <section class="qp-section"><h2>{{ ctrans('texts.proposal_optional_additions') }}</h2>
            @foreach($proposal['extras'] as $extra)
                <label class="qp-extra" wire:key="proposal-extra-{{ $extra['index'] }}">
                    <input type="checkbox" data-proposal-extra="{{ $extra['index'] }}" @checked($extra['selected']) @if($interactive) wire:click="toggleSelectedOption({{ $extra['index'] }})" wire:loading.attr="disabled" @endif>
                    <span><span>{{ $extra['item']->product_key ?: strip_tags($extra['item']->notes) }}</span><br><span class="qp-muted">{{ $extra['item']->quantity }} × {{ $proposal['pricing']['items'][$extra['item']->quote_item_id]['unit_price'] }}</span></span><strong>{{ $proposal['pricing']['items'][$extra['item']->quote_item_id]['formatted'] }}</strong>
                </label>
            @endforeach
        </section>
    @endif

    <section class="qp-summary" aria-live="polite" aria-label="{{ ctrans('texts.quote_total') }}">
        <h2 style="margin-top:20px">{{ ctrans('texts.proposal_your_selection') }}</h2>
        @if(count($proposal['required']))<div class="qp-row"><span>{{ ctrans('texts.proposal_always_included') }}</span><span>{{ App\Utils\Number::formatMoney(array_sum(array_map(fn ($item) => $proposal['pricing']['items'][$item->quote_item_id]['amount'], $proposal['required'])), $client) }}</span></div>@endif
        @foreach($proposal['groups'] as $group)
            @foreach($group['options'] as $option)
                @if($option['selected'])
                    <div class="qp-row"><span>{{ $option['title'] }}</span><span>{{ $option['price'] }}</span></div>
                @endif
            @endforeach
        @endforeach
        @foreach($proposal['extras'] as $extra)
            @if($extra['selected'])
                <div class="qp-row"><span>{{ $extra['item']->product_key ?: strip_tags($extra['item']->notes) }}</span><span>{{ $proposal['pricing']['items'][$extra['item']->quote_item_id]['formatted'] }}</span></div>
            @endif
        @endforeach
        <div class="qp-row"><span>{{ ctrans('texts.subtotal') }}</span><span>{{ $proposal['subtotal'] }}</span></div>
        @if($proposal['discount'])<div class="qp-row"><span>{{ ctrans('texts.discount') }}</span><span>−{{ $proposal['discount'] }}</span></div>@endif
        @if($proposal['surcharges'])<div class="qp-row"><span>{{ ctrans('texts.surcharge') }}</span><span>{{ $proposal['surcharges'] }}</span></div>@endif
        <div class="qp-row"><span>{{ $proposal['pricing']['includes_tax'] ? ctrans('texts.proposal_included_tax') : ctrans('texts.taxes') }}</span><span>{{ $proposal['taxes'] }}</span></div>
        <div class="qp-row"><strong>{{ ctrans('texts.quote_total') }}</strong><strong class="qp-price">{{ $proposal['total'] }}</strong></div>
        @if($proposal['partial'] > 0)<div class="qp-row"><span>{{ ctrans('texts.partial') }}</span><strong>{{ $proposal['deposit'] }}</strong></div>@endif
    </section>
</section>
