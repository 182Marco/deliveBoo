@extends('layouts.app')

@section('title', __('partner.promotions.title').' · '.$restaurant->name)

@php
    $r = fn (string $key, array $replace = []) => __("partner.promotions.{$key}", $replace);
    $badge = ['draft' => '', 'scheduled' => 'ui-badge--saffron', 'live' => 'ui-badge--basil', 'paused' => 'ui-badge--light', 'expired' => '', 'exhausted' => ''];
    $money = fn ($amount) => '€'.number_format((float) $amount, 2, '.', ',');
@endphp

@section('content')
<div class="ui-container">
    <a class="adm-back" href="{{ route('admin.restaurants.show', $restaurant->id) }}"><x-icon name="arrow-left" size="18" /> {{ $restaurant->name }}</a>

    <div class="adm-page-head">
        <div class="adm-page-intro">
            <p class="ui-eyebrow">{{ $restaurant->name }}</p>
            <h1 class="ui-title">{{ $r('title') }}</h1>
            <p class="ui-muted">{{ $r('lead') }}</p>
        </div>
        <div class="adm-actions">
            <a class="ui-btn ui-btn--primary" href="{{ route('admin.promotions.create', $restaurant->slug) }}"><x-icon name="plus" size="18" /> {{ $r('new') }}</a>
        </div>
    </div>

    @if (session('promotionFlash'))
        <div class="ui-notice ui-notice--success adm-flash" role="status">{{ session('promotionFlash') }}</div>
    @elseif (session('promotionError'))
        <div class="ui-notice ui-notice--error adm-flash" role="alert">{{ session('promotionError') }}</div>
    @endif

    @if ($counts->isNotEmpty())
        <nav class="adm-promo-filters" aria-label="{{ $r('filterLabel') }}">
            <a class="ui-chip @if (! $state) ui-chip--active @endif" href="{{ route('admin.promotions.index', $restaurant->slug) }}" @if (! $state) aria-current="true" @endif>{{ $r('filterAll') }} · {{ $counts->sum() }}</a>
            @foreach (\App\Http\Controllers\Admin\PromotionController::STATES as $name)
                @if ($counts->get($name))
                    <a class="ui-chip @if ($state === $name) ui-chip--active @endif" href="{{ route('admin.promotions.index', [$restaurant->slug, 'state' => $name]) }}" @if ($state === $name) aria-current="true" @endif>{{ $r("state.{$name}") }} · {{ $counts[$name] }}</a>
                @endif
            @endforeach
        </nav>
    @endif

    @if ($promotions->isEmpty())
        <div class="ui-empty">
            <img class="ui-empty-mark" src="{{ asset('images/foodsy-mark.svg') }}" alt="">
            <p class="ui-subtitle">{{ $r('emptyTitle') }}</p>
            <p class="ui-muted">{{ $r('emptyText') }}</p>
            <div class="adm-promo-filters">
                @foreach (array_keys(\App\Promotions\Presets::all()) as $key)
                    <a class="ui-chip" href="{{ route('admin.promotions.create', [$restaurant->slug, 'preset' => $key]) }}">{{ __("partner.promotions.form.preset.{$key}") }}</a>
                @endforeach
            </div>
        </div>
    @else
        <ul class="adm-promos">
            @foreach ($promotions as $promotion)
                @php($state_ = $promotion->current_state)
                <li class="adm-promo">
                    <div class="adm-promo-top">
                        <h2 class="adm-promo-name">{{ $promotion->name }}</h2>
                        <span class="ui-badge {{ $badge[$state_] }}">{{ $r("state.{$state_}") }}</span>
                    </div>
                    <p class="adm-promo-sentence">{{ \App\Promotions\PromotionSummary::sentence($promotion) }}</p>
                    <p class="adm-meta">
                        {{ trans_choice('partner.promotions.kpi.uses', $promotion->redemptions_count, ['count' => $promotion->redemptions_count]) }}
                        · {{ $r('kpi.discount', ['amount' => $money($promotion->discount_total)]) }}
                        · {{ $r('kpi.orders', ['amount' => $money($value[$promotion->id] ?? 0)]) }}
                    </p>
                    <div class="adm-actions">
                            @if ($promotion->status === 'active')
                                <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.pause', $promotion->id) }}">@csrf
                                    <button class="ui-btn ui-btn--outline ui-btn--sm" type="submit">{{ $r('action.pause') }}</button>
                                </form>
                            @else
                                <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.activate', $promotion->id) }}">@csrf
                                    <button class="ui-btn ui-btn--primary ui-btn--sm" type="submit">{{ $r($promotion->status === 'paused' ? 'action.resume' : 'action.activate') }}</button>
                                </form>
                            @endif
                        <a class="ui-btn ui-btn--outline ui-btn--sm" href="{{ route('admin.promotions.results', $promotion->id) }}">{{ $r('results.action') }}</a>
                        <a class="ui-btn ui-btn--outline ui-btn--sm" href="{{ route('admin.promotions.edit', $promotion->id) }}">{{ $r('action.edit') }}</a>
                        <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.duplicate', $promotion->id) }}">@csrf
                            <button class="ui-btn ui-btn--outline ui-btn--sm" type="submit">{{ $r('action.duplicate') }}</button>
                        </form>
                        <form class="delete-post-form adm-inline-form" method="POST" action="{{ route('admin.promotions.destroy', $promotion->id) }}">@csrf @method('DELETE')
                            <button class="ui-btn ui-btn--ghost ui-btn--icon" type="submit" aria-label="{{ $r('action.delete', ['name' => $promotion->name]) }}" title="{{ __('partner.common.delete') }}"><x-icon name="trash" size="18" /></button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</div>
@include('layouts/deleteConfirm')
@endsection
