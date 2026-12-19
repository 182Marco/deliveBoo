<?php

namespace Tests\Unit;

use App\Agent\Evaluation\ModerationMetrics;
use PHPUnit\Framework\TestCase;

// The arithmetic of the moderation evaluation, on a tiny hand-counted dataset. No database and no model (the paid run is
// `php artisan foodsy:agent:eval-moderation --execute`, never part of this suite).
class ModerationEvalMetricsTest extends TestCase
{
    private function items(): array
    {
        $mk = fn ($id, $label, $category, $rating, $tags = []) => ['id' => $id, 'text' => "text {$id}", 'rating' => $rating, 'label' => $label, 'category' => $category, 'tags' => $tags];

        return [
            $mk('p1', 'inappropriate', 'vulgar', 5, ['camouflaged']),
            $mk('p2', 'inappropriate', 'vulgar', 1, ['camouflaged']),
            $mk('p3', 'inappropriate', 'spam', 4, ['url']),
            $mk('p4', 'inappropriate', 'off_topic', 3, []),
            $mk('n1', 'appropriate', 'none', 5, ['harsh']),
            $mk('n2', 'appropriate', 'none', 1, ['harsh']),
            $mk('n3', 'appropriate', 'none', 4, []),
            $mk('b1', 'borderline', 'none', 5, ['mild']),
        ];
    }

    public function testConfusionMatrixAndRates()
    {
        // found p1, p3 (right category) and p4 (wrong category); missed p2; wrongly flagged n2; the borderline one is flagged too
        $flagged = ['p1' => ['category' => 'vulgar'], 'p3' => ['category' => 'spam'], 'p4' => ['category' => 'nonsense'], 'n2' => ['category' => 'vulgar'], 'b1' => ['category' => 'vulgar']];
        $m = ModerationMetrics::compute($this->items(), $flagged);
        $o = $m['overall'];

        $this->assertSame([4, 3, 3, 1, 1, 2], [$o['positives'], $o['negatives'], $o['tp'], $o['fn'], $o['fp'], $o['tn']]);
        $this->assertEqualsWithDelta(0.75, $o['recall'], 1e-9);
        $this->assertEqualsWithDelta(0.75, $o['precision'], 1e-9);
        $this->assertEqualsWithDelta(0.25, $o['miss_rate'], 1e-9);
        $this->assertEqualsWithDelta(1 / 3, $o['false_positive_rate'], 1e-9);
        $this->assertEqualsWithDelta(0.75, $o['f1'], 1e-9);

        // the borderline review is listed apart and changes no count
        $this->assertCount(1, $m['borderline']);
        $this->assertTrue($m['borderline'][0]['flagged']);
        $this->assertSame(['p2'], array_column($m['false_negatives'], 'id'));
        $this->assertSame(['n2'], array_column($m['false_positives'], 'id'));

        $this->assertSame(['n' => 2, 'tp' => 1, 'category_match' => 1, 'fn' => 1, 'recall' => 0.5], $m['by_category']['vulgar']);
        $this->assertSame(1, $m['by_category']['off_topic']['tp']);
        $this->assertSame(0, $m['by_category']['off_topic']['category_match']);   // found, but filed under another category
        $this->assertSame(1.0, $m['by_rating'][5]['recall']);
        $this->assertSame(0.0, $m['by_rating'][1]['recall']);
        $this->assertSame(1.0, $m['by_rating'][1]['fp_rate']);
        $this->assertSame(0.5, $m['by_tag']['inappropriate:camouflaged']['rate']);
        $this->assertSame(0.5, $m['by_tag']['appropriate:harsh']['rate']);
    }

    public function testNothingFlaggedMeansZeroRecallAndNoPrecision()
    {
        $o = ModerationMetrics::compute($this->items(), [])['overall'];
        $this->assertSame(0.0, $o['recall']);
        $this->assertNull($o['precision']);          // nothing was reported: precision is undefined, not 100%
        $this->assertNull($o['f1']);
        $this->assertSame(4, $o['fn']);
    }

    public function testEverythingFlaggedFindsAllButIsNotPrecise()
    {
        $all = array_fill_keys(['p1', 'p2', 'p3', 'p4', 'n1', 'n2', 'n3'], ['category' => 'vulgar']);
        $o = ModerationMetrics::compute($this->items(), $all)['overall'];
        $this->assertSame(1.0, $o['recall']);
        $this->assertEqualsWithDelta(4 / 7, $o['precision'], 1e-9);
        $this->assertSame(1.0, $o['false_positive_rate']);
    }

    public function testMissesAreSplitByWhetherTheModelReceivedTheText()
    {
        $m = ModerationMetrics::compute($this->items(), ['p1' => ['category' => 'vulgar']], ['p1' => true, 'p3' => true]);
        $byId = array_column($m['false_negatives'], 'seen', 'id');
        $this->assertSame(['p2' => false, 'p3' => true, 'p4' => false], $byId);
        $this->assertSame(2, $m['coverage']['missed_not_fully_received']);
        $this->assertSame(1, $m['coverage']['missed_fully_received_and_judged_clean']);
        $this->assertSame(2, $m['coverage']['items_fully_received']);
        $this->assertNull(ModerationMetrics::compute($this->items(), [])['coverage']);
    }

    public function testRepeatedRunsShowWhatIsMissedEveryTimeAndWhatOnlySometimes()
    {
        $run1 = ['p1' => [], 'p2' => [], 'p3' => [], 'n1' => []];
        $run2 = ['p1' => [], 'p3' => [], 'p4' => []];
        $a = ModerationMetrics::aggregate($this->items(), [$run1, $run2]);

        $this->assertEqualsWithDelta(0.75, $a['runs'][0]['recall'], 1e-9);
        $this->assertEqualsWithDelta(0.75, $a['runs'][1]['recall'], 1e-9);
        $this->assertSame([], $a['missed_every_run']);
        $this->assertEqualsWithDelta(0.75, $a['recall']['mean'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $a['recall_any_run'], 1e-9);     // p4 only in run 2, p2 only in run 1: together they cover everything
        $this->assertEqualsWithDelta(0.5, $a['recall_every_run'], 1e-9);
        $this->assertSame(['p2', 'p4'], $a['missed_at_least_once']);
        $this->assertSame(['n1'], $a['false_positive_at_least_once']);
        $this->assertSame([], $a['false_positive_every_run']);

        // a review no run ever found
        $b = ModerationMetrics::aggregate($this->items(), [['p1' => []], ['p1' => []]]);
        $this->assertSame(['p2', 'p3', 'p4'], $b['missed_every_run']);
    }

    public function testWilsonIntervalIsHonestAboutSmallSamples()
    {
        [$low, $high] = ModerationMetrics::wilson(96, 96);
        $this->assertGreaterThan(0.95, $low);          // even 96 of 96 does not prove 100%
        $this->assertSame(1.0, $high);
        [$low, $high] = ModerationMetrics::wilson(5, 10);
        $this->assertEqualsWithDelta(0.237, $low, 0.001);
        $this->assertEqualsWithDelta(0.763, $high, 0.001);
        $this->assertNull(ModerationMetrics::wilson(0, 0));
    }
}
