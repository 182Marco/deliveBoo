<?php

namespace Tests\Feature\Api;

use App\Cart;
use App\Carts\CartService;
use App\Ingredient;
use App\Order;
use App\Payments\FakeGateway;
use App\Plate;
use App\PlateExtra;
use App\Plates\InvalidPlateOptions;
use App\Plates\PlateOptions;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

/** Dish customisation (.claude/plans/PIANO_PERSONALIZZAZIONE.md): free removals, paid extras, lines of the bag and of the order. */
class CustomisationTest extends TestCase
{
    use RefreshDatabase;
    use SeededFixtures;

    private const COOKIE = 'foodsy_cart';

    private const TOKEN = 'guest-token-0123456789-0123456789-012345';

    private Plate $plate;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cart.server' => true]);
        Mail::fake();

        // a burger with two main ingredients (stay) and two that can be left out, and two extras
        $this->plate = Plate::orderable()->where('restaurant_id', $this->ownedRestaurant()->id)->orderBy('id')->firstOrFail();
        $this->plate->syncIngredients(['bun', 'beef patty', 'onion', 'pickles'], 2);
        $this->plate->syncRemovable($this->ingredientIds(['onion', 'pickles']));
        $this->plate->syncExtras([
            ['name' => 'cheddar', 'price' => 1.5, 'max_quantity' => 2],
            ['name' => 'bacon', 'price' => 2, 'max_quantity' => 3],
        ]);
        $this->plate->refresh();
    }

    private function ingredientIds(array $names): array
    {
        return Ingredient::whereIn('name', $names)->pluck('id')->all();
    }

    private function extra(string $name): PlateExtra
    {
        return $this->plate->extras()->whereHas('ingredient', fn ($q) => $q->where('name', $name))->firstOrFail();
    }

    /** without the onion, two cheddar */
    private function customised(): array
    {
        return ['remove' => $this->ingredientIds(['onion']), 'add' => [$this->extra('cheddar')->id => 2]];
    }

    private function site(): self
    {
        return $this->withCredentials()->withHeader('Referer', config('app.url') . '/')->withCookie(self::COOKIE, self::TOKEN);
    }

    private function putLine(int $quantity, ?array $options = null): TestResponse
    {
        return $this->site()->putJson("/api/cart/items/{$this->plate->id}", array_filter(['quantity' => $quantity, 'options' => $options], fn ($v) => $v !== null));
    }

    private function guestCart(): Cart
    {
        return Cart::where('guest_token', CartService::hashToken(self::TOKEN))->firstOrFail();
    }

    private function orderPayload(array $lines): array
    {
        return [
            'restaurant_id' => $this->plate->restaurant_id,
            'customer_name' => 'Mario', 'customer_lastName' => 'Rossi', 'customer_email' => 'mario.rossi@example.com',
            'customer_phone' => '3331234567', 'customer_address' => 'via Roma 1',
            'lines' => $lines,
            'payment_nonce' => FakeGateway::VALID_NONCE,
        ];
    }

    public function testTheKeyIsTheSameTextAsTheSite()
    {
        $cases = json_decode(file_get_contents(base_path('tests/fixtures/plate-options.json')), true);

        foreach ($cases as $case) {
            $this->assertSame($case['key'], PlateOptions::keyOfRaw($case['options']), json_encode($case['options']));
        }
    }

    public function testExtrasRaiseThePriceAndRemovalsAreFree()
    {
        $base = $this->plate->price;

        $this->assertSame(round($base, 2), PlateOptions::for($this->plate, ['remove' => $this->ingredientIds(['onion', 'pickles'])])->unitPrice());
        $this->assertSame(round($base + 3, 2), PlateOptions::for($this->plate, $this->customised())->unitPrice());
        $this->assertSame(round($base + 3 + 6, 2), PlateOptions::for($this->plate, ['add' => [$this->extra('cheddar')->id => 2, $this->extra('bacon')->id => 3]])->unitPrice());
    }

    public function testOptionsTheDishDoesNotOfferAreRefused()
    {
        $refused = [
            'a main ingredient' => ['remove' => $this->ingredientIds(['beef patty'])],
            'an ingredient of another dish' => ['remove' => [Ingredient::where('name', 'like', 'mozzarella%')->value('id') ?? 999999]],
            'an extra of another dish' => ['add' => [999999 => 1]],
            'more portions than allowed' => ['add' => [$this->extra('cheddar')->id => 3]],
        ];
        foreach ($refused as $case => $options) {
            try {
                PlateOptions::for($this->plate, $options);
                $this->fail("accepted: {$case}");
            } catch (InvalidPlateOptions) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheMenuSaysWhatCanBeLeftOutAndAdded()
    {
        $menu = PlateOptions::menu($this->plate->fresh());

        $this->assertTrue($menu['customizable']);
        $this->assertSame(['Onion', 'Pickles'], array_column($menu['removable'], 'name'));
        $this->assertSame([['Cheddar', 1.5, 2], ['Bacon', 2.0, 3]], array_map(fn ($e) => [$e['name'], $e['price'], $e['max']], $menu['extras']));
        // the allergens derived from the extra are shown before adding it
        $this->assertContains('Milk', $menu['extras'][0]['allergens']);

        $page = $this->getJson("/api/restaurantsMenu/{$this->ownedRestaurant()->slug}")->assertOk()->json('menu.data');
        foreach ($page as $plate) {
            $this->assertArrayHasKey('customizable', $plate);
            $this->assertArrayHasKey('removable', $plate);
            $this->assertArrayHasKey('extras', $plate);
            $this->assertArrayNotHasKey('ingredientList', $plate);
        }
    }

    public function testTheSamePlateWithOtherOptionsIsAnotherLine()
    {
        $this->putLine(1)->assertOk();
        $response = $this->putLine(2, $this->customised())->assertOk();

        $items = $response->json('cart.items');
        $this->assertCount(2, $items);
        $key = PlateOptions::keyOfRaw($this->customised());
        $this->assertSame(["{$this->plate->id}:", "{$this->plate->id}:{$key}"], array_column($items, 'line'));
        $this->assertEqualsWithDelta($this->plate->price + 3, $items[1]['unit_price'], 0.001);
        $this->assertSame(['Onion'], array_column($items[1]['details']['removed'], 'name'));
        $this->assertSame([['Cheddar', 2]], array_map(fn ($e) => [$e['name'], $e['quantity']], $items[1]['details']['added']));
        $this->assertEqualsWithDelta($this->plate->price + 2 * ($this->plate->price + 3), $response->json('cart.total'), 0.001);
        $this->assertSame(3, $response->json('cart.count'));

        // the same options again: the same line (absolute quantity)
        $this->putLine(1, $this->customised())->assertOk()->assertJsonCount(2, 'cart.items')->assertJsonPath('cart.items.1.quantity', 1);
    }

    public function testTheVersionsOfADishStayTogetherInTheBag()
    {
        $other = Plate::orderable()->where('restaurant_id', $this->plate->restaurant_id)->whereKeyNot($this->plate->id)->orderBy('id')->firstOrFail();
        $bacon = $this->extra('bacon')->id;
        $this->putLine(1, $this->customised())->assertOk();
        $this->site()->putJson("/api/cart/items/{$other->id}", ['quantity' => 1])->assertOk();
        $this->putLine(1)->assertOk();
        $response = $this->putLine(1, ['add' => [$bacon => 1]])->assertOk();

        $this->assertSame([
            "{$this->plate->id}:",
            "{$this->plate->id}:" . PlateOptions::keyOfRaw($this->customised()),
            "{$this->plate->id}:a{$bacon}x1",
            "{$other->id}:",
        ], array_column($response->json('cart.items'), 'line'));
    }

    public function testOptionsNotOfferedAre422AndTheCartStaysAsItWas()
    {
        $this->putLine(1)->assertOk();

        $this->putLine(1, ['remove' => $this->ingredientIds(['beef patty'])])
            ->assertStatus(422)->assertJsonPath('code', 'bad_options')->assertJsonCount(1, 'cart.items');
        $this->putLine(1, ['add' => [$this->extra('bacon')->id => 4]])->assertStatus(422);
    }

    public function testALineIsRemovedByItsOptionsKey()
    {
        $this->putLine(1)->assertOk();
        $this->putLine(1, $this->customised())->assertOk();
        $key = PlateOptions::keyOfRaw($this->customised());

        $this->site()->deleteJson("/api/cart/items/{$this->plate->id}?options=" . urlencode($key))
            ->assertOk()->assertJsonCount(1, 'cart.items')->assertJsonPath('cart.items.0.line', "{$this->plate->id}:");
        // quantity 0 with options removes the same way
        $this->putLine(1, $this->customised())->assertOk();
        $this->putLine(0, $this->customised())->assertOk()->assertJsonCount(1, 'cart.items');
    }

    public function testEditingALineChangesItsOptionsAndMergesWithAnEqualOne()
    {
        $this->putLine(2)->assertOk();
        $this->putLine(1, $this->customised())->assertOk();
        $key = PlateOptions::keyOfRaw($this->customised());

        // the plain line becomes the customised one: 2 + 1 portions on one line
        $this->site()->putJson("/api/cart/items/{$this->plate->id}/replace", ['from' => '', 'options' => $this->customised(), 'quantity' => 2])
            ->assertOk()->assertJsonCount(1, 'cart.items')
            ->assertJsonPath('cart.items.0.line', "{$this->plate->id}:{$key}")->assertJsonPath('cart.items.0.quantity', 3);

        // and back to the plate as on the menu
        $this->site()->putJson("/api/cart/items/{$this->plate->id}/replace", ['from' => $key, 'options' => null, 'quantity' => 1])
            ->assertOk()->assertJsonPath('cart.items.0.line', "{$this->plate->id}:")->assertJsonPath('cart.items.0.quantity', 1);
    }

    public function testAtMostThreeVersionsOfADishInTheBag()
    {
        $bacon = $this->extra('bacon')->id;
        $this->putLine(1)->assertOk();
        $this->putLine(1, $this->customised())->assertOk();
        $this->putLine(1, ['add' => [$bacon => 1]])->assertOk();
        $this->putLine(1, ['add' => [$bacon => 2]])->assertOk()->assertJsonCount(4, 'cart.items');

        // a fourth different version is refused and the bag stays as it was
        $this->putLine(1, ['add' => [$bacon => 3]])
            ->assertStatus(422)->assertJsonPath('code', 'too_many_variants')->assertJsonCount(4, 'cart.items');
        // more portions of an existing version and of the plain dish are always fine
        $this->putLine(3, ['add' => [$bacon => 1]])->assertOk();
        $this->putLine(2)->assertOk();
    }

    public function testEditingAVersionDoesNotCountItTwice()
    {
        $bacon = $this->extra('bacon')->id;
        $this->putLine(1, $this->customised())->assertOk();
        $this->putLine(1, ['add' => [$bacon => 1]])->assertOk();
        $this->putLine(1, ['add' => [$bacon => 2]])->assertOk();
        $fromKey = PlateOptions::keyOfRaw($this->customised());

        // the edited version moves: still three versions
        $this->site()->putJson("/api/cart/items/{$this->plate->id}/replace", ['from' => $fromKey, 'options' => ['add' => [$bacon => 3]], 'quantity' => 1])
            ->assertOk()->assertJsonCount(3, 'cart.items');
        // the plain dish becoming a fourth version is refused
        $this->putLine(1)->assertOk();
        $this->site()->putJson("/api/cart/items/{$this->plate->id}/replace", ['from' => '', 'options' => $this->customised(), 'quantity' => 1])
            ->assertStatus(422)->assertJsonPath('code', 'too_many_variants');
        // becoming one of the existing versions merges into it
        $this->site()->putJson("/api/cart/items/{$this->plate->id}/replace", ['from' => '', 'options' => ['add' => [$bacon => 1]], 'quantity' => 1])
            ->assertOk()->assertJsonCount(3, 'cart.items');
    }

    public function testALineWhoseExtraIsGoneIsNotOrderable()
    {
        $this->putLine(1, $this->customised())->assertOk();
        $this->plate->syncExtras([['name' => 'bacon', 'price' => 2, 'max_quantity' => 3]]);

        $item = $this->site()->getJson('/api/cart')->assertOk()->json('cart.items.0');
        $this->assertFalse($item['plate']['orderable']);
        // priced with what is left: the removal only
        $this->assertEqualsWithDelta($this->plate->price, $item['unit_price'], 0.001);
    }

    public function testTheOrderChargesTheExtrasFromTheDatabase()
    {
        $base = $this->plate->price;
        $payload = $this->orderPayload([
            ['plate_id' => $this->plate->id, 'quantity' => 2, 'options' => $this->customised()],
            ['plate_id' => $this->plate->id, 'quantity' => 1, 'options' => ['remove' => $this->ingredientIds(['onion', 'pickles'])]],
            ['plate_id' => $this->plate->id, 'quantity' => 1],
        ]);
        $payload['price'] = 0.01;

        $this->postJson('/api/orders', $payload)->assertOk()->assertJsonPath('status', 'paid')->assertJsonMissingPath('errors');

        $order = Order::latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(2 * ($base + 3) + $base + $base, $order->price, 0.001);
        $lines = $order->plates()->get()->keyBy(fn ($p) => $p->pivot->options_key);
        $this->assertCount(3, $lines);
        $custom = $lines[PlateOptions::keyOfRaw($this->customised())];
        $this->assertSame(2, (int) $custom->pivot->quantity);
        $this->assertEqualsWithDelta($base + 3, $custom->pivot->unit_price, 0.001);
        $snapshot = PlateOptions::ofPivot($custom->pivot);
        $this->assertSame('Onion', $snapshot['removed'][0]['name']);
        $this->assertEquals(['id' => $this->extra('cheddar')->id, 'name' => 'Cheddar', 'quantity' => 2, 'unit_price' => 1.5], $snapshot['added'][0]);
        $this->assertNull(PlateOptions::ofPivot($lines['']->pivot));
        $this->assertEqualsWithDelta($order->price, $order->plates->sum(fn ($p) => $p->pivot->quantity * $p->pivot->unit_price), 0.001);
    }

    public function testTheOrderRefusesOptionsNotOfferedWith200()
    {
        $before = Order::count();

        $this->postJson('/api/orders', $this->orderPayload([
            ['plate_id' => $this->plate->id, 'quantity' => 1, 'options' => ['remove' => $this->ingredientIds(['bun'])]],
        ]))->assertOk()->assertJsonStructure(['errors' => ['plates']]);
        $this->assertSame($before, Order::count());
    }

    public function testReorderKeepsTheOptionsAndSaysWhenOneIsGone()
    {
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $this->actingAs($mario)->postJson('/api/orders', $this->orderPayload([
            ['plate_id' => $this->plate->id, 'quantity' => 1, 'options' => ['add' => [$this->extra('cheddar')->id => 1, $this->extra('bacon')->id => 1]]],
        ]))->assertOk()->assertJsonPath('status', 'paid');
        $order = Order::where('user_id', $mario->id)->latest('id')->firstOrFail();
        // the restaurant takes the bacon off the extras
        $this->plate->syncExtras([['name' => 'cheddar', 'price' => 1.5, 'max_quantity' => 2]]);

        $response = $this->actingAs($mario)->withCredentials()->withHeader('Referer', config('app.url') . '/')
            ->postJson("/api/cart/reorder/{$order->id}", ['replace' => true])->assertOk();

        $this->assertContains('optionsChanged', array_column($response->json('notices'), 'code'));
        $this->assertContains('pricesChanged', array_column($response->json('notices'), 'code'));
        $item = $response->json('cart.items.0');
        $this->assertSame([['Cheddar', 1]], array_map(fn ($e) => [$e['name'], $e['quantity']], $item['details']['added']));
        $this->assertTrue($item['plate']['orderable']);
    }

    public function testReorderKeepsAtMostThreeVersions()
    {
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $order = new Order(['price' => 30, 'restaurant_id' => $this->plate->restaurant_id, 'customer_name' => 'Mario',
            'customer_lastName' => 'Rossi', 'customer_email' => $mario->email, 'customer_phone' => '0791234567',
            'customer_address' => 'Bahnhofstrasse 1, 8001 Zürich']);
        $order->forceFill(['user_id' => $mario->id, 'status' => Order::PAID])->save();
        $bacon = $this->extra('bacon')->id;
        $cheddar = $this->extra('cheddar')->id;
        foreach ([[], ['add' => [$bacon => 1]], ['add' => [$bacon => 2]], ['add' => [$bacon => 3]], ['add' => [$cheddar => 1]]] as $raw) {
            $options = PlateOptions::for($this->plate, $raw);
            $order->plates()->attach($this->plate->id, ['quantity' => 1, 'unit_price' => $options->unitPrice(),
                'options' => ($d = $options->describe()) ? json_encode($d) : null, 'options_key' => $options->key()]);
        }

        $response = $this->actingAs($mario)->withCredentials()->withHeader('Referer', config('app.url') . '/')
            ->postJson("/api/cart/reorder/{$order->id}", ['replace' => true])->assertOk();

        $this->assertSame(
            ["{$this->plate->id}:", "{$this->plate->id}:a{$bacon}x1", "{$this->plate->id}:a{$bacon}x2", "{$this->plate->id}:a{$bacon}x3"],
            array_column($response->json('cart.items'), 'line')
        );
        $this->assertContains('optionsChanged', array_column($response->json('notices'), 'code'));
    }

    public function testMyOrdersShowsTheOptionsPaid()
    {
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $this->actingAs($mario)->postJson('/api/orders', $this->orderPayload([
            ['plate_id' => $this->plate->id, 'quantity' => 1, 'options' => $this->customised()],
        ]))->assertOk();

        $line = $this->actingAs($mario)->getJson('/api/me/orders')->assertOk()->json('data.0.lines.0');
        $this->assertSame('Onion', $line['options']['removed'][0]['name']);
        $this->assertSame('Cheddar', $line['options']['added'][0]['name']);
    }

    public function testThePartnerSetsExtrasAndRemovableIngredients()
    {
        $owner = $this->owner();
        $this->actingAs($owner)->patch(route('admin.plates.update', $this->plate->id), [
            'name' => $this->plate->name,
            'price' => $this->plate->price,
            'description' => 'A burger.',
            'ingredients' => 'bun, beef patty, onion, pickles',
            'availability' => Plate::AVAILABLE,
            'removable_sent' => 1,
            'removable_shown' => ['bun', 'beef patty', 'onion', 'pickles'],
            'removable' => ['pickles'],
            'extras_sent' => 1,
            'extras' => [
                ['name' => 'Jalapeño', 'price' => '1.00', 'max_quantity' => 1],
                ['name' => '', 'price' => '', 'max_quantity' => 3],
            ],
        ])->assertRedirect();

        $plate = $this->plate->fresh(['extras.ingredient', 'ingredientList']);
        $this->assertSame(['jalapeño'], $plate->extras->pluck('ingredient.name')->all());
        $this->assertSame(1, $plate->extras[0]->max_quantity);
        $this->assertSame(['pickles'], $plate->ingredientList->filter(fn ($i) => $i->pivot->removable)->pluck('name')->values()->all());

        $this->actingAs($owner)->get(route('admin.plates.edit', $plate->slug))->assertOk()->assertSee('extras[0][name]', false);
    }

    public function testThePartnerFormRefusesAnExtraWithoutPrice()
    {
        $this->actingAs($this->owner())->patch(route('admin.plates.update', $this->plate->id), [
            'name' => $this->plate->name, 'price' => $this->plate->price, 'description' => 'A burger.',
            'ingredients' => 'bun', 'availability' => Plate::AVAILABLE,
            'extras_sent' => 1, 'extras' => [['name' => 'bacon', 'price' => '', 'max_quantity' => 3]],
        ])->assertSessionHasErrors('extras.0.price');
    }
}
