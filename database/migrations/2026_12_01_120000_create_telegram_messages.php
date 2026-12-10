<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Учёт исходящих сообщений Telegram. Текста здесь нет: в `notification_payload` лежат только id моделей,
 * по которым текст собирается заново в момент отправки. Уникальность (activity_id, chat_id) — защита от дубля в ленте.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('chat_id');
            $table->string('notification_type')->nullable();
            $table->jsonb('notification_payload')->nullable();
            $table->foreignId('activity_id')->nullable()->constrained('activity_log')->nullOnDelete();
            $table->bigInteger('message_id')->nullable();
            $table->string('status', 16)->default('pending');
            $table->text('error')->nullable();
            $table->smallInteger('api_failures')->default(0);
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();

            $table->unique(['activity_id', 'chat_id']);
            $table->index('status');
        });

        DB::statement("ALTER TABLE telegram_messages ADD CONSTRAINT telegram_messages_kind_check CHECK (kind IN ('personal','company','test'))");
        DB::statement("ALTER TABLE telegram_messages ADD CONSTRAINT telegram_messages_status_check CHECK (status IN ('pending','sent','failed','skipped'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_messages');
    }
};
