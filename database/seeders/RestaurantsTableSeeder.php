<?php

namespace Database\Seeders;

use App\Demo\DemoKeys;
use Illuminate\Database\Seeder;
use App\Restaurant;
use App\Type;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RestaurantsTableSeeder extends Seeder
{
    /** historic restaurants (owner = user email, types = type names); also used by foodsy:demo:adopt */
    public static function data(): array
    {
        // data: owner = user email, types = type names
        return [
            [
                "owner" => "italo_maroni@hotmail.it",
                "name" => "'O vesuvio",
                "types" => ["Pizzeria"],
                "phone" => "044 241 58 67",
                "city" => "Zürich",
                "address" => "Langstrasse 112",
                "img" => "https://images.unsplash.com/photo-1590947132387-155cc02f3212?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "jhonatansmith@fastweb.it",
                "name" => "Casa Guadalajara",
                "types" => ["Mexican"],
                "phone" => "052 213 56 78",
                "city" => "Winterthur",
                "address" => "Marktgasse 28",
                "img" => "https://images.unsplash.com/photo-1564767655658-4e6b365884ff?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "SebastianPalmioli@gmail.com",
                "name" => "Hyack",
                "types" => ["Japanese"],
                "phone" => "044 312 78 98",
                "city" => "Zürich",
                "address" => "Hofwiesenstrasse 87",
                "img" => "https://images.unsplash.com/photo-1611143669185-af224c5e3252?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "carlo.moretti@yahoo.com",
                "name" => "thai food",
                "types" => ["Ethnic"],
                "phone" => "044 296 34 67",
                "city" => "Zürich",
                "address" => "Zypressenstrasse 42",
                "img" => "https://images.unsplash.com/photo-1562565652-a0d8f0c59eb4?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "domenico.politi@gmail.com",
                "name" => "Il cacciatore",
                "types" => ["Starred Restaurant"],
                "phone" => "044 910 69 92",
                "city" => "Küsnacht",
                "address" => "Seestrasse 55",
                "img" => "https://images.unsplash.com/photo-1414235077428-338989a2e8c0?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "alan.andre@gmail.com",
                "name" => "Peri's",
                "types" => ["Starred Restaurant"],
                "phone" => "044 923 09 30",
                "city" => "Meilen",
                "address" => "Seestrasse 55",
                "img" => "https://images.unsplash.com/photo-1615141982883-c7ad0e69fd62?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "thomas_ercolani@fastweb.com",
                "name" => "La cabrera",
                "types" => ["Ethnic", "Fast Food"],
                "phone" => "044 252 56 83",
                "city" => "Zürich",
                "address" => "Seefeldstrasse 35",
                "img" => "https://images.unsplash.com/photo-1546964124-0cce460f38ef?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "restaurant_owner@foodsy.test",
                "name" => "the garage",
                "types" => ["Pizzeria", "Fast Food"],
                "phone" => "044 740 33 05",
                "city" => "Dietikon",
                "address" => "Bremgartnerstrasse 12",
                "img" => "https://images.unsplash.com/photo-1514933651103-005eec06c04b?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "CristinaBos@hotmail.it",
                "name" => "La lanterna",
                "types" => ["Starred Restaurant"],
                "phone" => "044 201 83 56",
                "city" => "Zürich",
                "address" => "Bleicherweg 9",
                "img" => "https://images.unsplash.com/photo-1559339352-11d035aa65de?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "Jenny.Pozzato@gmail.com",
                "name" => "Green food",
                "types" => ["Vegan"],
                "phone" => "044 451 77 82",
                "city" => "Zürich",
                "address" => "Birmensdorferstrasse 34",
                "img" => "https://images.unsplash.com/photo-1600335895229-6e75511892c8?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "Ivana_Stefanini@gmail.com",
                "name" => "La gondola",
                "types" => ["Starred Restaurant", "Italian"],
                "phone" => "044 262 47 82",
                "city" => "Zürich",
                "address" => "Niederdorfstrasse 5",
                "img" => "https://images.unsplash.com/photo-1550966871-3ed3cdb5ed0c?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "LauraL@yahoo.it",
                "name" => "Il Rancio",
                "types" => ["Starred Restaurant"],
                "phone" => "044 940 73 59",
                "city" => "Uster",
                "address" => "Poststrasse 22",
                "img" => "https://images.unsplash.com/photo-1517248135467-4c7edcad34c4?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "restaurant_owner@foodsy.test",
                "name" => "Burger King",
                "types" => ["Fast Food"],
                "phone" => "044 821 45 87",
                "city" => "Dübendorf",
                "address" => "Zürichstrasse 52",
                "img" => "https://images.unsplash.com/photo-1602030638412-bb8dcc0bc8b0?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "restaurant_owner@foodsy.test",
                "name" => "Mc Donald's",
                "types" => ["Fast Food"],
                "phone" => "044 730 87 23",
                "city" => "Schlieren",
                "address" => "Badenerstrasse 52",
                "img" => "https://images.unsplash.com/photo-1551782450-a2132b4ba21d?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "thomas_ercolani@fastweb.com",
                "name" => "Starbucks",
                "types" => ["Fast Food"],
                "phone" => "044 211 55 29",
                "city" => "Zürich",
                "address" => "Bahnhofstrasse 52",
                "img" => "https://images.unsplash.com/photo-1453614512568-c4024d13c247?auto=format&fit=crop&w=1600&q=75",
            ],
            [
                "owner" => "thomas_ercolani@fastweb.com",
                "name" => "Esencia",
                "types" => ["Spanish"],
                "phone" => "044 242 35 78",
                "city" => "Zürich",
                "address" => "Stauffacherstrasse 52",
                "img" => "https://images.unsplash.com/photo-1630175860333-5131bda75071?auto=format&fit=crop&w=1600&q=75",
            ],
        ];
    }

    public function run(): void
    {
        $restaurants = self::data();

        // idempotent: restaurants are identified by their name (UNIQUE),
        // the owner by the user email and the types by their name: no autoincrement ids.
        DB::transaction(function () use ($restaurants) {
            foreach($restaurants as $restaurant){
                $owner = User::where('email', $restaurant['owner'])->first();
                if (!$owner) {
                    throw new \RuntimeException("RestaurantsTableSeeder: user {$restaurant['owner']} not found, run UsersTableSeeder first.");
                }

                // instance (existing or new)
                $new_restaurant = Restaurant::firstOrNew(['name' => $restaurant['name']]);
                if (!$new_restaurant->exists) {
                    // populate
                    $new_restaurant->user_id = $owner->id;
                    $new_restaurant->slug = Str::slug( $new_restaurant->name, '-');
                    $new_restaurant->phone = $restaurant['phone'];
                    $new_restaurant->city = $restaurant['city'];
                    $new_restaurant->address = $restaurant['address'];
                    $new_restaurant->img = $restaurant['img'];
                    $new_restaurant->demo_key = DemoKeys::restaurant($new_restaurant->slug);
                    // save
                    $new_restaurant->save();
                }

                // seeding the many to many with types (never duplicates, never detaches)
                $type_ids = Type::whereIn('name', $restaurant['types'])->pluck('id');
                if (count($type_ids) !== count($restaurant['types'])) {
                    throw new \RuntimeException("RestaurantsTableSeeder: missing types for {$restaurant['name']}, run TypesTableSeeder first.");
                }
                $new_restaurant->types()->syncWithoutDetaching($type_ids->all());
            }
        });
    }
}
