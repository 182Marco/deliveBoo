<?php

namespace Tests\Feature\Seeders;

use App\Order;
use App\Plate;
use App\Plates\PlateOptions;
use Database\Seeders\PlateExtrasSeeder;
use Database\Seeders\Support\Catalog;
use Database\Seeders\Support\CatalogPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Extras of the demo dishes and the customised order lines of the history (.claude/plans/PIANO_PERSONALIZZAZIONE.md). */
class PlateExtrasSeederTest extends TestCase
{
    use RefreshDatabase;

    public function testEveryFoodDishOfTheDemoOwnerCanBeCustomised()
    {
        $plates = Plate::whereHas('restaurant.user', fn ($q) => $q->where('email', CatalogPlan::ROMITI))
            ->whereIn('course', array_keys(Catalog::data('extras')))->withCount('extras')->get();

        $this->assertNotEmpty($plates);
        foreach ($plates as $plate) {
            $this->assertGreaterThanOrEqual(1, $plate->extras_count, $plate->name);
        }
        // and a share of the other dishes, never drinks
        $this->assertGreaterThan(0, DB::table('plate_extras')->distinct('plate_id')->count('plate_id'));
        $this->assertSame(0, Plate::whereIn('course', Plate::DRINK_COURSES)->has('extras')->count());
    }

    public function testExtrasAreSaneAndTheMainIngredientsStay()
    {
        $this->assertSame(0, DB::table('plate_extras')->where('price', '<=', 0)->orWhere('max_quantity', '<', 1)->orWhere('max_quantity', '>', 3)->count());
        // an extra is never an ingredient the dish already has
        $this->assertSame(0, DB::table('plate_extras as e')->join('plate_ingredient as pi', fn ($j) => $j
            ->on('pi.plate_id', '=', 'e.plate_id')->on('pi.ingredient_id', '=', 'e.ingredient_id'))->count());
        $this->assertSame(0, DB::table('plate_ingredient')->where('is_main', true)->where('removable', true)
            ->whereIn('plate_id', DB::table('plate_extras')->select('plate_id'))->count());
    }

    public function testRunningItAgainCreatesNothing()
    {
        $before = DB::table('plate_extras')->count();
        $this->seed(PlateExtrasSeeder::class);

        $this->assertSame($before, DB::table('plate_extras')->count());
    }

    public function testCustomisedLinesOfTheHistoryAreConsistent()
    {
        $lines = DB::table('order_plate')->where('options_key', '!=', '')->get();

        $this->assertNotEmpty($lines, 'some order lines of the history are customised');
        foreach ($lines->take(200) as $line) {
            $snapshot = PlateOptions::ofPivot($line);
            $this->assertNotNull($snapshot);
            $this->assertSame($line->options_key, PlateOptions::keyOf(PlateOptions::normalize(PlateOptions::fromSnapshot($snapshot))));
        }
        // the total of every order is still the sum of its lines (extras included)
        $order = Order::whereIn('id', $lines->pluck('order_id')->take(50))->with('plates')->get();
        foreach ($order as $o) {
            $this->assertEqualsWithDelta($o->price, $o->plates->sum(fn ($p) => $p->pivot->quantity * $p->pivot->unit_price), 0.01);
        }
    }
}
