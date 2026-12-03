<?php

namespace Tests\Feature\Api;

use App\Plate;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** "Saved": hearts of a customer account on restaurants and plates (.claude/plans/PIANO_PREFERITI.md). */
class SavedTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): User
    {
        return User::factory()->create();
    }

    private function demo(string $role): User
    {
        return User::where('email', config("demo.accounts.{$role}.email"))->firstOrFail();
    }

    public function testGuestsGetUnauthorized()
    {
        $rest = Restaurant::firstOrFail();

        $this->getJson('/api/me/saved')->assertUnauthorized();
        $this->putJson("/api/me/saved/restaurants/{$rest->id}")->assertUnauthorized();
    }

    public function testPartnersAndAdminsCannotSave()
    {
        $rest = Restaurant::firstOrFail();

        foreach (['restaurateur', 'admin'] as $role) {
            $this->actingAs($this->demo($role))->putJson("/api/me/saved/restaurants/{$rest->id}")->assertForbidden();
            $this->actingAs($this->demo($role))->getJson('/api/me/saved')->assertForbidden();
        }
    }

    public function testCustomerSavesAndForgetsRestaurantsIdempotently()
    {
        $user = $this->customer();
        $rest = Restaurant::firstOrFail();

        $this->actingAs($user)->putJson("/api/me/saved/restaurants/{$rest->id}")->assertOk()->assertJson(['saved' => true]);
        $this->actingAs($user)->putJson("/api/me/saved/restaurants/{$rest->id}")->assertOk();
        $this->assertSame(1, DB::table('saved_restaurants')->where('user_id', $user->id)->count());

        $this->actingAs($user)->getJson('/api/me/saved')
            ->assertOk()
            ->assertJsonPath('restaurants.0.id', $rest->id)
            ->assertJsonPath('restaurants.0.slug', $rest->slug)
            ->assertJsonStructure(['restaurants' => [['id', 'name', 'slug', 'city', 'img', 'average', 'count']], 'plates']);

        $this->actingAs($user)->deleteJson("/api/me/saved/restaurants/{$rest->id}")->assertOk()->assertJson(['saved' => false]);
        // twice is fine too
        $this->actingAs($user)->deleteJson("/api/me/saved/restaurants/{$rest->id}")->assertOk();
        $this->assertSame(0, DB::table('saved_restaurants')->where('user_id', $user->id)->count());
    }

    public function testCustomerSavesPlatesAndTheListSaysWhereToOrderThem()
    {
        $user = $this->customer();
        $plate = Plate::with('restaurant')->firstOrFail();

        $this->actingAs($user)->putJson("/api/me/saved/plates/{$plate->id}")->assertOk();
        $this->actingAs($user)->putJson("/api/me/saved/plates/{$plate->id}")->assertOk();
        $this->assertSame(1, DB::table('saved_plates')->where('user_id', $user->id)->count());

        $this->actingAs($user)->getJson('/api/me/saved')
            ->assertOk()
            ->assertJsonPath('plates.0.id', $plate->id)
            ->assertJsonPath('plates.0.orderable', $plate->isOrderable())
            ->assertJsonPath('plates.0.restaurant.slug', $plate->restaurant->slug)
            ->assertJsonStructure(['plates' => [['id', 'name', 'img', 'price', 'orderable', 'restaurant' => ['name', 'slug']]]]);
    }

    public function testNewestHeartComesFirst()
    {
        $user = $this->customer();
        [$first, $second] = Restaurant::orderBy('id')->take(2)->get();

        $this->actingAs($user)->putJson("/api/me/saved/restaurants/{$first->id}");
        $this->travel(1)->minutes();
        $this->actingAs($user)->putJson("/api/me/saved/restaurants/{$second->id}");

        $this->actingAs($user)->getJson('/api/me/saved')->assertJsonPath('restaurants.0.id', $second->id);
    }

    public function testMissingOrDeletedRecordsGiveNotFound()
    {
        $user = $this->customer();
        $plate = Plate::firstOrFail();
        $plate->delete();

        $this->actingAs($user)->putJson("/api/me/saved/plates/{$plate->id}")->assertNotFound();
        $this->actingAs($user)->putJson('/api/me/saved/restaurants/999999')->assertNotFound();
    }

    public function testDeletedPlateLeavesTheListButNotTheRow()
    {
        $user = $this->customer();
        $plate = Plate::firstOrFail();
        $this->actingAs($user)->putJson("/api/me/saved/plates/{$plate->id}")->assertOk();

        $plate->delete();

        $this->actingAs($user)->getJson('/api/me/saved')->assertJsonCount(0, 'plates');
        // the heart can still be removed
        $this->actingAs($user)->deleteJson("/api/me/saved/plates/{$plate->id}")->assertOk();
    }

    public function testRowsGoWithTheAccount()
    {
        $user = $this->customer();
        $this->actingAs($user)->putJson('/api/me/saved/restaurants/'.Restaurant::firstOrFail()->id);

        $user->delete();

        $this->assertSame(0, DB::table('saved_restaurants')->where('user_id', $user->id)->count());
    }

    public function testMeTellsWhetherTestUsersAreOffered()
    {
        config(['demo.enabled' => true]);
        $this->getJson('/api/me')->assertOk()->assertJson(['user' => null, 'demo_login' => true]);

        config(['demo.enabled' => false]);
        $this->getJson('/api/me')->assertJson(['demo_login' => false]);
    }
}
