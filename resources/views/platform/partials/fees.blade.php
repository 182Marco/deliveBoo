{{-- Platform fees (Maps tab). One editor per kind: the whole set of a kind is saved at once (PUT {kind}/set); the preview
     posts the proposal and writes nothing (POST preview). Errors sit under the input that has to change.
     jsBack/platform/fees.js wires rows, unsaved state and preview. --}}
@php
    $f = fn (string $key, array $r = []) => __("platform.fees.{$key}", $r);
    $euro = fn ($v) => '€'.number_format((float) $v, 2);
    $pct = fn ($v) => rtrim(rtrim(number_format((float) $v * 100, 2), '0'), '.').'%';
    $sets = [
        'fixed' => [
            'rows' => $fees['fixed'],
            'value' => fn ($t) => number_format((float) $t->value, 2, '.', ''),
            'unit' => $f('ui.unitFixed'),
            'max' => 1000,
        ],
        'progressive' => [
            'rows' => $fees['progressive'],
            'value' => fn ($t) => rtrim(rtrim(number_format((float) $t->value * 100, 2, '.', ''), '0'), '.'),
            'unit' => $f('ui.unitProgressive'),
            'max' => 100,
        ],
    ];
    $strings = [
        'unsaved' => $f('ui.unsaved'), 'noLimit' => $f('ui.noLimit'), 'remove' => $f('ui.remove'),
        'previewSaved' => $f('ui.previewSaved'), 'previewProposed' => $f('ui.previewProposed'), 'previewFees' => $f('ui.previewFees'),
        'previewRate' => $f('ui.previewRate'), 'previewDelta' => $f('ui.previewDelta'), 'previewTop' => $f('ui.previewTop'),
        'previewErrors' => $f('ui.previewErrors'), 'previewWarnings' => $f('ui.previewWarnings'), 'previewOk' => $f('ui.previewOk'),
        'previewBlocked' => $f('ui.previewBlocked'), 'previewFailed' => $f('ui.previewFailed'), 'row' => $f('ui.row'),
        'field' => $f('ui.field'), 'from_amount' => $f('ui.from'), 'to_amount' => $f('ui.to'), 'value' => $f('ui.value'),
        'fixed' => $f('fixed.title'), 'progressive' => $f('progressive.title'), 'noDelta' => $f('ui.noDelta'),
        'disclosure' => $f('ui.previewDisclosure'),
    ];
@endphp

<section class="plat-panel plat-fees" id="fees" aria-labelledby="feesTitle" data-fee-panel>
    <div class="plat-panel-head">
        <div>
            <h2 id="feesTitle" class="plat-panel-title">{{ $f('title') }}</h2>
            <p class="plat-note">{{ $f('lead') }}</p>
            <p class="plat-note plat-fee-demo"><strong>{{ $f('demoNote') }}</strong></p>
        </div>
        <form class="plat-fee-model" method="POST" action="{{ route('platform.fees.model') }}">
            @csrf
            @method('PUT')
            <label class="ui-label" for="feeModel">{{ $f('modelLabel') }}</label>
            <select id="feeModel" name="model" class="ui-input plat-fee-select" data-fee-model>
                @foreach ($fees['models'] as $model)
                    <option value="{{ $model }}" @selected($model === $fees['model'])>{{ $f('models.'.$model) }}</option>
                @endforeach
            </select>
            <button type="submit" class="ui-btn ui-btn--outline ui-btn--sm">{{ $f('modelSave') }}</button>
        </form>
    </div>

    <p class="plat-note" data-fee-formula><span class="ui-eyebrow">{{ $f('ui.activeModel') }}</span> <strong>{{ $f('models.'.$fees['applied']) }}</strong> — {{ $f('formula.'.$fees['applied']) }}</p>

    {{-- errors that are not on one input: activation of the model, an empty set in use, and so on --}}
    @php($summary = collect($errors->messages())->reject(fn ($m, $key) => str_contains($key, '.') || in_array($key, ['max_effective_rate', 'min_margin_per_order'])))
    @if ($summary->isNotEmpty())
        <div class="ui-notice ui-notice--error" role="alert">
            @foreach ($summary->flatten() as $message)
                <p>{{ $message }}</p>
            @endforeach
        </div>
    @endif
    @foreach ($fees['warnings'] as $warning)
        <div class="ui-notice ui-notice--info" role="status" data-fee-warning>
            <p>{{ $warning }}</p>
        </div>
    @endforeach

    <div class="plat-fee-grid">
        @foreach ($sets as $kind => $cfg)
            @php($rows = old($kind) !== null ? collect(old($kind))->map(fn ($r) => ['from' => $r['from_amount'] ?? '', 'to' => $r['to_amount'] ?? '', 'value' => $r['value'] ?? ''])->values()->all() : $cfg['rows']->map(fn ($t) => ['from' => number_format((float) $t->from_amount, 2, '.', ''), 'to' => $t->to_amount === null ? '' : number_format((float) $t->to_amount, 2, '.', ''), 'value' => ($cfg['value'])($t)])->all())
            <section class="plat-fee-section" aria-labelledby="fees-{{ $kind }}" data-fee-kind="{{ $kind }}">
                <div class="plat-panel-head">
                    <div>
                        <h3 id="fees-{{ $kind }}" class="plat-fee-title">
                            {{ $f($kind.'.title') }}
                            <span class="ui-badge {{ $fees['inUse'][$kind] ? 'ui-badge--basil' : '' }}" data-fee-state="{{ $fees['inUse'][$kind] ? 'in-use' : 'not-in-use' }}">{{ $fees['inUse'][$kind] ? $f('inUse') : $f('notInUse') }}</span>
                        </h3>
                        <p class="plat-note">{{ $f($kind.'.lead') }}</p>
                    </div>
                </div>

                <form method="POST" action="{{ route('platform.fees.replace', $kind) }}" class="plat-fee-set" data-fee-set data-kind="{{ $kind }}" novalidate>
                    @csrf
                    @method('PUT')
                    @error($kind)
                        <div class="ui-notice ui-notice--error" role="alert"><p>{{ $message }}</p></div>
                    @enderror
                    <div class="ui-table-wrap">
                        <table class="ui-table plat-fee-table">
                            <thead>
                                <tr>
                                    <th class="ui-th" scope="col">{{ $f('ui.from') }}</th>
                                    <th class="ui-th" scope="col">{{ $f('ui.to') }}</th>
                                    <th class="ui-th ui-th--num" scope="col">{{ $f('ui.value') }} <span class="plat-note">{{ $cfg['unit'] }}</span></th>
                                    <th class="ui-th" scope="col"><span class="ui-sr-only">{{ $f('ui.remove') }}</span></th>
                                </tr>
                            </thead>
                            <tbody data-fee-rows>
                                @foreach ($rows as $i => $r)
                                    @include('platform.partials.fee-row', ['kind' => $kind, 'i' => $i, 'r' => $r, 'max' => $cfg['max']])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    {{-- blank row copied by "Add" (the index placeholder is replaced by the script) --}}
                    <template data-fee-template>
                        @include('platform.partials.fee-row', ['kind' => $kind, 'i' => '__I__', 'r' => ['from' => '', 'to' => '', 'value' => ''], 'max' => $cfg['max']])
                    </template>
                    <div class="plat-fee-actions">
                        <button type="button" class="ui-btn ui-btn--outline ui-btn--sm" data-fee-add><x-icon name="plus" size="16" /> {{ $f('add') }}</button>
                        <span class="plat-note" data-fee-dirty hidden>{{ $f('ui.unsaved') }}</span>
                        <button type="submit" class="ui-btn ui-btn--primary ui-btn--sm">{{ $f('save') }}</button>
                    </div>
                </form>
            </section>
        @endforeach

        <section class="plat-fee-section" aria-labelledby="fees-constraints">
            <h3 id="fees-constraints" class="plat-fee-title">{{ $f('constraints.title') }}</h3>
            <p class="plat-note">{{ $f('constraints.lead') }}</p>
            <form class="plat-fee-constraints" method="POST" action="{{ route('platform.fees.constraints') }}" novalidate data-fee-constraints-form
                data-msg-number="{{ $f('constraints.errors.number') }}" data-msg-cap="{{ $f('constraints.errors.capRange') }}" data-msg-margin="{{ $f('constraints.errors.marginRange') }}">
                @csrf
                @method('PUT')
                <x-field name="max_effective_rate" id="feeCap" type="number" min="0.01" max="100" step="0.01" inputmode="decimal" :placeholder="$f('constraints.none')"
                    :label="$f('constraints.capField')" :hint="$f('constraints.capHint')" :value="old('max_effective_rate', $fees['cap'] === null ? '' : rtrim(rtrim(number_format($fees['cap'] * 100, 2, '.', ''), '0'), '.'))" />
                <x-field name="min_margin_per_order" id="feeMargin" type="number" min="0" max="1000" step="0.01" inputmode="decimal" :placeholder="$f('constraints.none')"
                    :label="$f('constraints.marginField')" :hint="$f('constraints.marginHint')" :value="old('min_margin_per_order', $fees['margin'] === null ? '' : number_format($fees['margin'], 2, '.', ''))" />
                <p class="plat-note" data-fee-constraints-current>{{ $f('constraints.current', ['cap' => $fees['cap'] === null ? $f('constraints.none') : $pct($fees['cap']), 'margin' => $fees['margin'] === null ? $f('constraints.none') : $euro($fees['margin'])]) }}</p>
                <div><button type="submit" class="ui-btn ui-btn--primary">{{ $f('save') }}</button></div>
            </form>
        </section>
    </div>

    {{-- preview: reads the proposal in the forms above and writes nothing --}}
    <div class="plat-fee-preview-bar">
        <button type="button" class="ui-btn ui-btn--outline" data-fee-preview data-action="{{ route('platform.fees.preview') }}">{{ $f('ui.preview') }}</button>
        <span class="plat-note">{{ $f('ui.previewHint') }}</span>
    </div>
    <div id="feePreview" class="plat-fee-preview" hidden aria-live="polite"></div>

    <script type="application/json" id="feeStrings">@json($strings)</script>
</section>
