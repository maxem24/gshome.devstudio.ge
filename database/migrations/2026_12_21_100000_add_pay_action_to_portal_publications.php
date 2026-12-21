<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * action = pay — «Оплатить» (решение 21.12): MyHome держит объявление «не оплаченным», оплата с баланса учётки.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_action_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_action_check CHECK (action IS NULL OR action IN ('save_draft', 'publish', 'collect', 'pull', 'push', 'pay', 'delete_draft'))");
    }

    public function down(): void
    {
        // Старый CHECK не знает pay: оплата прерывается, строка свободна.
        DB::statement("UPDATE portal_publications SET action = NULL WHERE action = 'pay'");
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_action_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_action_check CHECK (action IS NULL OR action IN ('save_draft', 'publish', 'collect', 'pull', 'push', 'delete_draft'))");
    }
};
