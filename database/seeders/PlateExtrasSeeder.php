<?php

namespace Database\Seeders;

use App\Restaurant;
use Database\Seeders\Support\Catalog;
use Database\Seeders\Support\CatalogPlan;
use Database\Seeders\Support\Rng;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

// Customisation of the demo dishes (.claude/plans/PIANO_PERSONALIZZAZIONE.md): a few extras with their surcharge
// (data/extras.php, by course) on a share of the dishes and on every dish of the demo owner; on those
// dishes the main ingredients can no longer be left out. Deterministic (Rng by plate slug) and idempotent:
// a dish that already has extras is skipped, so a restaurateur's own choices are never overwritten.
class PlateExtrasSeeder extends Seeder
{
    // share of the dishes of a listed course that get extras
    public const SHARE = 0.35;

    public function run(): void
    {
        $catalog = Catalog::data('extras');
        $names = collect($catalog)->flatten(1)->pluck(0)->unique()->values();
        $ingredientIds = DB::table('ingredients')->whereIn('name', $names)->pluck('id', 'name');
        $missing = $names->diff($ingredientIds->keys());
        if ($missing->isNotEmpty()) {
            throw new \RuntimeException('PlateExtrasSeeder: run IngredientsSeeder first, missing ' . $missing->implode(', '));
        }
        $demo = Restaurant::whereHas('user', fn ($q) => $q->where('email', CatalogPlan::ROMITI))->pluck('id')->flip();
        $done = DB::table('plate_extras')->distinct()->pluck('plate_id')->flip();
        $now = now();

        DB::table('plates')->whereNull('deleted_at')->whereIn('course', array_keys($catalog))
            ->select('id', 'slug', 'course', 'restaurant_id')->orderBy('id')
            ->chunkById(1000, function ($plates) use ($catalog, $ingredientIds, $demo, $done, $now) {
                $own = DB::table('plate_ingredient')->whereIn('plate_id', $plates->pluck('id'))->get(['plate_id', 'ingredient_id'])
                    ->groupBy('plate_id')->map(fn ($rows) => $rows->pluck('ingredient_id')->all());
                $rows = [];
                $chosen = [];
                foreach ($plates as $plate) {
                    if ($done->has($plate->id)) {
                        continue;
                    }
                    $rng = new Rng("extras:{$plate->slug}");
                    if (! $demo->has($plate->restaurant_id) && ! $rng->chance(self::SHARE)) {
                        continue;
                    }
                    $candidates = array_values(array_filter($catalog[$plate->course],
                        fn ($extra) => ! in_array($ingredientIds[$extra[0]], $own[$plate->id] ?? [], true)));
                    foreach (array_slice($rng->shuffle($candidates), 0, $rng->int(2, 4)) as $position => [$name, $price]) {
                        $rows[] = [
                            'plate_id' => $plate->id,
                            'ingredient_id' => $ingredientIds[$name],
                            'price' => $price,
                            'max_quantity' => $rng->pick([1, 2, 3, 3]),
                            'position' => $position,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                    $chosen[] = $plate->id;
                }
                foreach (array_chunk($rows, 1000) as $chunk) {
                    DB::table('plate_extras')->insert($chunk);
                }
                // the ingredients that define the dish stay on it
                DB::table('plate_ingredient')->whereIn('plate_id', $chosen)->where('is_main', true)->update(['removable' => false]);
            });
    }
}
