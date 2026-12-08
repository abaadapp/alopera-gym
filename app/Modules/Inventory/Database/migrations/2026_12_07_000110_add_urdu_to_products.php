<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Urdu side of the shop (#280): a product's and a category's name and description in Urdu. New nullable columns only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('name_ur')->nullable();
            $table->text('description_ur')->nullable();
        });
        Schema::table('product_categories', function (Blueprint $table) {
            $table->string('name_ur')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['name_ur', 'description_ur']));
        Schema::table('product_categories', fn (Blueprint $table) => $table->dropColumn('name_ur'));
    }
};
