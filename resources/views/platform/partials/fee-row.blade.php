{{-- one bracket of a fee set: From, To (empty = no limit), Value. Names are rows of the whole set: {kind}[i][field] --}}
@php($pre = "{$kind}[{$i}]")
<tr data-fee-row>
    <td class="ui-td">
        <label class="ui-sr-only" for="{{ $kind }}-{{ $i }}-from">{{ __('platform.fees.ui.from') }}</label>
        <input id="{{ $kind }}-{{ $i }}-from" class="ui-input" type="number" inputmode="decimal" min="0" step="0.01" required
            name="{{ $pre }}[from_amount]" data-field="from_amount" value="{{ $r['from'] }}"
            @error("{$kind}.{$i}.from_amount") aria-invalid="true" aria-describedby="{{ $kind }}-{{ $i }}-from-error" @enderror>
        @error("{$kind}.{$i}.from_amount")
            <p id="{{ $kind }}-{{ $i }}-from-error" class="ui-field-error" role="alert">{{ $message }}</p>
        @enderror
    </td>
    <td class="ui-td">
        <label class="ui-sr-only" for="{{ $kind }}-{{ $i }}-to">{{ __('platform.fees.ui.to') }}</label>
        <input id="{{ $kind }}-{{ $i }}-to" class="ui-input" type="number" inputmode="decimal" min="0" step="0.01"
            name="{{ $pre }}[to_amount]" data-field="to_amount" value="{{ $r['to'] }}" placeholder="{{ __('platform.fees.ui.noLimit') }}"
            @error("{$kind}.{$i}.to_amount") aria-invalid="true" aria-describedby="{{ $kind }}-{{ $i }}-to-error" @enderror>
        @error("{$kind}.{$i}.to_amount")
            <p id="{{ $kind }}-{{ $i }}-to-error" class="ui-field-error" role="alert">{{ $message }}</p>
        @enderror
    </td>
    <td class="ui-td ui-td--num">
        <label class="ui-sr-only" for="{{ $kind }}-{{ $i }}-value">{{ __('platform.fees.ui.value') }}</label>
        <input id="{{ $kind }}-{{ $i }}-value" class="ui-input" type="number" inputmode="decimal" min="0" max="{{ $max }}" step="0.01" required
            name="{{ $pre }}[value]" data-field="value" value="{{ $r['value'] }}"
            @error("{$kind}.{$i}.value") aria-invalid="true" aria-describedby="{{ $kind }}-{{ $i }}-value-error" @enderror>
        @error("{$kind}.{$i}.value")
            <p id="{{ $kind }}-{{ $i }}-value-error" class="ui-field-error" role="alert">{{ $message }}</p>
        @enderror
    </td>
    <td class="ui-td ui-td--num">
        <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-fee-remove>{{ __('platform.fees.ui.remove') }}</button>
    </td>
</tr>
