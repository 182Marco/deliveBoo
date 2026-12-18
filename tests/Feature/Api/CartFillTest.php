<?php

namespace Tests\Feature\Api;

use App\Cart;
use App\Plate;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

/** POST /api/cart/fill: "Go to the bag" of an assistant proposal. The proposal comes from the browser, so everything is checked again. */
class CartFillTest extends TestCase
{
    use RefreshDatabase;
    use SeededFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cart.server' => true]);
    }

    private function mario(): User
    {
        return User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
    }

    private function restaurant(): Restaurant
    {
        return $this->ownedRestaurant();
    }

    /** @return \Illuminate\Support\Collection<int, Plate> */
    private function plates(Restaurant $restaurant, int $n = 2)
    {
        return Plate::orderable()->where('restaurant_id', $restaurant->id)->orderBy('id')->take($n)->get();
    }

    private function fill(?User $user, array $body): TestResponse
    {
        $request = $user ? $this->actingAs($user) : $this;

        return $request->withCredentials()->withHeader('Referer', config('app.url').'/')->postJson('/api/cart/fill', $body);
    }

    private function lines($plates, int $quantity = 1): array
    {
        return $plates->map(fn ($p) => ['plate_id' => $p->id, 'quantity' => $quantity])->all();
    }

    public function test_an_empty_bag_is_filled(): void
    {
        $r = $this->restaurant();
        $plates = $this->plates($r);
        $response = $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => $this->lines($plates, 2)])->assertOk();
        $this->assertSame($r->id, $response->json('cart.restaurant.id'));
        $this->assertSame($plates->pluck('id')->sort()->values()->all(), array_values(collect($response->json('cart.items'))->pluck('plate.id')->sort()->all()));
        $this->assertSame([2, 2], Cart::where('user_id', $this->mario()->id)->first()->items()->pluck('quantity')->all());
    }

    public function test_a_guest_has_a_bag_too(): void
    {
        $r = $this->restaurant();
        $this->fill(null, ['restaurant_id' => $r->id, 'lines' => $this->lines($this->plates($r, 1))])->assertOk()->assertJsonPath('cart.count', 1);
    }

    public function test_a_bag_with_dishes_asks_before_it_is_replaced(): void
    {
        $r = $this->restaurant();
        [$a, $b] = $this->plates($r)->all();
        $user = $this->mario();
        $this->fill($user, ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $a->id, 'quantity' => 3]]])->assertOk();

        $this->fill($user, ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $b->id, 'quantity' => 1]]])
            ->assertStatus(409)->assertJsonPath('code', 'cart_not_empty')->assertJsonPath('cart.count', 3);
        $this->fill($user, ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $b->id, 'quantity' => 1]], 'replace' => true])
            ->assertOk()->assertJsonPath('cart.count', 1);
    }

    public function test_dishes_of_another_restaurant_never_get_in(): void
    {
        $r = $this->restaurant();
        $other = Plate::orderable()->where('restaurant_id', '<>', $r->id)->orderBy('id')->firstOrFail();
        $mine = $this->plates($r, 1)->first();
        $response = $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $mine->id, 'quantity' => 1], ['plate_id' => $other->id, 'quantity' => 5]]])->assertOk();
        $this->assertSame(1, $response->json('cart.count'));
        $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $other->id, 'quantity' => 1]], 'replace' => true])
            ->assertStatus(422)->assertJsonPath('code', 'nothing_left');
        // the failed attempt changed nothing
        $this->assertSame(1, Cart::where('user_id', $this->mario()->id)->first()->items()->count());
    }

    public function test_a_dish_that_cannot_be_ordered_is_skipped_with_a_notice(): void
    {
        $r = $this->restaurant();
        [$a, $b] = $this->plates($r)->all();
        $b->forceFill(['availability' => 'sold_out'])->save();
        $response = $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => $this->lines(collect([$a, $b]))])->assertOk();
        $this->assertSame(1, $response->json('cart.count'));
        $this->assertSame('removed', $response->json('notices.0.code'));
    }

    public function test_the_limits_and_the_shape_are_enforced(): void
    {
        $r = $this->restaurant();
        $p = $this->plates($r, 1)->first();
        $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $p->id, 'quantity' => 21]]])->assertStatus(422);
        $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $p->id, 'quantity' => 0]]])->assertStatus(422);
        $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => []])->assertStatus(422);
        $this->fill($this->mario(), ['lines' => [['plate_id' => $p->id, 'quantity' => 1]]])->assertStatus(422);
        // the same dish twice is one line, capped at the limit
        $response = $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $p->id, 'quantity' => 15], ['plate_id' => $p->id, 'quantity' => 15]]])->assertOk();
        $this->assertSame(20, $response->json('cart.count'));
    }

    public function test_a_restaurant_that_does_not_exist_or_stops_orders_is_refused(): void
    {
        $r = $this->restaurant();
        $p = $this->plates($r, 1)->first();
        $this->fill($this->mario(), ['restaurant_id' => 99999999, 'lines' => [['plate_id' => $p->id, 'quantity' => 1]]])->assertStatus(422);
        $r->forceFill(['accepting_orders' => false])->save();
        $this->fill($this->mario(), ['restaurant_id' => $r->id, 'lines' => [['plate_id' => $p->id, 'quantity' => 1]]])->assertStatus(422)->assertJsonPath('code', 'not_accepting');
    }
}
