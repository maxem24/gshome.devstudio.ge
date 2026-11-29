<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Публикации объекта на порталах (MyHome, ss.ge). Привязаны к участию агента (listing_pins):
 * решение владельца 29.11. Ничего не удаляется физически.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('listing_pin_id')->constrained('listing_pins');
            $table->foreignId('user_id')->constrained('users');
            $table->string('portal', 10);
            $table->string('status', 10);
            $table->string('external_id')->nullable();
            $table->string('external_url')->nullable();
            // Что ушло как контакт: всегда агент, не собственник.
            $table->string('contact_name');
            $table->string('contact_phone');
            // Без паролей и токенов (Publications их вычищает).
            $table->jsonb('payload');
            $table->jsonb('response')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index('listing_pin_id');
        });

        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_portal_check CHECK (portal IN ('myhome', 'ssge'))");
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_status_check CHECK (status IN ('queued', 'publishing', 'published', 'failed', 'removed'))");
        // Одна живая публикация на участие и портал; после failed/removed можно снова.
        DB::statement("CREATE UNIQUE INDEX portal_publications_active ON portal_publications (listing_pin_id, portal) WHERE status IN ('queued', 'publishing', 'published') AND deleted_at IS NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_publications');
    }
};
