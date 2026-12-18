<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Dish customisation (.claude/plans/PIANO_PERSONALIZZAZIONE.md): the extras a restaurateur offers on a plate,
// each one an ingredient of the shared registry with its surcharge and the most portions a line can take.
// Removing an ingredient is always free: what can be removed is plate_ingredient.removable.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plate_extras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plate_id')->constrained()->cascadeOnDelete();
            // an ingredient offered as an extra cannot be deleted from the registry
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            // surcharge of one portion of the extra
            $table->decimal('price', 8, 2)->default(0);
            // 1..3 portions of the extra in one line of the bag
            $table->unsignedTinyInteger('max_quantity')->default(3);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['plate_id', 'ingredient_id']);
        });

        Schema::table('plate_ingredient', function (Blueprint $table) {
            $table->boolean('removable')->default(true)->after('is_main');
        });
        // the ingredients that define the dish stay; the others can be left out
        DB::table('plate_ingredient')->update(['removable' => DB::raw('case when is_main then false else true end')]);
    }

    public function down(): void
    {
        Schema::table('plate_ingredient', function (Blueprint $table) {
            $table->dropColumn('removable');
        });
        Schema::dropIfExists('plate_extras');
    }
};
