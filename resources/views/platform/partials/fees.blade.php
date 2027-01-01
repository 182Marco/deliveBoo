{{-- Platform fees (Maps tab). One draft in memory: the model, the percentage, the two bracket sets, the cap and the margin.
     "Save" writes the whole draft at once (PUT fees/configuration); "Simulate" reads it (POST fees/preview) and writes nothing.
     jsBack/platform/fees.js builds the brackets from #feeData and shows every error under the input it belongs to. --}}
@php
    $f = fn (string $key, array $r = []) => __("platform.fees.{$key}", $r);
    $pct = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v * 100, 2, '.', ''), '0'), '.');
    // the brackets as the script edits them: the upper limit, and the value (progressive values as percentages)
    $rowsOf = fn ($rows, $scale) => $rows->map(fn ($t) => [
        'from' => (float) $t->from_amount,
        'to' => $t->to_amount === null ? null : (float) $t->to_amount,
        'value' => round((float) $t->value * $scale, 4),
    ])->values()->all();
    $data = [
        'locale' => str_replace('_', '-', app()->getLocale()),
        'urls' => ['save' => route('platform.fees.configuration'), 'preview' => route('platform.fees.preview')],
        'steps' => ['fixed' => 10, 'progressive' => 1000],
        'saved' => [
            'model' => $fees['model'],
            'commission_percent' => $pct($fees['legacyRate']),
            'max_effective_rate' => $pct($fees['cap']),
            'min_margin_per_order' => $fees['margin'] === null ? null : number_format($fees['margin'], 2, '.', ''),
            'fixed' => $rowsOf($fees['fixed'], 1),
            'progressive' => $rowsOf($fees['progressive'], 100),
        ],
        'strings' => [
            'from' => $f('editor.from'), 'to' => $f('editor.to'), 'open' => $f('editor.open'),
            'rate' => $f('editor.rate'), 'removeBracket' => $f('editor.removeBracket'), 'noBracket' => $f('editor.noBracket'),
            'saving' => $f('editor.saving'), 'saved' => $f('editor.saved'), 'saveFailed' => $f('editor.saveFailed'),
            'networkError' => $f('editor.networkError'), 'example' => $f('editor.example'), 'exampleMonthly' => $f('editor.exampleMonthly'),
            'exampleCap' => $f('editor.exampleCap'), 'revenue' => $f('editor.revenue'), 'restaurants' => $f('editor.restaurants'),
            'capHit' => $f('editor.capHit'), 'capNone' => $f('editor.capNone'), 'technical' => $f('editor.technical'),
            'techItem' => $f('editor.techItem'), 'techSaved' => $f('editor.techSaved'), 'techDraft' => $f('editor.techDraft'),
            'techFees' => $f('editor.techFees'), 'techRate' => $f('editor.techRate'), 'techPeriod' => $f('editor.techPeriod'),
            'simulating' => $f('editor.simulating'), 'previewBlocked' => $f('editor.previewBlocked'), 'previewFailed' => $f('editor.previewFailed'),
        ],
    ];
@endphp

<section class="plat-panel plat-fees" id="fees" aria-labelledby="feesTitle" data-fee-panel>
    <div class="plat-panel-head">
        <div>
            <h2 id="feesTitle" class="plat-panel-title">{{ $f('title') }}</h2>
            <p class="plat-note">{{ $f('lead') }}</p>
            <p class="plat-note plat-fee-demo"><strong>{{ $f('demoNote') }}</strong></p>
        </div>
    </div>

    {{-- warnings of the server: the fallback of an invalid model, and a cap and margin that cannot hold together (they never block) --}}
    @foreach ($fees['warnings'] as $warning)
        <div class="ui-notice ui-notice--info" role="status" data-fee-warning>
            <p>{{ $warning }}</p>
        </div>
    @endforeach

    <form class="plat-fee-config" id="feeConfig" novalidate data-fee-config>
        @csrf
        <fieldset class="plat-fee-models">
            <legend class="ui-eyebrow">{{ $f('editor.modelLegend') }}</legend>
            <div class="plat-fee-model-grid">
                @foreach ($fees['models'] as $model)
                    <label @class(['plat-fee-model-card', 'plat-fee-model-card--on' => $model === $fees['model']])>
                        <input type="radio" name="model" value="{{ $model }}" class="plat-fee-model-input" @checked($model === $fees['model']) data-fee-model>
                        <span class="plat-fee-model-text">
                            <span class="plat-fee-model-name">{{ $f('models.'.$model) }}</span>
                            <span class="plat-note">{{ $f('editor.modelDesc.'.$model) }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <div class="plat-fee-editor" data-fee-editor="legacy">
            <x-field name="commission_percent" id="feeCommission" type="number" min="0.01" max="100" step="0.01" inputmode="decimal"
                :label="$f('editor.percentLabel')" :hint="$f('editor.percentHint')" :value="$data['saved']['commission_percent']" />
            <p class="ui-field-error" data-error-for="commission_percent" hidden></p>
        </div>

        <div class="plat-fee-editor" data-fee-editor="fixed">
            <h3 class="plat-fee-title">{{ $f('fixed.title') }}</h3>
            <p class="plat-note">{{ $f('editor.fixedLead') }}</p>
            <ol class="plat-fee-brackets" data-fee-brackets="fixed"></ol>
            <p class="ui-field-error" data-error-set="fixed" hidden></p>
            <button type="button" class="ui-btn ui-btn--outline ui-btn--sm" data-fee-add="fixed"><x-icon name="plus" size="16" /> {{ $f('add') }}</button>
        </div>

        <div class="plat-fee-editor" data-fee-editor="progressive">
            <h3 class="plat-fee-title">{{ $f('progressive.title') }}</h3>
            <p class="plat-note">{{ $f('editor.progressiveLead') }}</p>
            <ol class="plat-fee-brackets" data-fee-brackets="progressive"></ol>
            <p class="ui-field-error" data-error-set="progressive" hidden></p>
            <button type="button" class="ui-btn ui-btn--outline ui-btn--sm" data-fee-add="progressive"><x-icon name="plus" size="16" /> {{ $f('add') }}</button>
        </div>

        <details class="plat-fee-advanced">
            <summary class="plat-fee-title plat-fee-summary">{{ $f('editor.advanced') }}</summary>
            <x-field name="max_effective_rate" id="feeCap" type="number" min="0.01" max="100" step="0.01" inputmode="decimal" :placeholder="$f('constraints.none')"
                :label="$f('editor.capLabel')" :hint="$f('editor.capHint')" :value="$data['saved']['max_effective_rate']" />
            <p class="ui-field-error" data-error-for="max_effective_rate" hidden></p>
            <x-field name="min_margin_per_order" id="feeMargin" type="number" min="0" max="1000" step="0.01" inputmode="decimal" :placeholder="$f('constraints.none')"
                :label="$f('editor.marginLabel')" :hint="$f('editor.marginHint')" :value="$data['saved']['min_margin_per_order']" />
            <p class="ui-field-error" data-error-for="min_margin_per_order" hidden></p>
        </details>

        <div class="plat-fee-actions">
            <span class="plat-note" data-fee-dirty hidden>{{ $f('ui.unsaved') }}</span>
            <span class="plat-note" data-fee-status role="status" aria-live="polite"></span>
            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-fee-cancel>{{ $f('cancel') }}</button>
            <button type="submit" class="ui-btn ui-btn--primary ui-btn--sm">{{ $f('editor.save') }}</button>
        </div>
    </form>

    {{-- simulation: reads the draft above and writes nothing; it never updates by itself --}}
    <div class="plat-fee-preview-bar">
        <button type="button" class="ui-btn ui-btn--outline" data-fee-preview data-action="{{ route('platform.fees.preview') }}">{{ $f('editor.simulate') }}</button>
        <span class="plat-note">{{ $f('editor.previewHint') }}</span>
    </div>
    <div id="feePreview" class="plat-fee-preview" hidden aria-live="polite"></div>

    <script type="application/json" id="feeData">@json($data)</script>
</section>
