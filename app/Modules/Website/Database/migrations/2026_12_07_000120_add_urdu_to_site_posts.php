<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Urdu side of the site's news and offers (#280): title, summary and text in Urdu. New nullable columns only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_posts', function (Blueprint $table) {
            $table->string('title_ur')->nullable();
            $table->string('excerpt_ur', 500)->nullable();
            $table->text('body_ur')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_posts', fn (Blueprint $table) => $table->dropColumn(['title_ur', 'excerpt_ur', 'body_ur']));
    }
};
