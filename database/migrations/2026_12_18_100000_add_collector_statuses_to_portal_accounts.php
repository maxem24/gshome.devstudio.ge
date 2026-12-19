<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Статусы учётки ss.ge, которые проверяет программа агента (сборщик): не привязана, не в сети, нужен вход вручную. */
return new class extends Migration
{
    private const BASE = "'unchecked', 'checking', 'ok', 'auth_failed', 'unavailable', 'phone_not_approved'";

    public function up(): void
    {
        DB::statement('ALTER TABLE portal_accounts DROP CONSTRAINT portal_accounts_status_check');
        DB::statement('ALTER TABLE portal_accounts ADD CONSTRAINT portal_accounts_status_check CHECK (status IN ('.self::BASE.", 'not_bound', 'collector_offline', 'needs_human'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE portal_accounts SET status = 'unavailable' WHERE status IN ('not_bound', 'collector_offline', 'needs_human')");
        DB::statement('ALTER TABLE portal_accounts DROP CONSTRAINT portal_accounts_status_check');
        DB::statement('ALTER TABLE portal_accounts ADD CONSTRAINT portal_accounts_status_check CHECK (status IN ('.self::BASE.'))');
    }
};
