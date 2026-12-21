<?php

namespace Database\Seeders;

use App\Database\Sequences;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        // "php artisan db:seed" runs all the seeders listed here.
        // REMEMBER! They must be ordered as a cascade: first the tables
        // that give data to the others (reference data -> users -> types -> restaurants -> plates -> orders -> reviews).
        // Every seeder is idempotent: it finds records by natural key (email, name, ...)
        // and only creates what is missing, so it can be run again safely.
        $this->call([
            // reference data
            AllergensSeeder::class,
            DietaryTagsSeeder::class,
            IngredientsSeeder::class,
            // historic hand-written data
            UsersTableSeeder::class,
            TypesTableSeeder::class,
            RestaurantsTableSeeder::class,
            LegacyRestaurantDetailsSeeder::class,
            PlatesTableSeeder::class,
            LegacyPlateDetailsSeeder::class,
            // demo accounts of the portfolio (config/demo.php): platform admin and customer
            DemoAccountsSeeder::class,
            // generated catalog (size: config/seeding.php, SEED_PROFILE)
            OwnersSeeder::class,
            CatalogRestaurantsSeeder::class,
            MenusSeeder::class,
            // extras and removable ingredients of the dishes (.claude/plans/PIANO_PERSONALIZZAZIONE.md)
            PlateExtrasSeeder::class,
            // commerce: historic, then generated orders
            OrdersTableSeeder::class,
            OrderHistorySeeder::class,
            // registered customers and the history of the demo customer (orders.user_id)
            CustomerProfilesSeeder::class,
            // hearts of the demo customer on the places and dishes he orders most
            SavedSeeder::class,
            // the demo restaurateur's group: years of orders, customers and reviews (Federico Romiti)
            DemoOwnerHistorySeeder::class,
            // reviews of the delivered orders of those accounts (and the rating of every restaurant)
            ReviewsSeeder::class,
            // platform fee configuration of the admin: first-run defaults only (.claude/plans/PIANO_FEE_PIATTAFORMA.md)
            PlatformFeeSeeder::class,
        ]);

        // PostgreSQL keeps each id sequence apart from the rows (no-op on MySQL and SQLite)
        Sequences::sync();
    }
}
