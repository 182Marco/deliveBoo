<?php

namespace App\Console\Commands;

use App\Promotions\Audience;
use App\Restaurant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Read only (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §4.4): the customer segments of a restaurant as they are in the
// database today. With a restaurant slug: how many customers are in each segment and, for the accounts of the demo
// system only (never a real customer), a few emails to log in with. With --customer=email: the segments of that customer
// at every restaurant of the demo owner. The tool to pick who to use in the demo and to check the segments after
// every update of the demo data.
class SegmentExamples extends Command
{
    protected $signature = 'foodsy:segment-examples {slug? : slug of the restaurant} {--customer= : email of a customer} {--limit=3 : examples per segment}';

    protected $description = 'Customer segments of a restaurant, with example demo accounts (read only)';

    public function handle(Audience $audience): int
    {
        $slug = $this->argument('slug');
        $email = $this->option('customer');
        if ($slug === null && $email === null) {
            $this->error('Give a restaurant slug or --customer=email.');

            return self::FAILURE;
        }
        if ($email !== null) {
            return $this->customer($audience, (string) $email);
        }
        $restaurant = Restaurant::where('slug', $slug)->first();
        if (! $restaurant) {
            $this->error("No restaurant with slug \"{$slug}\".");

            return self::FAILURE;
        }
        $limit = max(1, (int) $this->option('limit'));
        $this->line("{$restaurant->name} ({$restaurant->slug})");
        $rows = [];
        foreach ($audience->counts($restaurant->id) as $segment => $count) {
            $rows[] = [$segment, $count ?? 'everyone without an order', implode(', ', $audience->examples($restaurant->id, $segment, $limit)) ?: '-'];
        }
        $this->table(['segment', 'customers', 'demo examples'], $rows);

        return self::SUCCESS;
    }

    private function customer(Audience $audience, string $email): int
    {
        $user = DB::table('users')->whereRaw('lower(email) = ?', [strtolower($email)])->first(['id', 'role']);
        if (! $user || $user->role !== 'customer') {
            $this->error("No customer with the email \"{$email}\".");

            return self::FAILURE;
        }
        $owner = DB::table('users')->where('email', config('demo.accounts.restaurateur.email'))->value('id');
        $restaurants = Restaurant::where('user_id', $owner)->orderBy('name')->get(['id', 'name']);
        $rows = $restaurants->map(fn ($r) => [$r->name, implode(', ', $audience->segmentsOf($user->id, $r->id)) ?: '-'])->all();
        $this->table(['restaurant of the demo owner', 'segments of the customer'], $rows);

        return self::SUCCESS;
    }
}
