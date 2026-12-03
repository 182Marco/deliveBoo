{{-- what was left out and added on an order line (order_plate.options, .claude/plans/PIANO_PERSONALIZZAZIONE.md) --}}
@props(['options' => null])
@if ($options)
    <span {{ $attributes->merge(['class' => 'adm-line-options']) }}>{{ collect($options['removed'] ?? [])->map(fn ($e) => __('site.customize.without', ['name' => $e['name']]))
        ->merge(collect($options['added'] ?? [])->map(fn ($e) => $e['quantity'] > 1
            ? __('site.customize.addedMany', ['name' => $e['name'], 'count' => $e['quantity']])
            : __('site.customize.added', ['name' => $e['name']])))
        ->implode(' · ') }}</span>
@endif
