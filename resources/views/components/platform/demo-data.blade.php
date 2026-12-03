{{-- card «Demo data» (App\Demo\Freshness::summary): how many days ago the daily job generated data, red when stale --}}
@props(['data'])

<section @class(['ui-notice', 'plat-demo-data', 'ui-notice--error' => $data['stale'], 'ui-notice--success' => ! $data['stale']]) aria-label="{{ __('platform.charts.demoData.title') }}">
    <x-icon name="clock" size="18" />
    <div>
        <p class="plat-demo-data-title">{{ __('platform.charts.demoData.title') }}</p>
        <p>
            {{ $data['days'] === null ? __('platform.charts.demoData.never') : trans_choice('platform.charts.demoData.updated', $data['days']) }}
            @if ($data['horizon'])
                {{ __('platform.charts.demoData.horizon', ['date' => \Carbon\Carbon::parse($data['horizon'])->isoFormat('D MMM YYYY')]) }}
            @endif
        </p>
        @if ($data['stale'])
            <p>{{ __('platform.charts.demoData.stale') }}</p>
        @endif
    </div>
</section>
