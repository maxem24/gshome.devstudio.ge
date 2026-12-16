<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Курс Национального банка Грузии (лари за единицу валюты) и валюта цен, выбранная сотрудником (17.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('currency', 3);
            $table->decimal('rate', 12, 4);
            $table->date('valid_on');
            $table->timestamps();
            $table->unique(['currency', 'valid_on']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->char('price_currency', 3)->default('USD');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('price_currency');
        });
        Schema::dropIfExists('exchange_rates');
    }
};
