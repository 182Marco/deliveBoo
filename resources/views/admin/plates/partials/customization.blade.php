{{--
    Customisation of a dish (.claude/plans/PIANO_PERSONALIZZAZIONE.md), shared by create and edit:
    - what the customer may leave out (always free): the ingredients of the dish, on edit only
      (on create every ingredient can be left out; it can be changed once the dish is saved);
    - the extras the customer may add: ingredient, surcharge per portion, at most 1–3 portions.
    Rows are added and removed by resources/js/jsBack/plateExtras.js; without JS one empty row is always there.
    $plate is null on create.
--}}
@php
    $maxExtras = \App\Http\Controllers\Admin\PlateController::MAX_EXTRAS;
    $extraRows = collect(old('extras', $plate?->extras->map(fn ($e) => [
        'name' => $e->ingredient->name,
        'price' => number_format($e->price, 2, '.', ''),
        'max_quantity' => $e->max_quantity,
    ])->all() ?? []))->values();
    // one empty row to fill in, while there is room
    if ($extraRows->count() < $maxExtras) {
        $extraRows->push(['name' => '', 'price' => '', 'max_quantity' => \App\PlateExtra::MAX_QUANTITY]);
    }
    $removableNow = old('removable', $plate?->ingredientList->filter(fn ($i) => $i->pivot->removable)->pluck('name')->all() ?? []);
    $extrasError = collect($errors->get('extras.*'))->flatten()->first() ?? $errors->first('extras');
@endphp

<fieldset class="adm-fieldset">
    <legend class="adm-legend">{{ __('partner.plates.custom.title') }}</legend>
    <p class="ui-hint">{{ __('partner.plates.custom.hint') }}</p>

    <div class="adm-custom-block">
        <p class="ui-label">{{ __('partner.plates.custom.removableTitle') }}</p>
        @if ($plate && $plate->ingredientList->isNotEmpty())
            <input type="hidden" name="removable_sent" value="1">
            <p class="ui-hint">{{ __('partner.plates.custom.removableHint') }}</p>
            <div class="adm-checks">
                @foreach ($plate->ingredientList as $ingredient)
                    <input type="hidden" name="removable_shown[]" value="{{ $ingredient->name }}">
                    <label class="ui-check">
                        <input class="ui-check-input" type="checkbox" name="removable[]" value="{{ $ingredient->name }}" @checked(in_array($ingredient->name, $removableNow, true))>
                        {{ \Illuminate\Support\Str::ucfirst($ingredient->name) }}
                    </label>
                @endforeach
            </div>
        @else
            <p class="ui-hint">{{ __('partner.plates.custom.removableLater') }}</p>
        @endif
    </div>

    <div class="adm-custom-block" data-extras data-max="{{ $maxExtras }}">
        <input type="hidden" name="extras_sent" value="1">
        <p class="ui-label">{{ __('partner.plates.custom.extrasTitle') }}</p>
        <p class="ui-hint">{{ __('partner.plates.custom.extrasHint', ['max' => \App\PlateExtra::MAX_QUANTITY]) }}</p>
        <datalist id="extra-ingredients">
            @foreach ($ingredientNames as $name)
                <option value="{{ $name }}"></option>
            @endforeach
        </datalist>
        <ul class="adm-extra-list" data-extras-list>
            @foreach ($extraRows as $i => $row)
                @include('admin.plates.partials.extraRow', ['index' => $i, 'row' => $row])
            @endforeach
        </ul>
        <template data-extras-template>
            @include('admin.plates.partials.extraRow', ['index' => '__INDEX__', 'row' => ['name' => '', 'price' => '', 'max_quantity' => \App\PlateExtra::MAX_QUANTITY]])
        </template>
        @if ($extrasError)
            <p class="ui-field-error" role="alert">{{ $extrasError }}</p>
        @endif
        <button class="ui-btn ui-btn--outline ui-btn--sm adm-extra-add" type="button" data-extras-add hidden>
            <x-icon name="plus" size="16" /> {{ __('partner.plates.custom.addExtra') }}
        </button>
    </div>
</fieldset>
