<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Логин учётки портала, с которым строка создана или сохранена. Другой логин — другой кабинет: действия по строке
 * отказывают, а 404 портала не считается «снято». Смена только пароля строку не трогает. Старые строки — null:
 * логин неизвестен, действия не блокируются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->string('account_login')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->dropColumn('account_login');
        });
    }
};
