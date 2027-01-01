{{-- Platform fees in force, read-only (set by the platform admin: platform/partials/fees). Never a form. --}}
@php
    $f = fn (string $key, array $r = []) => __("partner.fees.{$key}", $r);
    $euro = fn ($v) => '€'.number_format((float) $v, 2);
    $pct = fn ($v) => rtrim(rtrim(number_format((float) $v * 100, 2), '0'), '.').'%';
    $range = fn ($t) => $t->to_amount === null
        ? __('platform.fees.rangeFrom', ['from' => $euro($t->from_amount)])
        : __('platform.fees.rangeBetween', ['from' => $euro($t->from_amount), 'to' => $euro($t->to_amount)]);
    $model = $fees['warnings'] && in_array('fallback', $fees['warnings'], true) ? 'legacy' : $fees['model'];
    $kinds = [];
    if (in_array($model, ['fixed', 'combined'], true)) {
        $kinds['fixed'] = [$fees['fixed'], $euro];
    }
    if (in_array($model, ['progressive', 'combined'], true)) {
        $kinds['progressive'] = [$fees['progressive'], $pct];
    }
@endphp
<section class="plat-panel plat-fees plat-fees--readonly" aria-labelledby="partnerFeesTitle">
    <h2 id="partnerFeesTitle" class="plat-panel-title">{{ $f('title') }} · {{ __('platform.fees.models.'.$model) }}</h2>
    <p class="plat-note">{{ $f('lead') }}</p>
    <p class="plat-note"><strong>{{ __('platform.fees.demoNote') }}</strong> {{ __('platform.fees.formula.'.$model) }}</p>
    @if ($model === 'legacy')
        <p>{{ $f('legacy', ['rate' => $pct($fees['legacyRate'])]) }}</p>
    @else
        <div class="plat-fee-grid">
            @foreach ($kinds as $kind => [$rows, $show])
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <caption class="plat-fee-title">{{ __('platform.fees.'.$kind.'.title') }}</caption>
                        <thead><tr>
                            <th class="ui-th" scope="col">{{ __('platform.fees.'.$kind.'.colRange') }}</th>
                            <th class="ui-th ui-th--num" scope="col">{{ __('platform.fees.'.$kind.'.colValue') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($rows as $tier)
                                <tr><td class="ui-td">{{ $range($tier) }}</td><td class="ui-td ui-td--num">{{ $show($tier->value) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </div>
        <p class="plat-note">{{ $fees['cap'] === null ? $f('noCap') : $f('cap', ['rate' => $pct($fees['cap'])]) }}</p>
    @endif
</section>
