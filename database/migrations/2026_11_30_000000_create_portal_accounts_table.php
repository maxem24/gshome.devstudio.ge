<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Учётки агентов на порталах (MyHome, ss.ge): публикуем от имени самого агента.
 * Пароль хранится зашифрованным (каст `encrypted` модели) и нигде не показывается.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('portal', 10);
            $table->string('login');
            $table->text('password');
            $table->string('status', 20)->default('unchecked');
            $table->timestampTz('checked_at')->nullable();
            // Номер агента среди подтверждённых на ss.ge; null — не проверялось.
            $table->boolean('phone_approved')->nullable();
            // Растёт при смене логина/пароля: часть ключа кеша токена.
            $table->unsignedInteger('credentials_version')->default(1);
            $table->timestampsTz();
            $table->softDeletesTz();
        });

        DB::statement("ALTER TABLE portal_accounts ADD CONSTRAINT portal_accounts_portal_check CHECK (portal IN ('myhome', 'ssge'))");
        DB::statement("ALTER TABLE portal_accounts ADD CONSTRAINT portal_accounts_status_check CHECK (status IN ('unchecked', 'checking', 'ok', 'auth_failed', 'unavailable', 'phone_not_approved'))");
        // У агента одна живая учётка на портал; после удаления можно ввести заново.
        DB::statement('CREATE UNIQUE INDEX portal_accounts_live ON portal_accounts (user_id, portal) WHERE deleted_at IS NULL');

        Schema::table('portal_publications', function (Blueprint $table) {
            // С какой строки учётки ушла публикация (история, журнал); правка идёт от текущей живой учётки.
            $table->foreignId('portal_account_id')->nullable()->constrained('portal_accounts');
        });
    }

    public function down(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('portal_account_id');
        });
        Schema::dropIfExists('portal_accounts');
    }
};
