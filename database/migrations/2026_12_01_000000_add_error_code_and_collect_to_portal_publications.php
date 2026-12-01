<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * error_code — ключ перевода и параметры известного отказа портала: текст ошибки показывается на языке смотрящего
 * (error остаётся по-русски для журнала). action = collect — «собираем полную информацию с сайта, затем публикуем»:
 * строка занята так же, как при publish.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->jsonb('error_code')->nullable();
        });

        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_action_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_action_check CHECK (action IS NULL OR action IN ('save_draft', 'publish', 'collect', 'pull', 'push', 'delete_draft'))");
    }

    public function down(): void
    {
        // Старый CHECK не знает collect: сбор прерывается, строка свободна.
        DB::statement("UPDATE portal_publications SET action = NULL WHERE action = 'collect'");
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_action_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_action_check CHECK (action IS NULL OR action IN ('save_draft', 'publish', 'pull', 'push', 'delete_draft'))");

        Schema::table('portal_publications', function (Blueprint $table) {
            $table->dropColumn('error_code');
        });
    }
};
