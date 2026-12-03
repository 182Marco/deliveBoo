@extends('layouts.app')

@section('title', __('partner.promotions.title').' · '.$restaurant->name)

@php
    $p = fn (string $key, array $replace = []) => __("partner.promotions.{$key}", $replace);
    // badge of each derived state (Promotion::state)
    $badges = [
        'draft' => 'ui-badge',
        'scheduled' => 'ui-badge ui-badge--saffron',
        'live' => 'ui-badge ui-badge--basil',
        'paused' => 'ui-badge ui-badge--outline',
        'expired' => 'ui-badge ui-badge--muted',
        'exhausted' => 'ui-badge ui-badge--muted',
    ];
    $price = fn (float $amount) => '€'.number_format($amount, 2);
@endphp

@section('content')
<div class="ui-container">
    <a class="adm-back" href="{{ route('admin.restaurants.show', $restaurant->id) }}"><x-icon name="arrow-left" size="18" /> {{ $restaurant->name }}</a>

    <div class="adm-page-head">
        <div class="adm-page-intro">
            <p class="ui-eyebrow">{{ $restaurant->name }}</p>
            <h1 class="ui-title">{{ $p('title') }}</h1>
            <p class="ui-muted">{{ $p('lead') }}</p>
        </div>
        <a class="ui-btn ui-btn--primary" href="{{ route('admin.promotions.create', $restaurant->slug) }}"><x-icon name="plus" /> {{ $p('form.new') }}</a>
    </div>

    @if (session('promotionDone'))
        <div class="ui-notice ui-notice--success adm-flash" role="status"><x-icon name="check" /> <p>{{ session('promotionDone') }}</p></div>
    @endif
    @if (session('promotionError'))
        <div class="ui-notice ui-notice--error adm-flash" role="alert">{{ session('promotionError') }}</div>
    @endif

    @if ($counts['all'] === 0)
        <div class="ui-empty">
            <img class="ui-empty-mark" src="{{ asset('images/foodsy-mark.svg') }}" alt="">
            <p class="ui-subtitle">{{ $p('emptyTitle') }}</p>
            <p class="ui-muted">{{ $p('emptyText') }}</p>
            {{-- the first contact is already the quick path: one click on an idea opens the form filled in --}}
            <p class="adm-legend">{{ $p('form.presets') }}</p>
            <div class="adm-promo-chips adm-promo-chips--center">
                @foreach (array_keys(\App\Promotions\PromotionForm::PRESETS) as $key)
                    <a class="ui-chip" href="{{ route('admin.promotions.create', [$restaurant->slug, 'preset' => $key]) }}">{{ $p('form.preset.'.$key) }}</a>
                @endforeach
            </div>
        </div>
    @else
        <nav class="adm-promo-filters" aria-label="{{ $p('filterLabel') }}">
            @foreach ($counts as $key => $count)
                @if ($count > 0 || $key === $filter)
                    <a @class(['ui-chip', 'ui-chip--active' => $key === $filter])
                        href="{{ route('admin.promotions.index', $key === 'all' ? $restaurant->slug : [$restaurant->slug, 'state' => $key]) }}"
                        @if ($key === $filter) aria-current="page" @endif
                    >{{ $p('filter.'.$key) }} <span class="adm-promo-count">{{ $count }}</span></a>
                @endif
            @endforeach
        </nav>

        @if ($promotions->isEmpty())
            <p class="ui-muted">{{ $p('emptyFilter') }}</p>
        @else
            <ul class="adm-promos">
                @foreach ($promotions as $promotion)
                    @php($kpi = $kpis[$promotion->id] ?? ['uses' => 0, 'discount' => 0, 'revenue' => 0])
                    <li id="promotion-{{ $promotion->id }}" class="adm-promo">
                        <div class="adm-promo-top">
                            <h2 id="promotion-name-{{ $promotion->id }}" class="adm-promo-name">{{ $promotion->name }}</h2>
                            <span class="{{ $badges[$promotion->state] }}">{{ $p('state.'.$promotion->state) }}</span>
                        </div>
                        <p class="adm-promo-headline">{{ $summaries[$promotion->id]['headline'] }}</p>
                        @if ($summaries[$promotion->id]['details'] !== [])
                            <p class="adm-promo-details">{{ implode(' · ', $summaries[$promotion->id]['details']) }}</p>
                        @endif
                        @if ($promotion->redemptions_exists)
                            <p class="adm-meta"><x-icon name="lock" size="16" /> {{ $p('locked') }}</p>
                        @endif

                        <dl class="adm-promo-kpis">
                            <div class="adm-promo-kpi">
                                <dt class="adm-promo-kpi-label">{{ $p('kpi.uses') }}</dt>
                                <dd class="adm-promo-kpi-value">{{ $kpi['uses'] }}</dd>
                            </div>
                            <div class="adm-promo-kpi">
                                <dt class="adm-promo-kpi-label">{{ $p('kpi.discount') }}</dt>
                                <dd class="adm-promo-kpi-value ui-price">{{ $price($kpi['discount']) }}</dd>
                            </div>
                            <div class="adm-promo-kpi">
                                <dt class="adm-promo-kpi-label">{{ $p('kpi.orders') }}</dt>
                                <dd class="adm-promo-kpi-value ui-price">{{ $price($kpi['revenue']) }}</dd>
                            </div>
                        </dl>

                        <div class="adm-promo-actions">
                            <a class="ui-btn ui-btn--outline ui-btn--sm" href="{{ route('admin.promotions.edit', $promotion->id) }}" aria-describedby="promotion-name-{{ $promotion->id }}"><x-icon name="edit" size="16" /> {{ __('partner.common.edit') }}</a>
                            @if ($promotion->status === \App\Promotion::DRAFT)
                                <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.activate', $promotion->id) }}">
                                    @csrf
                                    <button type="submit" class="ui-btn ui-btn--dark ui-btn--sm" aria-describedby="promotion-name-{{ $promotion->id }}">{{ $p('action.activate') }}</button>
                                </form>
                            @elseif ($promotion->status === \App\Promotion::PAUSED)
                                <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.resume', $promotion->id) }}">
                                    @csrf
                                    <button type="submit" class="ui-btn ui-btn--dark ui-btn--sm" aria-describedby="promotion-name-{{ $promotion->id }}">{{ $p('action.resume') }}</button>
                                </form>
                            @elseif (in_array($promotion->state, ['live', 'scheduled'], true))
                                <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.pause', $promotion->id) }}">
                                    @csrf
                                    <button type="submit" class="ui-btn ui-btn--outline ui-btn--sm" aria-describedby="promotion-name-{{ $promotion->id }}">{{ $p('action.pause') }}</button>
                                </form>
                            @endif
                            <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.duplicate', $promotion->id) }}">
                                @csrf
                                <button type="submit" class="ui-btn ui-btn--outline ui-btn--sm" aria-describedby="promotion-name-{{ $promotion->id }}"><x-icon name="repeat" size="16" /> {{ $p('action.duplicate') }}</button>
                            </form>
                            <form class="delete-post-form adm-inline-form" method="POST" action="{{ route('admin.promotions.destroy', $promotion->id) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="ui-btn ui-btn--ghost ui-btn--sm" aria-describedby="promotion-name-{{ $promotion->id }}"><x-icon name="trash" size="16" /> {{ __('partner.common.delete') }}</button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        {{ $promotions->links() }}
    @endif
</div>
@include('layouts/deleteConfirm')
@endsection
