<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Черновик на портале и сверка (решение 30.11): статус `draft` (живой, занимает слот), колонки для
 * id черновика, номера объявления, последнего прочитанного состояния, расхождений и текущего действия.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->string('draft_id')->nullable();
            $table->string('external_number')->nullable();
            $table->jsonb('portal_state')->nullable();
            $table->timestampTz('synced_at')->nullable();
            $table->jsonb('diff')->nullable();
            $table->string('action')->nullable();
        });

        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_action_check CHECK (action IS NULL OR action IN ('save_draft', 'publish', 'pull', 'push', 'delete_draft'))");
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_status_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_status_check CHECK (status IN ('queued', 'publishing', 'draft', 'published', 'unknown', 'failed', 'removed'))");
        DB::statement('DROP INDEX portal_publications_active');
        DB::statement("CREATE UNIQUE INDEX portal_publications_active ON portal_publications (listing_pin_id, portal) WHERE status IN ('queued', 'publishing', 'draft', 'published', 'unknown') AND deleted_at IS NULL");
    }

    public function down(): void
    {
        // Старый CHECK не знает draft: такие записи становятся failed (id черновика пропадает вместе с колонкой).
        DB::statement("UPDATE portal_publications SET status = 'failed' WHERE status = 'draft'");
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_status_check');
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_status_check CHECK (status IN ('queued', 'publishing', 'published', 'unknown', 'failed', 'removed'))");
        DB::statement('DROP INDEX portal_publications_active');
        DB::statement("CREATE UNIQUE INDEX portal_publications_active ON portal_publications (listing_pin_id, portal) WHERE status IN ('queued', 'publishing', 'published', 'unknown') AND deleted_at IS NULL");
        DB::statement('ALTER TABLE portal_publications DROP CONSTRAINT portal_publications_action_check');

        Schema::table('portal_publications', function (Blueprint $table) {
            $table->dropColumn(['draft_id', 'external_number', 'portal_state', 'synced_at', 'diff', 'action']);
        });
    }
};
