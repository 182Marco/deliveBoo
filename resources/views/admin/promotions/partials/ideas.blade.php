{{--
    Ideas of the promotions list (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.4, S1): each card shows the sentence
    of PromotionSummary; «Activate» posts the idea as it is (StorePromotionRequest takes `preset` as the defaults),
    «Customise» opens the form filled in. Open when the restaurant has no promotion yet.
--}}
<details class="adm-promo-section adm-promo-ideas-box" @if ($open) open @endif>
    <summary class="adm-promo-summary-row">{{ __('partner.promotions.form.presets') }} · <span class="adm-promo-section-value">{{ __('partner.promotions.ideas.hint') }}</span></summary>
    <ul class="adm-promo-ideas">
        @foreach ($ideas as $key => $idea)
            <li class="adm-promo-idea">
                <p id="idea-{{ $key }}" class="adm-promo-idea-name">{{ __('partner.promotions.form.preset.'.$key) }}</p>
                <p class="adm-promo-details">{{ $idea === null ? __('partner.promotions.ideas.special') : implode(' · ', [$idea['headline'], ...$idea['details']]) }}</p>
                <div class="adm-promo-actions adm-promo-idea-actions">
                    @if ($idea !== null)
                        <form class="adm-inline-form" method="POST" action="{{ route('admin.promotions.store', $restaurant->slug) }}">
                            @csrf
                            <input type="hidden" name="preset" value="{{ $key }}">
                            <button type="submit" name="intent" value="activate" class="ui-btn ui-btn--dark ui-btn--sm" aria-describedby="idea-{{ $key }}">{{ __('partner.promotions.action.activate') }}</button>
                        </form>
                    @endif
                    <a class="ui-btn ui-btn--outline ui-btn--sm" href="{{ route('admin.promotions.create', [$restaurant->slug, 'preset' => $key]) }}" aria-describedby="idea-{{ $key }}">{{ __($idea === null ? 'partner.promotions.ideas.chooseDishes' : 'partner.promotions.ideas.customize') }}</a>
                </div>
            </li>
        @endforeach
    </ul>
</details>
