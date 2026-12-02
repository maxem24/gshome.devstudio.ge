<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Срок договора аренды у выигранной сделки: начало и конец (оба или ни одного), дата напоминания
 * о конце ставится отдельно. У старых сделок и у продаж пусто.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table): void {
            $table->date('lease_starts_on')->nullable();
            $table->date('lease_ends_on')->nullable();
            $table->date('lease_notice_for')->nullable();
        });
        DB::statement('ALTER TABLE deals ADD CONSTRAINT deals_lease_dates_order CHECK (lease_ends_on IS NULL OR lease_starts_on IS NULL OR lease_ends_on > lease_starts_on)');
        DB::statement('ALTER TABLE deals ADD CONSTRAINT deals_lease_dates_pair CHECK ((lease_starts_on IS NULL) = (lease_ends_on IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE deals DROP CONSTRAINT deals_lease_dates_pair');
        DB::statement('ALTER TABLE deals DROP CONSTRAINT deals_lease_dates_order');
        Schema::table('deals', function (Blueprint $table): void {
            $table->dropColumn(['lease_starts_on', 'lease_ends_on', 'lease_notice_for']);
        });
    }
};
