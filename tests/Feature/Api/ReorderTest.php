<?php

namespace Tests\Feature\Api;

use App\Cart;
use App\Order;
use App\Plate;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

/** POST /api/cart/reorder/{order}: one-click reorder of a past order (.claude/plans/PIANO_RIORDINO.md). */
class ReorderTest extends TestCase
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

    /** two orderable plates of Mc Donald's */
    private function plates()
    {
        return Plate::orderable()->where('restaurant_id', $this->ownedRestaurant()->id)->orderBy('id')->take(2)->get();
    }

    /** a paid order of $user with [plate, quantity, unit price paid] lines */
    private function orderOf(User $user, array $lines): Order
    {
        $order = new Order(['price' => 10, 'restaurant_id' => $lines[0][0]->restaurant_id, 'customer_name' => 'Mario',
            'customer_lastName' => 'Rossi', 'customer_email' => $user->email, 'customer_phone' => '0791234567',
            'customer_address' => 'Bahnhofstrasse 1, 8001 Zürich']);
        $order->forceFill(['user_id' => $user->id, 'status' => Order::PAID])->save();
        foreach ($lines as [$plate, $quantity, $price]) {
            $order->plates()->attach($plate->id, ['quantity' => $quantity, 'unit_price' => $price ?? $plate->price]);
        }

        return $order;
    }

    private function reorder(User $user, Order $order, array $body = []): TestResponse
    {
        return $this->actingAs($user)->withCredentials()->withHeader('Referer', config('app.url') . '/')
            ->postJson("/api/cart/reorder/{$order->id}", $body);
    }

    private function cartOf(User $user): array
    {
        return Cart::where('user_id', $user->id)->first()?->items()->pluck('quantity', 'plate_id')->all() ?? [];
    }

    public function testGuestsGet401()
    {
        $order = $this->orderOf($this->mario(), [[$this->plates()[0], 1, null]]);

        $this->withCredentials()->withHeader('Referer', config('app.url') . '/')
            ->postJson("/api/cart/reorder/{$order->id}")->assertUnauthorized();
    }

    public function testSwitchedOffAnswers404()
    {
        config(['cart.server' => false]);
        $order = $this->orderOf($this->mario(), [[$this->plates()[0], 1, null]]);

        $this->reorder($this->mario(), $order)->assertNotFound();
    }

    public function testSomeoneElsesOrderIs404()
    {
        $other = User::where('role', User::CUSTOMER)->where('id', '!=', $this->mario()->id)->firstOrFail();
        $order = $this->orderOf($other, [[$this->plates()[0], 1, null]]);

        $this->reorder($this->mario(), $order)->assertNotFound();
        $this->assertSame([], $this->cartOf($this->mario()));
    }

    public function testAnEmptyBagGetsTheDishesOfTheOrder()
    {
        [$a, $b] = $this->plates();
        $order = $this->orderOf($this->mario(), [[$a, 2, null], [$b, 1, null]]);

        $response = $this->reorder($this->mario(), $order)->assertOk();

        $response->assertJsonPath('cart.count', 3)->assertJsonPath('cart.restaurant.slug', $this->ownedRestaurant()->slug)
            ->assertJsonPath('notices', []);
        $this->assertEquals([$a->id => 2, $b->id => 1], $this->cartOf($this->mario()));
    }

    public function testDishesNoLongerOrderableAreSkippedWithANotice()
    {
        [$a, $b] = $this->plates();
        $order = $this->orderOf($this->mario(), [[$a, 1, null], [$b, 1, null]]);
        $b->update(['availability' => Plate::UNAVAILABLE]);

        $this->reorder($this->mario(), $order)->assertOk()
            ->assertJsonPath('notices.0.code', 'removed')
            ->assertJsonPath('notices.0.params.plates', $b->name);
        $this->assertEquals([$a->id => 1], $this->cartOf($this->mario()));
    }

    public function testAChangedPriceGivesANotice()
    {
        $plate = $this->plates()[0];
        $order = $this->orderOf($this->mario(), [[$plate, 1, $plate->price + 1]]);

        $this->reorder($this->mario(), $order)->assertOk()->assertJsonPath('notices.0.code', 'pricesChanged');
    }

    public function testAFullBagNeedsTheReplace()
    {
        [$a, $b] = $this->plates();
        $order = $this->orderOf($this->mario(), [[$a, 1, null]]);
        $this->reorder($this->mario(), $this->orderOf($this->mario(), [[$b, 3, null]]))->assertOk();

        $this->reorder($this->mario(), $order)->assertStatus(409)
            ->assertJsonPath('code', 'cart_not_empty')->assertJsonPath('cart.count', 3);
        $this->assertEquals([$b->id => 3], $this->cartOf($this->mario()));

        $this->reorder($this->mario(), $order, ['replace' => true])->assertOk()->assertJsonPath('cart.count', 1);
        $this->assertEquals([$a->id => 1], $this->cartOf($this->mario()));
    }

    public function testNothingOrderableLeavesTheBagAsItWas()
    {
        [$a, $b] = $this->plates();
        $this->reorder($this->mario(), $this->orderOf($this->mario(), [[$b, 2, null]]))->assertOk();
        $order = $this->orderOf($this->mario(), [[$a, 1, null]]);
        $a->delete();

        $this->reorder($this->mario(), $order, ['replace' => true])->assertStatus(422)->assertJsonPath('code', 'nothing_left');
        $this->assertEquals([$b->id => 2], $this->cartOf($this->mario()));
    }

    public function testABannedRestaurateurTakesNoOrders()
    {
        $order = $this->orderOf($this->mario(), [[$this->plates()[0], 1, null]]);
        $owner = $this->owner();
        $owner->banned_at = now();
        $owner->save();

        $this->reorder($this->mario(), $order)->assertStatus(422)->assertJsonPath('code', 'not_accepting');
        $this->assertSame([], $this->cartOf($this->mario()));
    }

    public function testQuantitiesAreClampedToTheLimits()
    {
        config(['cart.max_quantity' => 5, 'cart.max_portions' => 7]);
        [$a, $b] = $this->plates();
        $order = $this->orderOf($this->mario(), [[$a, 9, null], [$b, 9, null]]);

        $this->reorder($this->mario(), $order)->assertOk()->assertJsonPath('cart.count', 7);
        $this->assertEquals([$a->id => 5, $b->id => 2], $this->cartOf($this->mario()));
    }
}
