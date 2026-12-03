<?php

namespace App\Console\Commands;

use App\Promotions\Audience;
use App\Restaurant;
use App\User;
use Illuminate\Console\Command;

// Example customers of every segment (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §4.4), read only. Without
// arguments: the counts per segment in every place of the demo restaurateur. With a slug: counts, spending thresholds
// and example accounts of that place (only synthetic seeded accounts, password foodsy-demo: never a visitor's email).
// With --customer: the segments of that customer in every place of the demo restaurateur (or in the place of the slug).
// The tool to choose who to log in as during a demo and to check the segments after every update of the demo data.
class SegmentExamples extends Command
{
    protected $signature = 'foodsy:segment-examples {slug? : one restaurant}
        {--customer= : email of a customer: their segments}
        {--limit=3 : example accounts per segment}';

    protected $description = 'Customer segments of the demo places: counts, thresholds and example accounts';

    public function handle(): int
    {
        if ($slug = $this->argument('slug')) {
            $restaurants = Restaurant::where('slug', $slug)->get(['id', 'name', 'slug']);
            if ($restaurants->isEmpty()) {
                $this->error("No restaurant {$slug}.");

                return self::FAILURE;
            }
        } else {
            $owner = User::where('email', config('demo.accounts.restaurateur.email'))->first();
            $restaurants = $owner ? $owner->restaurants()->orderBy('name')->get(['id', 'name', 'slug']) : collect();
            if ($restaurants->isEmpty()) {
                $this->error('The demo restaurateur has no restaurants: pass a slug.');

                return self::FAILURE;
            }
        }

        if ($email = $this->option('customer')) {
            return $this->customer($email, $restaurants);
        }

        return $slug ? $this->examples($restaurants->first()) : $this->overview($restaurants);
    }

    /** counts per segment, one row per place, with the smallest count of every segment */
    private function overview($restaurants): int
    {
        $rows = [];
        $min = [];
        foreach ($restaurants as $restaurant) {
            $reach = Audience::reach($restaurant->id);
            $rows[] = [$restaurant->slug, ...array_values($reach)];
            foreach ($reach as $segment => $count) {
                $min[$segment] = min($min[$segment] ?? PHP_INT_MAX, $count);
            }
        }
        $rows[] = ['min', ...array_values($min)];
        $this->table(['place', ...Audience::SEGMENTS], $rows);
        $empty = array_keys(array_filter($min, fn ($n) => $n === 0));
        if ($empty !== []) {
            $this->warn('Empty in at least one place: '.implode(', ', $empty));
        }

        return self::SUCCESS;
    }

    /** one place: count, threshold and example demo accounts of every segment */
    private function examples(Restaurant $restaurant): int
    {
        $limit = max(0, (int) $this->option('limit'));
        // examples among the seeded accounts only, never a visitor's
        $members = Audience::members($restaurant->id, now(), [], $limit, true);
        $emails = User::whereIn('id', array_merge(...array_map(fn ($m) => $m['ids'], array_values($members))))->pluck('email', 'id');
        $this->info("{$restaurant->name} ({$restaurant->slug})");
        $rows = [];
        foreach ($members as $segment => $m) {
            $threshold = $m['cutoff'] === null ? '' : ($segment === 'top_spenders' ? '≥ ' : '≤ ').'€'.number_format($m['cutoff'] / 100, 2);
            $rows[] = [$segment, $m['count'], $threshold, implode("\n", array_map(fn ($id) => $emails[$id], $m['ids']))];
        }
        $this->table(['segment', 'customers', 'spent', 'examples'], $rows);
        $this->line('The example accounts log in with the seeding password (seeding.customer_password, foodsy-demo by default).');

        return self::SUCCESS;
    }

    /** the segments of one customer in every place */
    private function customer(string $email, $restaurants): int
    {
        $user = User::where('email', $email)->first();
        if ($user === null) {
            $this->error("No account {$email}.");

            return self::FAILURE;
        }
        if ($user->role !== User::CUSTOMER || $user->isBanned()) {
            $this->warn("{$email} is not an active customer: only the promotions for everybody apply.");

            return self::SUCCESS;
        }
        $rows = [];
        $covered = [];
        foreach ($restaurants as $restaurant) {
            $segments = Audience::customer($user, $restaurant->id)->segments;
            $covered = array_unique([...$covered, ...$segments]);
            $rows[] = [$restaurant->slug, implode(', ', $segments)];
        }
        $this->table(['place', 'segments of '.$email], $rows);
        $this->line('Covered: '.(implode(', ', array_values(array_intersect(Audience::SEGMENTS, $covered))) ?: 'none'));

        return self::SUCCESS;
    }
}
