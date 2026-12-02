<?php

namespace Database\Seeders;

use App\Demo\DemoKeys;
use Illuminate\Database\Seeder;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UsersTableSeeder extends Seeder
{
    /** historic accounts (restaurateurs) written by this seeder; also used by foodsy:demo:adopt */
    public static function data(): array
    {
        return [
            [
                "name" => "Domenico",
                "last_name" => "Politi",
                "email" => "domenico.politi@gmail.com",
                "password" => "12345678",
                "vat_number" => "56482588796",
            ],
            [
                "name" => "Italo",
                "last_name" => "Maroni",
                "email" => "italo_maroni@hotmail.it",
                "password" => "48576347",
                "vat_number" => "95798126481",
            ],
            [
                "name" => "Carlo",
                "last_name" => "Moretti",
                "email" => "carlo.moretti@yahoo.com",
                "password" => "11893462",
                "vat_number" => "67926486281",
            ],
            [
                "name" => "Jhonatan",
                "last_name" => "Smith",
                "email" => "jhonatansmith@fastweb.it",
                "password" => "aynj2345",
                "vat_number" => "09567382639",
            ],
            [
                "name" => "Sebastian",
                "last_name" => "Palmioli",
                "email" => "SebastianPalmioli@gmail.com",
                "password" => "l3o6n7m5",
                "vat_number" => "67825067824",
            ],
            [
                "name" => "Thomas",
                "last_name" => "Ercolani",
                "email" => "thomas_ercolani@fastweb.com",
                "password" => "r46h8u9i",
                "vat_number" => "95673519367",
            ],
            [
                "name" => "Jenny",
                "last_name" => "Pozzato",
                "email" => "Jenny.Pozzato@gmail.com",
                "password" => "8dk39e0r",
                "vat_number" => "87690213656",
            ],
            [
                "name" => "Laura",
                "last_name" => "Loggia",
                "email" => "LauraL@yahoo.it",
                "password" => "23cv70bb",
                "vat_number" => "12785600091",
            ],
            [
                "name" => "Federico",
                "last_name" => "Romiti",
                "email" => "restaurant_owner@foodsy.test",
                // the demo restaurateur: same password as config/demo.php (in line with the other demo accounts)
                "password" => "foodsy-owner",
                "vat_number" => "56712099077",
            ],
            [
                "name" => "Cristina",
                "last_name" => "Bossetti",
                "email" => "CristinaBos@hotmail.it",
                "password" => "8ty7dn2o9",
                "vat_number" => "26738911127",
            ],
            [
                "name" => "Ivana",
                "last_name" => "Stefanini",
                "email" => "Ivana_Stefanini@gmail.com",
                "password" => "3728usjk",
                "vat_number" => "67891209105",
            ],
            [
                "name" => "Alan",
                "last_name" => "Andreani",
                "email" => "alan.andre@gmail.com",
                "password" => "6yjw9dn3",
                "vat_number" => "66789244561",
            ],
        ];
    }

    public function run(): void
    {
        $users = self::data();

        // idempotent: users are identified by their email (UNIQUE).
        // Existing users are never overwritten (password or data changed by hand stay as they are).
        DB::transaction(function () use ($users) {
            foreach($users as $user){
                // instance (existing or new)
                $new_user = User::firstOrNew(['email' => $user['email']]);
                if ($new_user->exists) {
                    continue;
                }
                // populate
                $new_user->name = $user['name'];
                $new_user->last_name = $user['last_name'];
                $new_user->password =  Hash::make($user['password']);
                $new_user->vat_number = $user['vat_number'];
                // role is not fillable: historic accounts are restaurateurs
                $new_user->role = User::RESTAURATEUR;
                // not fillable: marks the row as written by the seeders (App\Demo\DemoKeys)
                $new_user->demo_key = DemoKeys::user($user['email']);
                // save
                $new_user->save();
            }
        });
    }
}
