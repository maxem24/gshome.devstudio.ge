<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Вопросы о сроке хранения и отметка «на проверке» у участия (решение 21.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retention_checks', function (Blueprint $t): void {
            $t->id();
            $t->string('subject_type', 10);
            $t->unsignedBigInteger('subject_id');
            $t->string('status', 10);
            $t->string('site_state', 10)->nullable();
            $t->boolean('needs_tag')->default(false);
            $t->jsonb('protections')->default('[]');
            $t->unsignedSmallInteger('snoozes')->default(0);
            $t->date('snoozed_on')->nullable();
            $t->timestampTz('asked_at');
            $t->timestampTz('answer_by');
            $t->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('answered_at')->nullable();
            $t->string('closed_reason', 20)->nullable();
            $t->timestampsTz();
            $t->index(['status', 'answer_by']);
        });
        DB::statement("ALTER TABLE retention_checks ADD CONSTRAINT retention_checks_subject_check CHECK (subject_type IN ('pin', 'client'))");
        DB::statement("ALTER TABLE retention_checks ADD CONSTRAINT retention_checks_status_check CHECK (status IN ('waiting', 'gone', 'expired', 'closed'))");
        // Одна незакрытая на запись: два запуска подряд второго вопроса не создадут.
        DB::statement("CREATE UNIQUE INDEX retention_checks_open ON retention_checks (subject_type, subject_id) WHERE status <> 'closed'");

        Schema::create('retention_notices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('retention_check_id')->constrained('retention_checks')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('kind', 10);
            $t->date('sent_on');
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['retention_check_id', 'user_id', 'kind', 'sent_on']);
        });

        Schema::table('listing_pins', fn (Blueprint $t) => $t->timestampTz('review_since')->nullable());
    }

    public function down(): void
    {
        Schema::table('listing_pins', fn (Blueprint $t) => $t->dropColumn('review_since'));
        Schema::dropIfExists('retention_notices');
        Schema::dropIfExists('retention_checks');
    }
};
