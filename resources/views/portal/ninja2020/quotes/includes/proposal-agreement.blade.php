@php
    $selection = $quote->backup?->option_selection;
    $configuration = $selection['proposal'] ?? $quote->proposal;
    $offered = $selection['line_items'] ?? [];
    $selected_ids = array_map(fn ($index) => data_get($offered[$index] ?? [], 'quote_item_id'), $selection['selected_options'] ?? []);
@endphp
@if($configuration)
    <section data-proposal-document-state="{{ $selection ? 'selected' : 'offered' }}" style="page-break-before: auto; padding-top: 20px; font-family: sans-serif;">
        <h2>{{ $configuration['title'] ?: ctrans('texts.proposal') }}</h2>
        @if($configuration['introduction'])<p style="white-space: pre-wrap">{{ $configuration['introduction'] }}</p>@endif
        @foreach($configuration['groups'] as $group)
            @foreach($group['options'] as $option)
                @if(! $selection || ! array_diff($option['item_ids'], $selected_ids))
                    <div style="break-inside: avoid; margin-bottom: 16px;">
                        <h3>{{ $group['title'] }}: {{ $option['title'] }}</h3>
                        <p style="white-space: pre-wrap">{{ $option['description'] }}</p>
                        @if(count($group['features']))
                            <table style="width: 100%; border-collapse: collapse;">
                                @foreach($group['features'] as $feature)
                                    @php($value = $option['features'][$feature['id']] ?? false)
                                    <tr><th scope="row" style="text-align: left; padding: 4px;">{{ $feature['label'] }}</th><td style="padding: 4px;">{{ is_bool($value) ? ($value ? ctrans('texts.yes') : ctrans('texts.no')) : $value }}</td></tr>
                                @endforeach
                            </table>
                        @endif
                    </div>
                @endif
            @endforeach
        @endforeach
    </section>
@endif
