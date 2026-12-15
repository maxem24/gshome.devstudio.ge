<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Активность сотрудников (решение 15.12.2026): сессии входа и страницы, которые человек смотрел.
 * Только место в системе — без IP и геолокации. Старше месяца — удаляется (presence:sweep).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('started_at');
            $table->timestampTz('last_seen_at');
            $table->timestampTz('ended_at')->nullable();
            // logout — вышел сам; timeout — пропал (закрыл браузер, нет сигнала).
            $table->string('end_reason', 10)->nullable();
            $table->index(['user_id', 'started_at']);
            $table->index('ended_at');
        });

        Schema::create('page_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_session_id')->constrained('user_sessions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Вкладка браузера: у человека их может быть несколько.
            $table->string('tab', 40);
            $table->string('path', 500);
            $table->string('label', 300);
            $table->timestampTz('started_at');
            $table->timestampTz('last_seen_at');
            // Секунды, когда вкладка была видна и человек что-то делал.
            $table->unsignedInteger('active_seconds')->default(0);
            $table->boolean('idle')->default(false);
            $table->index(['user_id', 'started_at']);
            $table->index(['user_session_id', 'tab']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_visits');
        Schema::dropIfExists('user_sessions');
    }
};
