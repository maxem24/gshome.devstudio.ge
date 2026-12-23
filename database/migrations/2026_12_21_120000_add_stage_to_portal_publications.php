<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * stage — шаг публикации для шкалы хода в карточке портала (решение 21.12): collect, queued, photos, create, pay.
 * Ставится при захвате publish/collect и по ходу задания; после ошибки остаётся — видно, на каком шаге упало.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_publications', function (Blueprint $table): void {
            $table->string('stage', 16)->nullable();
        });
        DB::statement("ALTER TABLE portal_publications ADD CONSTRAINT portal_publications_stage_check CHECK (stage IS NULL OR stage IN ('collect', 'queued', 'photos', 'create', 'pay'))");
    }

    public function down(): void
    {
        Schema::table('portal_publications', function (Blueprint $table): void {
            $table->dropColumn('stage');
        });
    }
};
