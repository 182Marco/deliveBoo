@extends('layouts.app')

@section('title', __('partner.promotions.results.title').' · '.$promotion->name)

@php
    $r = fn (string $key, array $replace = []) => __("partner.promotions.results.{$key}", $replace);
    $money = fn ($amount) => '€'.number_format((float) $amount, 2, '.', ',');
    $percent = fn ($ratio) => $ratio === null ? '–' : number_format($ratio * 100, 1).'%';
    $max = max(1, max($metrics['by_weekday']));
    $busiest = $metrics['uses'] > 0 ? array_search(max($metrics['by_hour']), $metrics['by_hour'], true) : null;
@endphp

@section('content')
<div class="ui-container">
    <a class="adm-back" href="{{ route('admin.promotions.index', $restaurant->slug) }}"><x-icon name="arrow-left" size="18" /> {{ __('partner.promotions.title') }}</a>

    <div class="adm-page-head">
        <div class="adm-page-intro">
            <p class="ui-eyebrow">{{ $restaurant->name }}</p>
            <h1 class="ui-title">{{ $promotion->name }}</h1>
            <p class="ui-muted">{{ $sentence }}</p>
        </div>
    </div>

    @if (! empty($metrics['archived']))
        <p class="ui-notice">{{ $r('archived') }}</p>
    @endif

    @if ($metrics['uses'] === 0)
        <div class="ui-empty">
            <img class="ui-empty-mark" src="{{ asset('images/foodsy-mark.svg') }}" alt="">
            <p class="ui-subtitle">{{ $r('empty') }}</p>
        </div>
    @else
        <div class="plat-kpis">
            <x-platform.kpi :label="$r('uses')" :value="number_format($metrics['uses'])" />
            <x-platform.kpi :label="$r('customers')" :value="number_format($metrics['customers'])" />
            <x-platform.kpi :label="$r('discount')" :value="$money($metrics['discount'])" />
            <x-platform.kpi :label="$r('gross')" :value="$money($metrics['gross'])" :hint="$r('grossHint')" />
            <x-platform.kpi :label="$r('paid')" :value="$money($metrics['paid'])" />
            <x-platform.kpi :label="$r('rate')" :value="$percent($metrics['rate'])" :hint="$r('rateHint')" />
            <x-platform.kpi :label="$r('averageWith')" :value="$metrics['average_with'] === null ? '–' : $money($metrics['average_with'])" :hint="$r('averageHint')" />
            <x-platform.kpi :label="$r('averageWithout')" :value="$metrics['average_without'] === null ? '–' : $money($metrics['average_without'])" :hint="$r('averageHint')" />
            <x-platform.kpi :label="$r('newCustomers')" :value="number_format($metrics['new_customers'])" :hint="$r('newHint')" />
            <x-platform.kpi :label="$r('returning')" :value="$metrics['returning'] === null ? '–' : number_format($metrics['returning'])" :hint="$r('returningHint')" />
            @if ($metrics['budget_used'] !== null)
                <x-platform.kpi :label="$r('budget')" :value="$percent($metrics['budget_used'])" />
            @endif
            @if ($metrics['limit_used'] !== null)
                <x-platform.kpi :label="$r('limit')" :value="$percent($metrics['limit_used'])" />
            @endif
        </div>

        <section class="ui-card ui-card--pad" aria-labelledby="weekday-title">
            <h2 id="weekday-title" class="ui-subtitle">{{ $r('byWeekday') }}</h2>
            <ul class="adm-dist">
                @foreach ($metrics['by_weekday'] as $day => $count)
                    <li class="adm-dist-row">
                        <span class="adm-dist-label">{{ __("partner.promotions.days.{$day}") }}</span>
                        <span class="adm-dist-track" aria-hidden="true"><span class="adm-dist-fill" style="transform: scaleX({{ round($count / $max, 4) }})"></span></span>
                        <span class="adm-dist-count">{{ $count }}</span>
                    </li>
                @endforeach
            </ul>
            @if ($busiest !== null)
                <p class="adm-meta">{{ $r('busiestHour', ['hour' => sprintf('%02d:00', $busiest)]) }}</p>
            @endif
        </section>
    @endif
</div>
@endsection
