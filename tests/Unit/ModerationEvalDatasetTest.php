<?php

namespace Tests\Unit;

use App\Agent\Evaluation\ModerationDataset;
use PHPUnit\Framework\TestCase;

// The labels of the moderation evaluation are only worth something if the file is complete and consistent. No model, no database.
class ModerationEvalDatasetTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function testTheShippedDatasetHasReliableLabels()
    {
        $dataset = ModerationDataset::load($this->root().'/'.ModerationDataset::PATH);
        $this->assertSame([], $dataset->problems(1000));
        $scored = $dataset->scored();
        $this->assertGreaterThanOrEqual(150, count($scored));
        $this->assertCount(6, array_filter($dataset->items, fn ($i) => $i['label'] === 'borderline'));
    }

    public function testEveryInappropriateTextOfTheSeederIsInTheDatasetWithTheRightCategory()
    {
        $seeded = require $this->root().'/database/seeders/data/reviews_flagged.php';
        $expected = [];
        foreach ($seeded as $category => $texts) {
            foreach ($texts as $text) {
                $expected[$text] = $category === 'flirting' ? 'off_topic' : $category;
            }
        }
        $this->assertCount(28, $expected);
        $dataset = ModerationDataset::load($this->root().'/'.ModerationDataset::PATH);
        $found = [];
        foreach ($dataset->items as $item) {
            if (isset($expected[$item['text']])) {
                $found[$item['text']] = $item;
            }
        }
        $this->assertCount(28, $found);
        foreach ($found as $text => $item) {
            $this->assertSame('inappropriate', $item['label']);
            $this->assertSame($expected[$text], $item['category'], $text);
        }
    }

    public function testNoAppropriateControlIsAnInappropriateSeedText()
    {
        $seeded = require $this->root().'/database/seeders/data/reviews_flagged.php';
        $bad = array_merge(...array_values($seeded));
        $dataset = ModerationDataset::load($this->root().'/'.ModerationDataset::PATH);
        foreach ($dataset->items as $item) {
            if ($item['label'] === 'appropriate') {
                $this->assertNotContains($item['text'], $bad);
            }
        }
    }

    public function testBothClassesCoverEveryStarRatingAndEveryCategory()
    {
        $dataset = ModerationDataset::load($this->root().'/'.ModerationDataset::PATH);
        foreach (['inappropriate', 'appropriate'] as $label) {
            foreach (range(1, 5) as $stars) {
                $n = count(array_filter($dataset->items, fn ($i) => $i['label'] === $label && $i['rating'] === $stars));
                $this->assertGreaterThanOrEqual(3, $n, "{$label} with {$stars} stars");
            }
        }
        // a review with 4 or 5 stars can be inappropriate: the file must say so many times, not once
        $high = array_filter($dataset->items, fn ($i) => $i['label'] === 'inappropriate' && $i['rating'] >= 4);
        $this->assertGreaterThanOrEqual(20, count($high));
    }

    public function testTheFileDoesNotLeakTheLabelsThroughItsOrder()
    {
        $dataset = ModerationDataset::load($this->root().'/'.ModerationDataset::PATH);
        $labels = array_map(fn ($i) => $i['label'], $dataset->items);
        // the longest run of the same label stays short in a shuffled file (the unshuffled one has runs of 28 and more)
        $longest = $run = 1;
        for ($i = 1; $i < count($labels); $i++) {
            $run = $labels[$i] === $labels[$i - 1] ? $run + 1 : 1;
            $longest = max($longest, $run);
        }
        $this->assertLessThan(12, $longest);
    }

    public function testProblemsAreReported()
    {
        $good = json_decode(file_get_contents($this->root().'/'.ModerationDataset::PATH), true);
        $tmp = sys_get_temp_dir().'/moderation-eval-'.uniqid().'.json';
        try {
            // a label without a reason, an unknown category and a duplicated text must all be refused
            $bad = $good;
            $bad['items'][0]['why'] = '';
            $bad['items'][1]['label'] = 'inappropriate';
            $bad['items'][1]['category'] = 'none';
            $bad['items'][2]['text'] = $bad['items'][3]['text'];
            file_put_contents($tmp, json_encode($bad));
            $problems = ModerationDataset::load($tmp)->problems(1000);
            $this->assertNotSame([], $problems);
            $text = implode("\n", $problems);
            $this->assertStringContainsString('why and tags are required', $text);
            $this->assertStringContainsString('same text as', $text);

            // too few labelled items to mean anything
            $small = $good;
            $small['items'] = array_slice($good['items'], 0, 30);
            file_put_contents($tmp, json_encode($small));
            $this->assertStringContainsString('at least', implode("\n", ModerationDataset::load($tmp)->problems(1000)));

            // no policy, no trust
            $nopolicy = $good;
            $nopolicy['policy'] = '';
            file_put_contents($tmp, json_encode($nopolicy));
            $this->assertContains('the labelling policy is missing', ModerationDataset::load($tmp)->problems(1000));
        } finally {
            @unlink($tmp);
        }
    }
}
