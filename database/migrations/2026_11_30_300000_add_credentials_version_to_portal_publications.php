<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Версия учётных данных учётки (portal_accounts.credentials_version), с которой строка создана или сохранена.
 * Учётку сменили — действия по строке отказывают, а 404 портала не считается «снято». Старые строки — null:
 * версия неизвестна, действия не блокируются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->unsignedInteger('credentials_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->dropColumn('credentials_version');
        });
    }
};
