<?php

namespace App\Platform;

/**
 * The short summary of a simulation shown to the admin (PIANO_FEE_UX step 6). A presenter: it reads numbers that FeeSimulator and
 * FeeSchedule already computed and arranges them; it computes nothing new.
 */
class FeePreviewSummary
{
    /** the example order of the admin's sentence ("Su un ordine di 30 €, Foodsy trattiene …") */
    public const EXAMPLE_AMOUNT = 30.0;

    /**
     * @param array<string, mixed> $compare the output of FeeSimulator::compare (baseline and candidate)
     * @return array<string, mixed>
     */
    public static function of(array $compare, FeeSchedule $saved, FeeSchedule $candidate): array
    {
        $base = $compare['baseline'];
        $cand = $compare['candidate'];
        $moves = $cand['restaurants_vs_baseline'];

        return [
            'example' => [
                'amount' => self::EXAMPLE_AMOUNT,
                'baseline' => $saved->orderExample(self::EXAMPLE_AMOUNT),
                'candidate' => $candidate->orderExample(self::EXAMPLE_AMOUNT),
                'capped_monthly' => $candidate->maxEffectiveRate !== null,
            ],
            'revenue' => [
                'baseline' => round($base['fees'], 2),
                'candidate' => round($cand['fees'], 2),
                'delta' => $cand['delta_vs_baseline']['fees'],
                'delta_pct' => $cand['delta_vs_baseline']['fees_pct'],
            ],
            'restaurants' => [
                'more' => $moves['count_more'],
                'less' => $moves['count_less'],
                'pay_more' => $moves['pay_more'],
                'pay_less' => $moves['pay_less'],
            ],
            'cap' => [
                'limit' => $cand['cap']['limit'],
                'months_capped' => $cand['cap']['months_capped'],
                'revenue_lost' => $cand['cap']['revenue_lost_to_cap'],
            ],
            'baseline_label' => $base['label'],
        ];
    }
}
