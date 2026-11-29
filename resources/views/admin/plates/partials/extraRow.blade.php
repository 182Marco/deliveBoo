{{-- one extra of the customisation (partials/customization): ingredient, surcharge, most portions --}}
<li class="adm-extra-row" data-extras-row>
    <div class="ui-field adm-extra-name">
        <label class="ui-label" for="extra_{{ $index }}_name">{{ __('partner.plates.custom.extraName') }}</label>
        <input class="ui-input" id="extra_{{ $index }}_name" name="extras[{{ $index }}][name]" type="text" maxlength="80" list="extra-ingredients" value="{{ $row['name'] ?? '' }}" autocomplete="off">
    </div>
    <div class="ui-field">
        <label class="ui-label" for="extra_{{ $index }}_price">{{ __('partner.plates.custom.extraPrice') }}</label>
        <input class="ui-input" id="extra_{{ $index }}_price" name="extras[{{ $index }}][price]" type="text" inputmode="decimal" value="{{ $row['price'] ?? '' }}" placeholder="0.00">
    </div>
    <div class="ui-field">
        <label class="ui-label" for="extra_{{ $index }}_max">{{ __('partner.plates.custom.extraMax') }}</label>
        <select class="ui-input" id="extra_{{ $index }}_max" name="extras[{{ $index }}][max_quantity]">
            @foreach (range(1, \App\PlateExtra::MAX_QUANTITY) as $n)
                <option value="{{ $n }}" @selected((int) ($row['max_quantity'] ?? \App\PlateExtra::MAX_QUANTITY) === $n)>{{ $n }}</option>
            @endforeach
        </select>
    </div>
    <button class="ui-btn ui-btn--ghost ui-btn--icon adm-extra-remove" type="button" data-extras-remove aria-label="{{ __('partner.plates.custom.removeExtra') }}">
        <x-icon name="trash" size="18" />
    </button>
</li>
