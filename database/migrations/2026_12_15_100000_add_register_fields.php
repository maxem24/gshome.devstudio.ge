<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Реестр объектов в работе (спека 2026-12-15-agreements-register):
 * снимок исходного объявления на объекте и своя запись агента на участии.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_objects', function (Blueprint $table) {
            // Исходное объявление — как в Real Estate; в GS Home не правится.
            $table->string('source', 20)->nullable();
            $table->string('external_id', 40)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('owner_phone', 40)->nullable();
        });
        Schema::table('listing_pins', function (Blueprint $table) {
            // Адрес в реестре агента: при взятии — из объявления, дальше правит агент или его руководитель.
            $table->string('register_address', 500)->nullable();
            $table->string('owner_currency', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listing_pins', function (Blueprint $table) {
            $table->dropColumn(['register_address', 'owner_currency']);
        });
        Schema::table('listing_objects', function (Blueprint $table) {
            $table->dropColumn(['source', 'external_id', 'source_url', 'address', 'owner_phone']);
        });
    }
};
