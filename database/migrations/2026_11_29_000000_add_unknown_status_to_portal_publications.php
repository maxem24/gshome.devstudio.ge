<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Статус `unknown` — запрос публикации ушёл без ответа, объявление могло появиться (решение 29.11).
 * Считается живым: входит в CHECK и в частичный индекс одной живой публикации на участие и портал.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_status_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_status_check CHECK (status IN ('queued', 'publishing', 'published', 'unknown', 'failed', 'removed'))");
        DB::statement('DROP INDEX portal_publications_active');
        DB::statement("CREATE UNIQUE INDEX portal_publications_active ON portal_publications (listing_pin_id, portal) WHERE status IN ('queued', 'publishing', 'published', 'unknown') AND deleted_at IS NULL");
    }

    public function down(): void
    {
        // Старый CHECK не знает unknown: такие записи становятся failed (id объявления и текст ошибки остаются).
        DB::statement("UPDATE portal_publications SET status = 'failed' WHERE status = 'unknown'");
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_status_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_status_check CHECK (status IN ('queued', 'publishing', 'published', 'failed', 'removed'))");
        DB::statement('DROP INDEX portal_publications_active');
        DB::statement("CREATE UNIQUE INDEX portal_publications_active ON portal_publications (listing_pin_id, portal) WHERE status IN ('queued', 'publishing', 'published') AND deleted_at IS NULL");
    }
};
