<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Новый список итогов показа (решение 01.12): переименование старых значений.
 * CHECK на колонке нет. Обратно: `cancelled` нового списка становится `failed`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE viewings SET outcome = CASE outcome
            WHEN 'confirmed' THEN 'success'
            WHEN 'failed' THEN 'disliked'
            WHEN 'follow_up' THEN 'another_meeting'
            WHEN 'unreachable' THEN 'no_show'
            ELSE outcome END
            WHERE outcome IN ('confirmed', 'failed', 'follow_up', 'unreachable')");
    }

    public function down(): void
    {
        DB::statement("UPDATE viewings SET outcome = CASE outcome
            WHEN 'success' THEN 'confirmed'
            WHEN 'disliked' THEN 'failed'
            WHEN 'another_meeting' THEN 'follow_up'
            WHEN 'no_show' THEN 'unreachable'
            WHEN 'cancelled' THEN 'failed'
            ELSE outcome END
            WHERE outcome IN ('success', 'disliked', 'another_meeting', 'no_show', 'cancelled')");
    }
};
