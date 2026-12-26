<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Есть ли у объекта объявление собственника: клиенту предлагаем только такие (решение 26.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_objects', function (Blueprint $t): void {
            $t->boolean('from_owner')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listing_objects', function (Blueprint $t): void {
            $t->dropColumn('from_owner');
        });
    }
};
