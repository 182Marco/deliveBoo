<?php

namespace Tests\Feature\Platform;

use App\Platform\FeeConfigValidator;
use Tests\TestCase;

// The shared validator of the fee brackets (.claude/plans/PIANO_FEE_PIATTAFORMA.md, demo rationalisation): structured errors
// that name the row and the value to change, and warnings that never block.
class FeeConfigValidatorTest extends TestCase
{
    public function test_a_gap_names_the_two_brackets_and_the_value_to_set(): void
    {
        $e = FeeConfigValidator::bracketErrors('fixed', [
            ['from' => 0.0, 'to' => 20.0, 'value' => 1.0], ['from' => 20.01, 'to' => 50.0, 'value' => 1.0], ['from' => 50.0, 'to' => null, 'value' => 0.5],
        ], false);
        $this->assertCount(1, $e);
        $this->assertSame('gap', $e[0]['code']);
        $this->assertSame(2, $e[0]['row']);
        $this->assertSame(FeeConfigValidator::BLOCKS_SAVE, $e[0]['blocks']);
        $this->assertStringContainsString('20,00 €', $e[0]['message']); // the fix is the previous "to": 20 €, the upper limit is excluded
    }

    public function test_an_overlap_names_the_upper_limit_to_move(): void
    {
        $e = FeeConfigValidator::bracketErrors('progressive', [
            ['from' => 0.0, 'to' => 3000.0, 'value' => 0.15], ['from' => 2500.0, 'to' => null, 'value' => 0.2],
        ], true);
        $this->assertSame('overlap', $e[0]['code']);
        $this->assertStringContainsString('2.500,00 €', $e[0]['message']);
    }

    public function test_a_valid_set_with_excluded_upper_limits_has_no_errors(): void
    {
        $this->assertSame([], FeeConfigValidator::bracketErrors('fixed', [
            ['from' => 0.0, 'to' => 20.0, 'value' => 1.0], ['from' => 20.0, 'to' => 50.0, 'value' => 0.75], ['from' => 50.0, 'to' => null, 'value' => 0.5],
        ], false));
    }

    public function test_the_model_activation_is_blocked_by_the_kind_it_uses_only(): void
    {
        $errors = FeeConfigValidator::forModel('fixed', [
            'fixed' => [['from' => 0.0, 'to' => null, 'value' => 1.0], ['from' => 5.0, 'to' => null, 'value' => 1.0]],
            'progressive' => [],
        ]);
        $this->assertSame(['activate'], array_values(array_unique(array_column($errors, 'blocks'))));
        $this->assertSame([], FeeConfigValidator::forModel('legacy', ['fixed' => [], 'progressive' => []]));
    }

    public function test_warnings_explain_what_to_check_and_never_block(): void
    {
        $w = FeeConfigValidator::warnings('progressive', [['from' => 0.0, 'to' => null, 'value' => 0.25]], 0.05);
        $this->assertSame('rate_above_cap', $w[0]['code']);
        $this->assertSame(FeeConfigValidator::BLOCKS_NONE, $w[0]['blocks']);
        $this->assertStringContainsString('5 %', $w[0]['message']);
        $fixed = FeeConfigValidator::warnings('fixed', [['from' => 0.0, 'to' => 20.0, 'value' => 1.0], ['from' => 20.0, 'to' => null, 'value' => 2.0]], null);
        $this->assertContains('fee_increases', array_column($fixed, 'code'));
    }

    public function test_the_incompatible_pair_of_the_brief_says_which_number_would_make_it_hold(): void
    {
        $w = FeeConfigValidator::incompatibility(0.05, 1.0, 30.0, 5.0);
        $this->assertSame('incompatible', $w['code']);
        $this->assertStringContainsString('120,00 €', $w['message']); // 6 € needed = 1 € margin + 5 € delivery, at 5 % of an order
        $this->assertNull(FeeConfigValidator::incompatibility(0.05, 1.0, 150.0, 5.0));
    }
}
