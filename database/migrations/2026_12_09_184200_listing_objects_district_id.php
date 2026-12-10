<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_objects', function (Blueprint $table) {
            $table->integer('district_id')->nullable()->after('subdistrict_id');
        });
    }

    public function down(): void
    {
        Schema::table('listing_objects', function (Blueprint $table) {
            $table->dropColumn('district_id');
        });
    }
};
