<?php

namespace App\Http\Controllers\Platform;

use App\AuditLog;
use App\Http\Controllers\Controller;
use App\Platform\FeeConfigValidator;
use App\Platform\FeeSchedule;
use App\Platform\FeeSimulator;
use App\Analytics\Period;
use Illuminate\Http\JsonResponse;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Carbon;
use App\Platform\FeeDataset;

// Platform fee configuration of the admin (Maps tab, .claude/plans/PIANO_FEE_PIATTAFORMA.md). The only writer of
// platform_fee_tiers / platform_fee_settings besides the first-run seeder. Every change leaves an audit row with the
// old and the new values. A set of brackets that is in use must stay valid (no gap, no overlap, starts at 0, the
// last one open); a kind the active model does not use may be edited step by step.
class FeeController extends Controller
{
    public function updateModel(Request $request): RedirectResponse
    {
        $data = $request->validate(['model' => ['required', Rule::in(PlatformFeeSetting::MODELS)]]);
        $setting = PlatformFeeSetting::firstOrCreate([], ['model' => PlatformFeeSetting::LEGACY]);
        $old = $setting->model;

        DB::transaction(function () use ($setting, $data, $request) {
            $setting->model = $data['model'];
            $setting->updated_by = $request->user()->id;
            $setting->save();
            $this->assertInUseIsValid($setting);
        });
        $this->changed();
        if ($old !== $data['model']) {
            AuditLog::record(AuditLog::FEE_MODEL_CHANGED, $setting, ['changes' => ['model' => [$old, $data['model']]]]);
        }

        return $this->back('platform.fees.flash.model');
    }

    /** the cap comes as a percentage (1-100) from the form and is stored as a fraction */
    public function updateConstraints(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'max_effective_rate' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'min_margin_per_order' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);
        $setting = PlatformFeeSetting::firstOrCreate([], ['model' => PlatformFeeSetting::LEGACY]);
        $rate = ($data['max_effective_rate'] ?? null) === null ? null : round($data['max_effective_rate'] / 100, 4);
        $margin = ($data['min_margin_per_order'] ?? null) === null ? null : round((float) $data['min_margin_per_order'], 2);
        $old = ['max_effective_rate' => $setting->max_effective_rate, 'min_margin_per_order' => $setting->min_margin_per_order];

        $setting->max_effective_rate = $rate;
        $setting->min_margin_per_order = $margin;
        $setting->updated_by = $request->user()->id;
        $setting->save();
        $this->changed();
        $new = ['max_effective_rate' => $setting->max_effective_rate, 'min_margin_per_order' => $setting->min_margin_per_order];
        if ($old !== $new) {
            AuditLog::record(AuditLog::FEE_CONSTRAINTS_CHANGED, $setting, ['old' => $old, 'new' => $new]);
        }

        return $this->back('platform.fees.flash.constraints');
    }

    public function store(Request $request, string $kind): RedirectResponse
    {
        $kind = $this->kind($kind);
        $attributes = $this->tierAttributes($request, $kind);
        $tier = DB::transaction(function () use ($kind, $attributes, $request) {
            $tier = new PlatformFeeTier($attributes + ['kind' => $kind, 'sort' => (int) PlatformFeeTier::where('kind', $kind)->max('sort') + 1]);
            $tier->updated_by = $request->user()->id;
            $tier->save();
            $this->assertInUseIsValid();

            return $tier;
        });
        $this->changed();
        AuditLog::record(AuditLog::FEE_TIER_CREATED, $tier, ['new' => $this->snapshot($tier)]);

        return $this->back('platform.fees.flash.saved');
    }

    public function update(Request $request, PlatformFeeTier $tier): RedirectResponse
    {
        $old = $this->snapshot($tier);
        $attributes = $this->tierAttributes($request, $tier->kind);
        DB::transaction(function () use ($tier, $attributes, $request) {
            $tier->fill($attributes);
            $tier->updated_by = $request->user()->id;
            $tier->save();
            $this->assertInUseIsValid();
        });
        $this->changed();
        AuditLog::record(AuditLog::FEE_TIER_UPDATED, $tier, ['old' => $old, 'new' => $this->snapshot($tier->fresh())]);

        return $this->back('platform.fees.flash.saved');
    }

    public function destroy(PlatformFeeTier $tier): RedirectResponse
    {
        $old = $this->snapshot($tier);
        DB::transaction(function () use ($tier) {
            $tier->delete();
            $this->assertInUseIsValid();
        });
        $this->changed();
        AuditLog::record(AuditLog::FEE_TIER_DELETED, $tier, ['old' => $old]);

        return $this->back('platform.fees.flash.deleted');
    }

    /** the brackets of one kind from a whole-set request (rows of amount, to, value) */
    private function validatedSet(Request $request, string $kind, ?string $field = null): array
    {
        $progressive = $kind === PlatformFeeTier::PROGRESSIVE;
        $key = $field ?? 'tiers';
        $data = $request->validate([
            $key => ['nullable', 'array', 'max:50'],
            "{$key}.*.from_amount" => ['required', 'numeric', 'min:0', 'max:100000000'],
            "{$key}.*.to_amount" => ['nullable', 'numeric', 'max:100000000'],
            "{$key}.*.value" => ['required', 'numeric', 'min:0', $progressive ? 'max:100' : 'max:1000'],
        ]);
        $rows = $data[$key] ?? [];

        return array_map(fn (array $r) => [
            'from' => round((float) $r['from_amount'], 2),
            'to' => ($r['to_amount'] ?? null) === null || $r['to_amount'] === '' ? null : round((float) $r['to_amount'], 2),
            'value' => $progressive ? round((float) $r['value'] / 100, 4) : round((float) $r['value'], 4),
        ], array_values($rows));
    }

    /** a set is stored only if it is valid; an empty set is allowed only for a kind the active model does not use */
    private function assertSetIsStorable(string $kind, array $brackets): void
    {
        if ($brackets === []) {
            $model = PlatformFeeSetting::query()->value('model') ?? PlatformFeeSetting::LEGACY;
            if (in_array($model, [PlatformFeeSetting::LEGACY, $kind === PlatformFeeTier::FIXED ? PlatformFeeSetting::PROGRESSIVE : PlatformFeeSetting::FIXED], true)) {
                return;
            }
        }
        $errors = FeeConfigValidator::bracketErrors($kind, $brackets, $kind === PlatformFeeTier::PROGRESSIVE);
        if ($errors !== []) {
            throw ValidationException::withMessages($this->messages($errors));
        }
    }

    private function kind(string $kind): string
    {
        abort_unless(in_array($kind, [PlatformFeeTier::FIXED, PlatformFeeTier::PROGRESSIVE], true), 404);

        return $kind;
    }

    /** one bracket from the form: euros for fixed, a percentage (stored as a fraction) for progressive */
    private function tierAttributes(Request $request, string $kind): array
    {
        $progressive = $kind === PlatformFeeTier::PROGRESSIVE;
        $data = $request->validate([
            'from_amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'to_amount' => ['nullable', 'numeric', 'gt:from_amount', 'max:100000000'],
            'value' => ['required', 'numeric', 'min:0', $progressive ? 'max:100' : 'max:1000'],
        ]);

        return [
            'from_amount' => round((float) $data['from_amount'], 2),
            'to_amount' => ($data['to_amount'] ?? null) === null ? null : round((float) $data['to_amount'], 2),
            'value' => $progressive ? round($data['value'] / 100, 4) : round((float) $data['value'], 4),
        ];
    }

    /** the kinds the active model uses must be valid after every change: otherwise the change is refused (activation rule) */
    private function assertInUseIsValid(?PlatformFeeSetting $setting = null): void
    {
        $setting ??= PlatformFeeSetting::first();
        $model = $setting?->model ?? PlatformFeeSetting::LEGACY;
        $brackets = [
            PlatformFeeTier::FIXED => $this->bracketsOf(PlatformFeeTier::FIXED),
            PlatformFeeTier::PROGRESSIVE => $this->bracketsOf(PlatformFeeTier::PROGRESSIVE),
        ];
        $errors = FeeConfigValidator::forModel($model, $brackets);
        if ($errors !== []) {
            throw ValidationException::withMessages($this->messages($errors));
        }
    }

    /** @return list<array{from: float, to: ?float, value: float}> */
    private function bracketsOf(string $kind): array
    {
        return PlatformFeeTier::where('kind', $kind)->orderBy('from_amount')->get()
            ->map(fn ($t) => ['from' => (float) $t->from_amount, 'to' => $t->to_amount === null ? null : (float) $t->to_amount, 'value' => (float) $t->value])->all();
    }

    /** error messages keyed by the field they belong to, so that the form shows them where they are needed */
    private function messages(array $errors): array
    {
        $out = [];
        foreach ($errors as $e) {
            $out["tiers_{$e['kind']}"][] = $e['message'];
        }

        return $out;
    }

    /**
     * The whole set of one kind, saved in one transaction: the only way to change a boundary or to delete a bracket of the active
     * model (the set is validated as a whole, then replaced, then audited with the old and the new set).
     */
    public function replace(Request $request, string $kind): RedirectResponse
    {
        $kind = $this->kind($kind);
        $brackets = $this->validatedSet($request, $kind);
        $old = $this->bracketsOf($kind);
        $this->assertSetIsStorable($kind, $brackets);
        DB::transaction(function () use ($kind, $brackets, $request) {
            PlatformFeeTier::where('kind', $kind)->delete();
            foreach ($brackets as $i => $b) {
                $tier = new PlatformFeeTier(['kind' => $kind, 'from_amount' => $b['from'], 'to_amount' => $b['to'], 'value' => $b['value'], 'sort' => $i + 1]);
                $tier->updated_by = $request->user()->id;
                $tier->save();
            }
            $this->assertInUseIsValid();
        });
        $this->changed();
        AuditLog::record(AuditLog::FEE_TIERS_REPLACED, null, ['kind' => $kind, 'old' => $old, 'new' => $brackets]);

        return $this->back('platform.fees.flash.saved');
    }

    /**
     * Simulation only (read-only, nothing is written): the candidate set and model against the saved configuration, over the
     * period asked (default: the last 12 months). Answers JSON: errors and warnings, the saved and the candidate numbers, the delta.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'model' => ['required', Rule::in(PlatformFeeSetting::MODELS)],
            'max_effective_rate' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $fixed = $this->validatedSet($request, PlatformFeeTier::FIXED, 'fixed');
        $progressive = $this->validatedSet($request, PlatformFeeTier::PROGRESSIVE, 'progressive');
        $cap = ($data['max_effective_rate'] ?? null) === null ? null : round($data['max_effective_rate'] / 100, 4);
        $errors = FeeConfigValidator::forModel($data['model'], [PlatformFeeTier::FIXED => $fixed, PlatformFeeTier::PROGRESSIVE => $progressive]);
        $warnings = [...FeeConfigValidator::warnings(PlatformFeeTier::FIXED, $fixed, $cap), ...FeeConfigValidator::warnings(PlatformFeeTier::PROGRESSIVE, $progressive, $cap)];

        $to = isset($data['to']) ? Carbon::parse($data['to']) : now();
        $from = isset($data['from']) ? Carbon::parse($data['from']) : $to->copy()->subMonths(12);
        $period = Period::make($from->toDateString(), $to->toDateString());
        $saved = FeeSchedule::load();
        $candidate = FeeSimulator::schedule($data['model'], $fixed, $progressive, $cap);
        $sim = new FeeSimulator(FeeDataset::load($period), $saved->minMarginPerOrder, $cap);
        $result = $sim->compare(['candidate' => $candidate], $saved);

        return response()->json([
            'valid' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'baseline' => $result['baseline'],
            'candidate' => $result['candidate'],
            'disclosure' => 'Simulation on the completed orders of the period. Nothing is saved; the real fees are unchanged until the set is applied.',
        ]);
    }

    private function snapshot(PlatformFeeTier $tier): array
    {
        return ['kind' => $tier->kind, 'from' => (float) $tier->from_amount, 'to' => $tier->to_amount === null ? null : (float) $tier->to_amount, 'value' => (float) $tier->value];
    }

    /** the schedule changed: dashboards and the assistant must read the new one */
    private function changed(): void
    {
        FeeSchedule::forget();
    }

    private function back(string $flash): RedirectResponse
    {
        return redirect()->route('platform.maps', request()->only(['from', 'to', 'city', 'cuisine']))->with('status', __($flash));
    }
}
