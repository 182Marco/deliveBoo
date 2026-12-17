@extends('layouts.app')

@php
    $f = fn (string $key, array $replace = []) => __("partner.promotions.form.{$key}", $replace);
    $v = fn (string $key) => old($key, $values[$key] ?? null);
    $editing = $promotion !== null;
    $money = fn ($amount) => '€'.number_format((float) $amount, 0, '.', ',');
    $action = $editing ? route('admin.promotions.update', $promotion->id) : route('admin.promotions.store', $restaurant->slug);
    // the sections of level 2 open by themselves when something in them is set
    $weekdays = array_map('intval', (array) $v('weekdays'));
    $openWho = $v('audience') !== 'all';
    $openWhen = $v('starts_on') || $v('ends_on') || $v('time_from') || count($weekdays) < 7;
    $openConditions = $v('min_subtotal') || $v('min_items') || $v('stackable') || $v('exclude_drinks');
    $openLimits = $v('max_redemptions') || $v('max_per_customer') || $v('budget');
    $selectedPlates = array_map('intval', (array) $v('plates'));
@endphp

@section('title', $editing ? $f('titleEdit') : $f('titleNew'))

@section('content')
<div class="ui-container">
    <a class="adm-back" href="{{ route('admin.promotions.index', $restaurant->slug) }}"><x-icon name="arrow-left" size="18" /> {{ __('partner.promotions.title') }}</a>

    <div class="adm-page-head">
        <div class="adm-page-intro">
            <p class="ui-eyebrow">{{ $restaurant->name }}</p>
            <h1 class="ui-title">{{ $editing ? $f('titleEdit') : $f('titleNew') }}</h1>
        </div>
    </div>

    @if (! $editing)
        <nav class="adm-promo-presets" aria-label="{{ $f('presets') }}">
            <p class="ui-label">{{ $f('presets') }}</p>
            <div class="adm-promo-filters">
                @foreach ($presets as $key)
                    <a class="ui-chip @if ($presetKey === $key) ui-chip--active @endif" href="{{ route('admin.promotions.create', [$restaurant->slug, 'preset' => $key]) }}">{{ $f("preset.{$key}") }}</a>
                @endforeach
            </div>
        </nav>
    @endif

    @if ($frozen)
        <div class="ui-notice adm-flash" role="status">{{ $f('frozen') }}</div>
    @endif

    <form class="adm-form ui-card ui-card--pad" id="promotion-form" action="{{ $action }}" method="POST">
        @csrf
        @if ($editing) @method('PUT') @endif

        <x-field name="name" :label="$f('name')" :value="$v('name')" :hint="$f('nameHint')" />

        @unless ($frozen)
            <fieldset class="adm-fieldset">
                <legend class="adm-legend">{{ $f('discount') }}</legend>
                <div class="adm-promo-choices">
                    @foreach (['percent' => 'kindPercent', 'amount_off' => 'kindAmount', 'special_price' => 'kindSpecial'] as $kind => $label)
                        <label class="ui-check"><input class="ui-check-input" type="radio" name="kind" value="{{ $kind }}" data-kind @checked($v('kind') === $kind)> {{ $f($label) }}</label>
                    @endforeach
                </div>
                <x-field name="value" :label="$f('value')" type="number" step="0.01" min="0" inputmode="decimal" :value="$v('value')" />
                {{-- warnings filled by jsBack/promotionForm.js; the texts travel as data so the script has no words of its own --}}
                <p class="ui-notice ui-notice--info" role="status" data-warning="high" data-text="{{ $f('warn.high') }}" hidden></p>
                <p class="ui-notice ui-notice--info" data-warning="others" data-count="{{ $others }}" data-text="{{ $f('warn.others', ['count' => $others]) }}" @if ($others < 1) hidden @endif>{{ $f('warn.others', ['count' => $others]) }}</p>
            </fieldset>

            <fieldset class="adm-fieldset" data-target-fieldset>
                <legend class="adm-legend">{{ $f('target') }}</legend>
                <div class="adm-promo-choices">
                    @foreach (['all' => 'targetAll', 'courses' => 'targetCourses', 'plates' => 'targetPlates'] as $mode => $label)
                        <label class="ui-check"><input class="ui-check-input" type="radio" name="target" value="{{ $mode }}" data-target @checked($v('target') === $mode)> {{ $f($label) }}</label>
                    @endforeach
                </div>
                <div class="adm-promo-choices" data-target-panel="courses" hidden>
                    @foreach ($courses as $course)
                        <label class="ui-check"><input class="ui-check-input" type="checkbox" name="courses[]" value="{{ $course }}" @checked(in_array($course, (array) $v('courses'), true))> {{ __("partner.plates.courses.{$course}") }}</label>
                    @endforeach
                </div>
                <div class="adm-promo-plates" data-target-panel="plates" hidden>
                    @forelse ($plates as $plate)
                        <label class="ui-check"><input class="ui-check-input" type="checkbox" name="plates[]" value="{{ $plate->id }}" @checked(in_array($plate->id, $selectedPlates, true))> {{ $plate->name }} · €{{ number_format($plate->price, 2, '.', ',') }}</label>
                    @empty
                        <p class="ui-muted">{{ $f('noMenu') }}</p>
                    @endforelse
                </div>
                @error('plates') <p class="ui-field-error" role="alert">{{ $message }}</p> @enderror
            </fieldset>

            <details class="adm-promo-more" @if ($openWho) open @endif>
                <summary class="adm-promo-summary">{{ $f('who') }}</summary>
                <fieldset class="adm-fieldset">
                    <label class="ui-check"><input class="ui-check-input" type="radio" name="audience" value="all" @checked($v('audience') === 'all')> {{ $f('audienceAll') }}</label>
                    @foreach (array_keys(config('promotions.segments')) as $segment)
                        @php($count = $reach['counts'][$segment] ?? null)
                        <label class="ui-check">
                            <input class="ui-check-input" type="radio" name="audience" value="{{ $segment }}" @checked($v('audience') === $segment)>
                            {{ __("partner.promotions.summary.audience.{$segment}") }}
                            @if ($segment === 'new')
                                <span class="ui-muted">· {{ $f('audienceNew') }}</span>
                            @elseif ($count !== null)
                                <span class="ui-muted">· {{ trans_choice('partner.promotions.form.audienceCount', $count, ['count' => $count]) }}@if ($segment === 'top_spenders' && $reach['spend']), {{ $f('audienceFrom', ['amount' => $money($reach['spend']['top'])]) }}@elseif ($segment === 'low_spenders' && $reach['spend']), {{ $f('audienceUpTo', ['amount' => $money($reach['spend']['low'])]) }}@endif</span>
                            @endif
                        </label>
                    @endforeach
                    <p class="ui-hint">{{ $f('audienceHint') }}</p>
                </fieldset>
            </details>

            <details class="adm-promo-more" @if ($openWhen) open @endif>
                <summary class="adm-promo-summary">{{ $f('when') }}</summary>
                <div class="adm-form-grid">
                    <x-field name="starts_on" :label="$f('startsOn')" type="date" :value="$v('starts_on')" />
                    <x-field name="ends_on" :label="$f('endsOn')" type="date" :value="$v('ends_on')" />
                </div>
                <fieldset class="adm-fieldset">
                    <legend class="adm-legend">{{ $f('days') }}</legend>
                    <div class="adm-promo-choices">
                        @foreach (range(0, 6) as $day)
                            <label class="ui-check"><input class="ui-check-input" type="checkbox" name="weekdays[]" value="{{ $day }}" data-day @checked(in_array($day, $weekdays, true))> {{ __("partner.promotions.days.{$day}") }}</label>
                        @endforeach
                    </div>
                    <div class="adm-promo-choices">
                        <button class="ui-btn ui-btn--outline ui-btn--sm" type="button" data-days="0,1,2,3,4,5,6">{{ $f('daysAll') }}</button>
                        <button class="ui-btn ui-btn--outline ui-btn--sm" type="button" data-days="0,1,2,3,4">{{ $f('daysWeekdays') }}</button>
                        <button class="ui-btn ui-btn--outline ui-btn--sm" type="button" data-days="5,6">{{ $f('daysWeekend') }}</button>
                    </div>
                    @error('weekdays') <p class="ui-field-error" role="alert">{{ $message }}</p> @enderror
                </fieldset>
                <div class="adm-form-grid">
                    <x-field name="time_from" :label="$f('timeFrom')" type="time" :value="$v('time_from')" />
                    <x-field name="time_to" :label="$f('timeTo')" type="time" :value="$v('time_to')" :hint="$f('timeHint')" />
                </div>
            </details>

            <details class="adm-promo-more" @if ($openConditions) open @endif>
                <summary class="adm-promo-summary">{{ $f('conditions') }}</summary>
                <div class="adm-form-grid">
                    <x-field name="min_subtotal" :label="$f('minSubtotal')" type="number" step="0.01" min="0" inputmode="decimal" :value="$v('min_subtotal')" />
                    <x-field name="min_items" :label="$f('minItems')" type="number" min="1" inputmode="numeric" :value="$v('min_items')" />
                </div>
                <input type="hidden" name="exclude_drinks" value="0">
                <label class="ui-check"><input class="ui-check-input" type="checkbox" name="exclude_drinks" value="1" @checked($v('exclude_drinks'))> {{ $f('excludeDrinks') }}</label>
                <input type="hidden" name="stackable" value="0">
                <label class="ui-check"><input class="ui-check-input" type="checkbox" name="stackable" value="1" @checked($v('stackable'))> {{ $f('stackable') }}</label>
            </details>
        @endunless

        <details class="adm-promo-more" @if ($openLimits || $frozen) open @endif>
            <summary class="adm-promo-summary">{{ $f('limits') }}</summary>
            @if ($frozen)
                <x-field name="ends_on" :label="$f('endsOn')" type="date" :value="$v('ends_on')" />
            @endif
            <div class="adm-form-grid">
                <x-field name="max_redemptions" :label="$f('maxRedemptions')" type="number" min="1" inputmode="numeric" :value="$v('max_redemptions')" />
                <x-field name="max_per_customer" :label="$f('maxPerCustomer')" type="number" min="1" inputmode="numeric" :value="$v('max_per_customer')" />
                <x-field name="budget" :label="$f('budget')" type="number" step="0.01" min="0" inputmode="decimal" :value="$v('budget')" />
            </div>
        </details>

        <div class="adm-form-foot">
            @if ($promotion?->status === 'active')
                <button class="ui-btn ui-btn--primary" type="submit">{{ __('partner.common.save') }}</button>
            @else
                <button class="ui-btn ui-btn--primary" type="submit" name="action" value="activate">{{ __('partner.promotions.action.activate') }}</button>
                <button class="ui-btn ui-btn--outline" type="submit" name="action" value="draft">{{ $f('saveDraft') }}</button>
            @endif
            <a class="ui-btn ui-btn--ghost" href="{{ route('admin.promotions.index', $restaurant->slug) }}">{{ __('partner.common.cancel') }}</a>
        </div>
    </form>
</div>
@vite('resources/js/jsBack/promotionForm.js')
@endsection
