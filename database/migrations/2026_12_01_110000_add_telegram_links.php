<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Привязка Telegram: личный чат человека, общий чат компании и одноразовые коды привязки
 * (в базе только хеш кода). Спецификация: docs/superpowers/specs/2026-12-01-telegram-notifications-design.md § 2.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->bigInteger('telegram_chat_id')->nullable()->unique();
            $table->string('telegram_username')->nullable();
            $table->timestampTz('telegram_linked_at')->nullable();
        });

        Schema::table('companies', function (Blueprint $table): void {
            $table->bigInteger('telegram_chat_id')->nullable()->unique();
            $table->string('telegram_chat_title')->nullable();
            $table->string('telegram_locale', 2)->default('ka');
        });

        Schema::create('telegram_link_codes', function (Blueprint $table): void {
            $table->id();
            $table->char('code_hash', 64)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE telegram_link_codes ADD CONSTRAINT telegram_link_codes_one_target CHECK ((user_id IS NOT NULL)::int + (company_id IS NOT NULL)::int = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_link_codes');

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn(['telegram_chat_id', 'telegram_chat_title', 'telegram_locale']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['telegram_chat_id', 'telegram_username', 'telegram_linked_at']);
        });
    }
};
