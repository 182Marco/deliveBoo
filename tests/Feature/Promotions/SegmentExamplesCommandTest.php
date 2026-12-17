<?php

namespace Tests\Feature\Promotions;

use App\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

// foodsy:segment-examples reads the seeded demo data and never writes (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §4.4)
class SegmentExamplesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function testItNeedsARestaurantOrACustomer()
    {
        $this->artisan('foodsy:segment-examples')->assertFailed();
        $this->artisan('foodsy:segment-examples', ['slug' => 'does-not-exist'])->assertFailed();
        $this->artisan('foodsy:segment-examples', ['--customer' => 'nobody@example.test'])->assertFailed();
    }

    public function testItListsEverySegmentOfARestaurant()
    {
        Cache::flush();
        $slug = Restaurant::where('user_id', \App\User::where('email', config('demo.accounts.restaurateur.email'))->value('id'))->value('slug');

        $this->artisan('foodsy:segment-examples', ['slug' => $slug])
            ->expectsOutputToContain('regular')->expectsOutputToContain('lapsed')->expectsOutputToContain('top_spenders')
            ->assertSuccessful();
    }

    public function testItShowsTheSegmentsOfTheDemoCustomerAtTheRestaurantsOfTheDemoOwner()
    {
        Cache::flush();

        $this->artisan('foodsy:segment-examples', ['--customer' => config('demo.accounts.customer.email')])
            ->expectsOutputToContain('segments of the customer')->assertSuccessful();
    }
}
