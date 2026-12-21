<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сроки хранения (решение 21.12.2026): когда человек последний раз работал с объектом или клиентом
 * и когда объявление обновлялось на сайте. `last_activity_at` не трогаем: на ней «застывшие».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_pins', fn (Blueprint $t) => $t->timestampTz('retention_touched_at')->nullable());
        Schema::table('clients', function (Blueprint $t): void {
            $t->timestampTz('retention_touched_at')->nullable();
            $t->foreignId('retention_touched_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('listing_objects', function (Blueprint $t): void {
            $t->timestampTz('site_updated_at')->nullable();
            $t->string('site_state')->nullable();
            $t->timestampTz('site_checked_at')->nullable();
            $t->timestampTz('site_attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listing_pins', fn (Blueprint $t) => $t->dropColumn('retention_touched_at'));
        Schema::table('clients', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('retention_touched_by');
            $t->dropColumn('retention_touched_at');
        });
        Schema::table('listing_objects', fn (Blueprint $t) => $t->dropColumn(['site_updated_at', 'site_state', 'site_checked_at', 'site_attempted_at']));
    }
};
