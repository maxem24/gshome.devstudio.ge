<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Google Sheets (спека 2026-12-09-google-sheets): таблица компании и отметка «строка записана» на публикации. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('google_spreadsheet_id', 100)->nullable();
            $table->string('google_sheet_name', 100)->nullable();
        });
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->timestampTz('sheet_row_at')->nullable();
            // Короткий код неудачи для карточки («в таблицу не записалось»), без тела ответа Google.
            $table->string('sheet_error', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->dropColumn(['sheet_row_at', 'sheet_error']);
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['google_spreadsheet_id', 'google_sheet_name']);
        });
    }
};
