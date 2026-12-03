@extends('layouts.app')

@section('title', ($promotion ? __('partner.promotions.form.edit') : __('partner.promotions.form.new')).' · '.$restaurant->name)

@php
    // .claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3: level 1 always visible, level 2 in <details> with the current
    // value in the title, live summary on the side (bottom bar on phones). jsBack/promotionForm.js makes it live;
    // without it the form still posts every field and the server summary stays.
    $p = fn (string $key, array $replace = []) => __("partner.promotions.{$key}", $replace);
    $f = fn (string $key, array $replace = []) => __("partner.promotions.form.{$key}", $replace);
    $json = fn ($data) => json_encode($data, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    // after a failed POST the sent values win; an HTML form leaves unchecked lists out (_form = 1)
    $sent = old('_form') !== null;
    $lists = ['courses', 'plates', 'exclude', 'weekdays'];
    $val = fn (string $key) => $sent ? old($key, in_array($key, $lists, true) ? [] : null) : $fields[$key];
    $list = fn (string $key) => array_map('strval', (array) $val($key));
    $kind = $val('kind');
    $target = $val('target');
    $audience = $val('audience');
    $params = (array) $val('audience_params');
    $days = array_map('intval', (array) $val('weekdays'));
    $dayKeys = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    $disabled = $locked ? 'disabled' : '';
    $drinks = array_values(array_intersect($courses, \App\Plate::DRINK_COURSES));
    $config = [
        'strings' => __('partner.promotions'),
        'courseLabels' => __('partner.plates.courses'),
        'courseOrder' => \App\Plate::COURSES,
        'drinks' => $drinks,
        'presets' => $presets,
        'plates' => $plates->map(fn ($plate) => ['id' => $plate->id, 'name' => str_replace('_', ' ', $plate->name), 'price' => $plate->price, 'course' => $plate->course])->values(),
        'reachUrl' => route('admin.promotions.reach', $restaurant->slug),
        'others' => $others,
        'locale' => app()->getLocale(),
    ];
    $open = fn (array $keys) => collect($keys)->contains(fn ($key) => $errors->has($key) || $errors->has($key.'.*'));
    $plateGroups = $plates->groupBy(fn ($plate) => $plate->course ?? '')->sortBy(fn ($group, $course) => array_search($course, \App\Plate::COURSES, true));
@endphp

@section('content')
<div class="ui-container">
    <a class="adm-back" href="{{ route('admin.promotions.index', $restaurant->slug) }}"><x-icon name="arrow-left" size="18" /> {{ $p('title') }}</a>

    <div class="adm-page-head">
        <div class="adm-page-intro">
            <p class="ui-eyebrow">{{ $restaurant->name }}</p>
            <h1 class="ui-title">{{ $promotion ? $f('edit') : $f('new') }}</h1>
            <p class="ui-muted">{{ $f('lead') }}</p>
        </div>
    </div>

    @if ($locked)
        <div class="ui-notice ui-notice--info adm-flash" role="note">
            <x-icon name="lock" />
            <p>{{ $f('locked') }} <button type="submit" form="promotion-duplicate" class="ui-link adm-promo-linkbtn">{{ $f('duplicateToChange') }}</button></p>
        </div>
        <form id="promotion-duplicate" method="POST" action="{{ route('admin.promotions.duplicate', $promotion->id) }}" hidden>@csrf</form>
    @endif

    <form class="adm-promo-layout" method="POST" novalidate
        action="{{ $promotion ? route('admin.promotions.update', $promotion->id) : route('admin.promotions.store', $restaurant->slug) }}"
        data-promotion-form data-config="{{ $json($config) }}" data-locked="{{ $locked ? 1 : 0 }}">
        @csrf
        @if ($promotion) @method('PUT') @endif
        <input type="hidden" name="_form" value="1">

        <div class="adm-promo-main">
            {{-- LEVEL 1: ideas, discount, products --}}
            @if (! $promotion)
                <section class="adm-promo-block" aria-labelledby="presets-title">
                    <h2 id="presets-title" class="adm-legend">{{ $f('presets') }}</h2>
                    <div class="adm-promo-chips">
                        @foreach (array_keys($presets) as $key)
                            <a @class(['ui-chip', 'ui-chip--active' => $preset === $key]) href="{{ route('admin.promotions.create', [$restaurant->slug, 'preset' => $key]) }}"
                                data-preset="{{ $key }}" role="button" aria-pressed="{{ $preset === $key ? 'true' : 'false' }}">{{ $f('preset.'.$key) }}</a>
                        @endforeach
                    </div>
                </section>
            @endif

            <fieldset class="adm-promo-block adm-fieldset" @disabled($locked)>
                <legend class="adm-legend">{{ $f('discount') }}</legend>
                <div class="adm-promo-chips">
                    @foreach (\App\Promotion::KINDS as $k)
                        <label @class(['ui-chip', 'ui-chip--active' => $kind === $k]) data-choice>
                            <input class="adm-choice-input" type="radio" name="kind" value="{{ $k }}" @checked($kind === $k)> {{ $f('kind.'.$k) }}
                        </label>
                    @endforeach
                </div>
                <div class="ui-field adm-promo-value">
                    <label class="ui-label" for="value" data-value-label>{{ $f('value.'.$kind) }}</label>
                    <input id="value" name="value" type="text" inputmode="decimal" value="{{ $val('value') }}"
                        @class(['ui-input', 'adm-promo-value-input', 'ui-input--error' => $errors->has('value')])
                        @if ($errors->has('value')) aria-invalid="true" aria-describedby="value-error" @endif>
                    @error('value') <p id="value-error" class="ui-field-error" role="alert">{{ $message }}</p> @enderror
                </div>
            </fieldset>

            <fieldset class="adm-promo-block adm-fieldset" @disabled($locked)>
                <legend class="adm-legend">{{ $f('what') }}</legend>
                <div class="adm-promo-chips">
                    @foreach (\App\Promotions\PromotionForm::TARGETS as $t)
                        <label @class(['ui-chip', 'ui-chip--active' => $target === $t]) data-choice data-target-choice="{{ $t }}">
                            <input class="adm-choice-input" type="radio" name="target" value="{{ $t }}" @checked($target === $t)> {{ $f('target.'.$t) }}
                        </label>
                    @endforeach
                </div>
                @error('target') <p class="ui-field-error" role="alert">{{ $message }}</p> @enderror

                <div class="adm-promo-panel" data-target-panel="courses" @if ($target !== 'courses') hidden @endif>
                    <div class="adm-promo-chips">
                        @foreach ($courses as $course)
                            <label @class(['ui-chip', 'ui-chip--active' => in_array($course, $list('courses'), true)]) data-choice>
                                <input class="adm-choice-input" type="checkbox" name="courses[]" value="{{ $course }}" @checked(in_array($course, $list('courses'), true))> {{ __('partner.plates.courses.'.$course) }}
                            </label>
                        @endforeach
                    </div>
                    @error('courses') <p class="ui-field-error" role="alert">{{ $message }}</p> @enderror
                </div>

                <div class="adm-promo-panel" data-target-panel="plates" @if ($target !== 'plates') hidden @endif>
                    <div class="ui-field">
                        <label class="ui-label" for="plate-search">{{ $f('search') }}</label>
                        <input id="plate-search" class="ui-input" type="search" autocomplete="off" data-plate-search>
                    </div>
                    <div class="adm-promo-plates">
                        @foreach ($plateGroups as $course => $group)
                            <div class="adm-promo-plate-group" data-plate-group>
                                <p class="adm-promo-plate-course">{{ $course !== '' ? __('partner.plates.courses.'.$course) : '–' }}</p>
                                @foreach ($group as $plate)
                                    <label class="adm-promo-plate" data-plate-row data-name="{{ mb_strtolower(str_replace('_', ' ', $plate->name)) }}">
                                        <input class="ui-check-input" type="checkbox" name="plates[]" value="{{ $plate->id }}" @checked(in_array((string) $plate->id, $list('plates'), true))>
                                        <span class="adm-promo-plate-name">{{ str_replace('_', ' ', $plate->name) }}</span>
                                        <span class="adm-promo-plate-price ui-price" data-plate-price="{{ $plate->id }}">€{{ number_format($plate->price, 2) }}</span>
                                    </label>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                    @error('plates') <p class="ui-field-error" role="alert">{{ $message }}</p> @enderror
                </div>
            </fieldset>

            {{-- LEVEL 2: sections that show their value when closed --}}
            <details class="adm-promo-section" data-section="who" @if ($audience !== 'all' || $open(['audience', 'audience_params'])) open @endif>
                <summary class="adm-promo-summary-row">{{ $f('who') }} · <span class="adm-promo-section-value" data-section-value="who">{{ $p('audience.'.$audience) }}</span></summary>
                <fieldset class="adm-fieldset adm-promo-section-body" @disabled($locked)>
                    <legend class="ui-sr-only">{{ $f('who') }}</legend>
                    <div class="adm-promo-audiences">
                        @foreach (\App\Promotion::AUDIENCES as $a)
                            <label @class(['adm-promo-audience', 'adm-promo-audience--on' => $audience === $a]) data-audience-choice>
                                <span class="adm-promo-audience-top">
                                    <input class="adm-choice-input" type="radio" name="audience" value="{{ $a }}" @checked($audience === $a)>
                                    <strong>{{ $p('audience.'.$a) }}</strong>
                                    <span class="adm-promo-reach" data-reach="{{ $a }}"></span>
                                </span>
                                <span class="adm-promo-audience-hint">{{ $f('audienceHint.'.$a) }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="ui-hint">{{ $f('loginOnly') }}</p>
                    @foreach (config('promotions.segments') as $segment => $defaults)
                        @if ($defaults !== [])
                            <div class="adm-promo-params" data-params-for="{{ $segment }}" @if ($audience !== $segment) hidden @endif>
                                @foreach ($defaults as $key => $default)
                                    <div class="ui-field">
                                        <label class="ui-label" for="param-{{ $segment }}-{{ $key }}">{{ $f('param.'.$key) }}</label>
                                        <input id="param-{{ $segment }}-{{ $key }}" class="ui-input" type="number" min="0" inputmode="numeric"
                                            name="audience_params[{{ $key }}]" value="{{ $audience === $segment ? ($params[$key] ?? $default) : $default }}"
                                            data-default="{{ $default }}" @disabled($audience !== $segment)>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    @endforeach
                    @error('audience_params.*') <p class="ui-field-error" role="alert">{{ $message }}</p> @enderror
                </fieldset>
            </details>

            <details class="adm-promo-section" data-section="when" @if ($val('starts_on') || $val('ends_on') || count($days) < 7 || $val('time_from') || $open(['starts_on', 'ends_on', 'weekdays', 'time_from', 'time_to'])) open @endif>
                <summary class="adm-promo-summary-row">{{ $f('when') }} · <span class="adm-promo-section-value" data-section-value="when">{{ $f('always') }}</span></summary>
                <div class="adm-promo-section-body">
                    <div class="adm-form-grid adm-promo-two">
                        <x-field name="starts_on" type="date" :label="$f('from')" :value="$val('starts_on')" :disabled="$locked" />
                        <x-field name="ends_on" type="date" :label="$f('until')" :value="$val('ends_on')" />
                    </div>
                    <fieldset class="adm-fieldset" @disabled($locked)>
                        <legend class="adm-legend">{{ $f('days') }}</legend>
                        <div class="adm-promo-chips">
                            @foreach ($dayKeys as $i => $day)
                                <label @class(['ui-chip', 'ui-chip--active' => in_array($i, $days, true)]) data-choice>
                                    <input class="adm-choice-input" type="checkbox" name="weekdays[]" value="{{ $i }}" @checked(in_array($i, $days, true))> {{ $p('days.'.$day) }}
                                </label>
                            @endforeach
                        </div>
                        <div class="adm-promo-shortcuts">
                            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-days="0,1,2,3,4,5,6">{{ $f('everyDay') }}</button>
                            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-days="0,1,2,3,4">{{ $f('weekdays') }}</button>
                            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-days="5,6">{{ $f('weekend') }}</button>
                        </div>
                        @error('weekdays') <p class="ui-field-error" role="alert">{{ $message }}</p> @enderror
                    </fieldset>
                    <fieldset class="adm-fieldset" @disabled($locked)>
                        <legend class="adm-legend">{{ $f('hours') }}</legend>
                        <div class="adm-promo-shortcuts">
                            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-hours="">{{ $f('allDay') }}</button>
                            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-hours="11:00-15:00">{{ $f('lunchTime') }}</button>
                            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-hours="18:00-22:00">{{ $f('dinnerTime') }}</button>
                            <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-hours="22:00-02:00">{{ $f('lateTime') }}</button>
                        </div>
                        <div class="adm-form-grid adm-promo-two">
                            <x-field name="time_from" type="time" :label="$f('timeFrom')" :value="$val('time_from')" />
                            <x-field name="time_to" type="time" :label="$f('timeTo')" :value="$val('time_to')" />
                        </div>
                    </fieldset>
                </div>
            </details>

            <details class="adm-promo-section" data-section="conditions" @if ($val('min_subtotal') || $val('min_items') || $list('exclude') !== [] || $val('stackable') || $open(['min_subtotal', 'min_items', 'exclude'])) open @endif>
                <summary class="adm-promo-summary-row">{{ $f('conditions') }} · <span class="adm-promo-section-value" data-section-value="conditions">{{ $f('none') }}</span></summary>
                <fieldset class="adm-fieldset adm-promo-section-body" @disabled($locked)>
                    <legend class="ui-sr-only">{{ $f('conditions') }}</legend>
                    <div class="adm-form-grid adm-promo-two">
                        <x-field name="min_subtotal" inputmode="decimal" :label="$f('minSubtotal')" :value="$val('min_subtotal')" />
                        <x-field name="min_items" type="number" min="1" inputmode="numeric" :label="$f('minItems')" :value="$val('min_items')" />
                    </div>
                    <div class="adm-fieldset" data-exclude-block @if ($target === 'plates') hidden @endif>
                        <p class="adm-legend">{{ $f('exclude') }}</p>
                        @if ($drinks !== [])
                            <div class="adm-promo-shortcuts">
                                <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-exclude-drinks>{{ $f('excludeDrinks') }}</button>
                            </div>
                        @endif
                        <div class="adm-promo-chips">
                            @foreach ($courses as $course)
                                <label @class(['ui-chip', 'ui-chip--active' => in_array($course, $list('exclude'), true)]) data-choice>
                                    <input class="adm-choice-input" type="checkbox" name="exclude[]" value="{{ $course }}" @checked(in_array($course, $list('exclude'), true))> {{ __('partner.plates.courses.'.$course) }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                    <label class="ui-check">
                        <input type="hidden" name="stackable" value="0">
                        <input class="ui-check-input" type="checkbox" name="stackable" value="1" @checked((bool) $val('stackable'))>
                        {{ $f('stackable') }}
                    </label>
                </fieldset>
            </details>

            <details class="adm-promo-section" data-section="limits" @if ($val('max_redemptions') || $val('max_per_customer') || $val('budget') || $open(['max_redemptions', 'max_per_customer', 'budget'])) open @endif>
                <summary class="adm-promo-summary-row">{{ $f('limits') }} · <span class="adm-promo-section-value" data-section-value="limits">{{ $f('noLimits') }}</span></summary>
                <div class="adm-promo-section-body">
                    <div class="adm-form-grid adm-promo-three">
                        <x-field name="max_redemptions" type="number" min="1" inputmode="numeric" :label="$f('maxRedemptions')" :value="$val('max_redemptions')" :hint="$f('emptyNoLimit')" />
                        <x-field name="max_per_customer" type="number" min="1" inputmode="numeric" :label="$f('maxPerCustomer')" :value="$val('max_per_customer')" :hint="$f('emptyNoLimit')" />
                        <x-field name="budget" inputmode="decimal" :label="$f('budget')" :value="$val('budget')" :hint="$f('emptyNoLimit')" />
                    </div>
                </div>
            </details>

            <x-field name="name" :label="$f('name')" :value="$val('name')" maxlength="80" :hint="$f('nameHint')" />
        </div>

        {{-- live summary: side column from 900px, bar at the bottom below --}}
        <aside class="adm-promo-aside" aria-labelledby="summary-title">
            <h2 id="summary-title" class="adm-legend">{{ $f('summary') }}</h2>
            <p class="adm-promo-headline" data-summary-headline aria-live="polite">{{ $summary['headline'] }}</p>
            <p class="adm-promo-details adm-promo-aside-extra" data-summary-details>{{ implode(' · ', $summary['details']) }}</p>
            <div class="adm-promo-preview adm-promo-aside-extra" data-preview hidden>
                <p class="adm-promo-kpi-label">{{ $f('preview') }}</p>
                <p class="adm-promo-preview-row">
                    <span class="adm-promo-preview-name" data-preview-name></span>
                    <s class="ui-price adm-promo-was" data-preview-was></s>
                    <strong class="ui-price" data-preview-now></strong>
                </p>
            </div>
            {{-- the warnings stay in the phone bar too: they matter before «Activate» --}}
            <ul class="adm-promo-warnings" data-warnings hidden></ul>
            <div class="adm-promo-buttons">
                @if (! $promotion || $promotion->status === \App\Promotion::DRAFT)
                    <button type="submit" name="intent" value="draft" class="ui-btn ui-btn--outline">{{ $f('saveDraft') }}</button>
                    <button type="submit" name="intent" value="activate" class="ui-btn ui-btn--primary">{{ $p('action.activate') }}</button>
                @else
                    <button type="submit" name="intent" value="save" class="ui-btn ui-btn--primary">{{ __('partner.common.save') }}</button>
                @endif
            </div>
        </aside>
    </form>
</div>
@vite('resources/js/jsBack/promotionForm.js')
@endsection
