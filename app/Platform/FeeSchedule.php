<?php

namespace App\Platform;

use App\PlatformFeeSetting;
use App\PlatformFeeTier;

/**
 * The one place where the platform fee is calculated (.claude/plans/PIANO_FEE_PIATTAFORMA.md).
 *
 * - fixed fee        EUR per order, by the order amount: bracket [from, to) (lower limit included)
 * - progressive fee  share of the restaurant's turnover of the calendar month: each rate applies only to the part
 *                    of the turnover that falls inside its own bracket [from, to)
 * - combined         fixed + progressive, summed per restaurant and month
 * - cap              max_effective_rate: the fee applied to a restaurant in a month is min(fee, cap × turnover);
 *                    "effective" = fee / turnover, never the nominal rate of a bracket. It applies to EVERY model, the percentage one
 *                    included (PIANO_FEE_UX §00.1): min(fee of the model, cap × monthly turnover), rounded to the cent once.
 * - legacy           the percentage commission: legacyRate of each completed order (PlatformFeeSetting::commission_rate, NULL =
 *                    config platform.commission_rate); also the fallback when the chosen
 *                    model has no valid brackets, so a bad configuration never changes the numbers silently to zero.
 * All amounts are rounded to the cent bracket by bracket; no database access outside load().
 */
final class FeeSchedule
{
    private const INSTANCE = 'platform.fee-schedule';

    /** the percentage used by a value object built without a configuration (tests, candidates that do not depend on the rate) */
    public const DEFAULT_RATE = 0.25;

    private ?string $effective = null;

    /** @param array<int, array{from: float, to: ?float, value: float}> $fixed @param array<int, array{from: float, to: ?float, value: float}> $progressive */
    public function __construct(
        public readonly string $model = PlatformFeeSetting::LEGACY,
        public readonly array $fixed = [],
        public readonly array $progressive = [],
        public readonly ?float $maxEffectiveRate = null,
        public readonly ?float $minMarginPerOrder = null,
        public readonly float $legacyRate = self::DEFAULT_RATE,
    ) {
    }

    /** the schedule stored by the admin (one load per request; forget() after a change) */
    public static function load(): self
    {
        // one load per request (the container is rebuilt for every request and every test)
        if (! app()->bound(self::INSTANCE)) {
            app()->instance(self::INSTANCE, self::fromDatabase());
        }

        return app(self::INSTANCE);
    }

    public static function forget(): void
    {
        app()->forgetInstance(self::INSTANCE);
    }

    private static function fromDatabase(): self
    {
        $setting = PlatformFeeSetting::query()->first();
        $tiers = PlatformFeeTier::query()->orderBy('kind')->orderBy('from_amount')->get();
        $of = fn (string $kind) => $tiers->where('kind', $kind)->map(fn ($t) => [
            'from' => (float) $t->from_amount, 'to' => $t->to_amount === null ? null : (float) $t->to_amount, 'value' => (float) $t->value,
        ])->values()->all();

        return new self(
            $setting?->model ?? PlatformFeeSetting::LEGACY,
            $of(PlatformFeeTier::FIXED),
            $of(PlatformFeeTier::PROGRESSIVE),
            $setting?->max_effective_rate,
            $setting?->min_margin_per_order,
            // the percentage of the legacy model: the admin's value, or the config default while none is saved (NULL)
            $setting?->commission_rate !== null ? (float) $setting->commission_rate : (float) config('platform.commission_rate'),
        );
    }

    /** the model really applied: the chosen one, or legacy when its brackets are missing or invalid */
    public function effectiveModel(): string
    {
        return $this->effective ??= $this->resolveModel();
    }

    private function resolveModel(): string
    {
        $needsFixed = in_array($this->model, [PlatformFeeSetting::FIXED, PlatformFeeSetting::COMBINED], true);
        $needsProgressive = in_array($this->model, [PlatformFeeSetting::PROGRESSIVE, PlatformFeeSetting::COMBINED], true);
        if (! in_array($this->model, PlatformFeeSetting::MODELS, true)
            || ($needsFixed && self::validateBrackets($this->fixed, false) !== [])
            || ($needsProgressive && self::validateBrackets($this->progressive, true) !== [])
            || ($this->maxEffectiveRate !== null && ($this->maxEffectiveRate <= 0 || $this->maxEffectiveRate > 1))) {
            return PlatformFeeSetting::LEGACY;
        }

        return $this->model;
    }

    /** true when the chosen model is not applied because its configuration is not valid */
    public function isFallback(): bool
    {
        return $this->effectiveModel() !== $this->model;
    }

    public function usesFixed(): bool
    {
        return in_array($this->effectiveModel(), [PlatformFeeSetting::FIXED, PlatformFeeSetting::COMBINED], true);
    }

    public function usesProgressive(): bool
    {
        return in_array($this->effectiveModel(), [PlatformFeeSetting::PROGRESSIVE, PlatformFeeSetting::COMBINED], true);
    }

    /** the fixed fee of one order of this amount */
    public function fixedFor(float $orderAmount): float
    {
        foreach ($this->fixed as $b) {
            if ($orderAmount >= $b['from'] && ($b['to'] === null || $orderAmount < $b['to'])) {
                return round($b['value'], 2);
            }
        }

        return 0.0;
    }

    /** the progressive fee of a restaurant-month: each rate applies only to the turnover inside its bracket */
    public function progressiveFor(float $monthlyTurnover): float
    {
        $cents = 0;
        foreach ($this->progressive as $b) {
            $upper = $b['to'] === null ? $monthlyTurnover : min($monthlyTurnover, $b['to']);
            $part = $upper - $b['from'];
            if ($part > 0) {
                $cents += (int) round(round($part * $b['value'], 2) * 100);
            }
        }

        return $cents / 100;
    }

    /**
     * The fee of a restaurant in a month, from its turnover and the sum of the fixed fees of its orders
     * ($fixedTotal: exact when summed over the real orders, an estimate for frozen months, see FeeSimulator).
     */
    public function monthFee(float $turnover, float $fixedTotal = 0.0): float
    {
        $model = $this->effectiveModel();
        if ($model === PlatformFeeSetting::LEGACY) {
            return $this->capped(round($turnover * $this->legacyRate, 2), $turnover);
        }
        $fee = ($this->usesFixed() ? $fixedTotal : 0.0) + ($this->usesProgressive() ? $this->progressiveFor($turnover) : 0.0);

        return $this->capped(round($fee, 2), $turnover);
    }

    /**
     * What Foodsy keeps on ONE order of this amount (the example shown to the admin). The monthly parts do not belong to one order:
     * the progressive part and the cap work on the month, so they are reported by 'basis', not added here.
     *
     * @return array{amount: float, fee: ?float, basis: string}
     */
    public function orderExample(float $amount): array
    {
        if ($this->effectiveModel() === PlatformFeeSetting::LEGACY) {
            return ['amount' => $amount, 'fee' => round($amount * $this->legacyRate, 2), 'basis' => 'percentage'];
        }
        if ($this->usesFixed()) {
            return ['amount' => $amount, 'fee' => $this->fixedFor($amount), 'basis' => 'fixed'];
        }

        return ['amount' => $amount, 'fee' => null, 'basis' => 'monthly'];
    }

    /** the fee of a restaurant-month computed from the amounts of its orders */
    public function monthFeeForOrders(float $turnover, array $orderAmounts): float
    {
        $fixed = 0.0;
        if ($this->usesFixed()) {
            foreach ($orderAmounts as $amount) {
                $fixed += $this->fixedFor((float) $amount);
            }
        }

        return $this->monthFee($turnover, round($fixed, 2));
    }

    /** the cap applied to a fee of a restaurant-month ("effective" rate = fee / turnover) */
    public function capped(float $fee, float $turnover): float
    {
        if ($this->maxEffectiveRate === null) {
            return $fee;
        }

        return min($fee, round($turnover * $this->maxEffectiveRate, 2));
    }

    /** true when the cap would cut this fee */
    public function exceedsCap(float $fee, float $turnover): bool
    {
        return $this->maxEffectiveRate !== null && $fee > round($turnover * $this->maxEffectiveRate, 2);
    }

    /** the percentage of the legacy model (the percentage commission) */
    public function legacyRate(): float
    {
        return $this->legacyRate;
    }

    /** short description of what is applied, for the dashboards */
    public function label(): string
    {
        return match ($this->effectiveModel()) {
            PlatformFeeSetting::FIXED => 'fixed',
            PlatformFeeSetting::PROGRESSIVE => 'progressive',
            PlatformFeeSetting::COMBINED => 'combined',
            default => 'legacy',
        };
    }

    /** changes whenever the admin changes a bracket, the model or a constraint: part of every cache key */
    public function version(): string
    {
        return substr(md5(json_encode([$this->model, $this->fixed, $this->progressive, $this->maxEffectiveRate, $this->minMarginPerOrder, $this->legacyRate])), 0, 12);
    }

    /**
     * Codes of the problems of one kind of brackets (empty = valid): the rules live in FeeConfigValidator.
     * Brackets: [['from' =>, 'to' =>, 'value' =>], …].
     */
    public static function validateBrackets(array $brackets, bool $percent): array
    {
        return FeeConfigValidator::codes($percent ? PlatformFeeTier::PROGRESSIVE : PlatformFeeTier::FIXED, $brackets, $percent);
    }

    /** problems of the constraints on their own (codes) */
    public static function validateConstraints(?float $maxEffectiveRate, ?float $minMarginPerOrder): array
    {
        return array_values(array_unique(array_column(FeeConfigValidator::constraintErrors($maxEffectiveRate, $minMarginPerOrder, false), 'code')));
    }

    /**
     * Constraints that cannot be met together on a dataset: the cap limits the fee per order to cap × average
     * order, which must cover the minimum margin plus the simulated delivery cost.
     */
    public static function incompatible(?float $maxEffectiveRate, ?float $minMarginPerOrder, float $averageOrder, float $deliveryCost): bool
    {
        return $maxEffectiveRate !== null && $minMarginPerOrder !== null && $averageOrder > 0
            && $maxEffectiveRate * $averageOrder < $minMarginPerOrder + $deliveryCost;
    }
}
