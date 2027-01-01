@php
    $f = fn (string $key, array $r = []) => __("platform.fees.{$key}", $r);
    $euro = fn ($v) => '€'.number_format((float) $v, 2);
    $pct = fn ($v) => rtrim(rtrim(number_format((float) $v * 100, 2), '0'), '.').'%';
    $range = fn ($t) => $t->to_amount === null
        ? $f('rangeFrom', ['from' => $euro($t->from_amount)])
        : $f('rangeBetween', ['from' => $euro($t->from_amount), 'to' => $euro($t->to_amount)]);
    $kinds = [
        'fixed' => ['rows' => $fees['fixed'], 'show' => $euro, 'edit' => fn ($t) => number_format((float) $t->value, 2, '.', '')],
        'progressive' => ['rows' => $fees['progressive'], 'show' => $pct, 'edit' => fn ($t) => rtrim(rtrim(number_format((float) $t->value * 100, 2, '.', ''), '0'), '.')],
    ];
@endphp

<section class="plat-panel plat-fees" id="fees" aria-labelledby="feesTitle">
    <div class="plat-panel-head">
        <div>
            <h2 id="feesTitle" class="plat-panel-title">{{ $f('title') }}</h2>
            <p class="plat-note">{{ $f('lead') }}</p>
            <p class="plat-note plat-fee-demo"><strong>{{ $f('demoNote') }}</strong></p>
            <p class="plat-note" data-fee-formula>{{ $f('formula.'.$fees['applied']) }}</p>
        </div>
        <form class="plat-fee-model" method="POST" action="{{ route('platform.fees.model') }}">
            @csrf
            @method('PUT')
            <label class="ui-label" for="feeModel">{{ $f('modelLabel') }}</label>
            <select id="feeModel" name="model" class="ui-input plat-fee-select">
                @foreach ($fees['models'] as $model)
                    <option value="{{ $model }}" @selected($model === $fees['model'])>{{ $f('models.'.$model) }}</option>
                @endforeach
            </select>
            <button type="submit" class="ui-btn ui-btn--outline ui-btn--sm">{{ $f('modelSave') }}</button>
        </form>
    </div>

    @php($tierErrors = collect($errors->messages())->except(['max_effective_rate', 'min_margin_per_order'])->flatten())
    @if ($tierErrors->isNotEmpty())
        <div class="ui-notice ui-notice--error" role="alert">
            @foreach ($tierErrors as $message)
                <p>{{ $message }}</p>
            @endforeach
        </div>
    @endif
    @foreach ($fees['warnings'] as $warning)
        <div class="ui-notice ui-notice--info" role="status">
            <p>{{ $warning }}</p>
        </div>
    @endforeach

    <div class="plat-fee-grid">
        @foreach ($kinds as $kind => $cfg)
            <section class="plat-fee-section" aria-labelledby="fees-{{ $kind }}">
                <div class="plat-panel-head">
                    <div>
                        <h3 id="fees-{{ $kind }}" class="plat-fee-title">{{ $f($kind.'.title') }}
                            <span class="ui-badge {{ $fees['inUse'][$kind] ? 'ui-badge--basil' : '' }}" data-fee-state="{{ $fees['inUse'][$kind] ? 'in-use' : 'not-in-use' }}">{{ $fees['inUse'][$kind] ? $f('inUse') : $f('notInUse') }}</span>
                        </h3>
                        <p class="plat-note">{{ $f($kind.'.lead') }}</p>
                    </div>
                    <button type="button" class="ui-btn ui-btn--outline ui-btn--sm" data-fee-add
                        data-action="{{ route('platform.fees.store', $kind) }}" data-kind="{{ $kind }}" data-title="{{ $f($kind.'.title') }}">
                        <x-icon name="plus" size="16" /> {{ $f('add') }}
                    </button>
                </div>
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th class="ui-th" scope="col">{{ $f($kind.'.colRange') }}</th>
                                <th class="ui-th ui-th--num" scope="col">{{ $f($kind.'.colValue') }}</th>
                                <th class="ui-th ui-th--num" scope="col"><span class="ui-sr-only">{{ $f('edit', ['what' => '']) }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($cfg['rows'] as $tier)
                                <tr>
                                    <td class="ui-td">{{ $range($tier) }}</td>
                                    <td class="ui-td ui-td--num">{{ ($cfg['show'])($tier->value) }}</td>
                                    <td class="ui-td ui-td--num">
                                        <button type="button" class="ui-btn ui-btn--ghost ui-btn--icon-sm" data-fee-edit
                                            aria-label="{{ $f('edit', ['what' => $range($tier)]) }}"
                                            data-action="{{ route('platform.fees.update', $tier) }}" data-delete="{{ route('platform.fees.destroy', $tier) }}"
                                            data-kind="{{ $kind }}" data-title="{{ $f('edit', ['what' => $range($tier)]) }}"
                                            data-from="{{ number_format((float) $tier->from_amount, 2, '.', '') }}"
                                            data-to="{{ $tier->to_amount === null ? '' : number_format((float) $tier->to_amount, 2, '.', '') }}"
                                            data-value="{{ ($cfg['edit'])($tier) }}">
                                            <x-icon name="edit" size="16" />
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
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

    {{-- quick-edit dialog of a bracket (hidden until the pencil or "Add" opens it; closes with the shared fade) --}}
    <div id="feeTierDialog" class="ui-modal-backdrop" hidden>
        <form class="ui-modal plat-fee-dialog" method="POST" action="" role="dialog" aria-modal="true" aria-labelledby="feeTierTitle">
            @csrf
            <input type="hidden" name="_method" value="POST" data-fee-method>
            <h3 id="feeTierTitle" class="plat-fee-title" data-fee-title></h3>
            <div class="ui-field">
                <label class="ui-label" for="feeFrom">{{ $f('fieldFrom') }}</label>
                <input id="feeFrom" class="ui-input" type="number" name="from_amount" min="0" step="0.01" required>
            </div>
            <div class="ui-field">
                <label class="ui-label" for="feeTo">{{ $f('fieldTo') }}</label>
                <input id="feeTo" class="ui-input" type="number" name="to_amount" min="0" step="0.01" aria-describedby="feeToHint">
                <p class="plat-note" id="feeToHint">{{ $f('fieldToHint') }}</p>
            </div>
            <div class="ui-field">
                <label class="ui-label" for="feeValue" data-fee-value-label data-fixed="{{ $f('fieldFee') }}" data-progressive="{{ $f('fieldRate') }}">{{ $f('fieldFee') }}</label>
                <input id="feeValue" class="ui-input" type="number" name="value" min="0" step="0.01" required>
            </div>
            <div class="ui-modal-actions">
                <button type="submit" class="ui-btn ui-btn--primary">{{ $f('save') }}</button>
                <button type="submit" class="ui-btn ui-btn--danger" data-fee-delete form="feeDeleteForm" hidden>{{ $f('delete') }}</button>
                <button type="button" class="ui-btn ui-btn--ghost" data-fee-cancel>{{ $f('cancel') }}</button>
            </div>
        </form>
        <form id="feeDeleteForm" method="POST" action="">
            @csrf
            @method('DELETE')
        </form>
    </div>
</section>
