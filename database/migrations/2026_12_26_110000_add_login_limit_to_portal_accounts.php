<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Статус учётки ss.ge «исчерпан лимит попыток входа» (программа агента: 1 в час, 3 в сутки). */
return new class extends Migration
{
    private const BASE = "'unchecked', 'checking', 'ok', 'auth_failed', 'unavailable', 'phone_not_approved', 'not_bound', 'collector_offline', 'needs_human'";

    public function up(): void
    {
        DB::statement('ALTER TABLE portal_accounts DROP CONSTRAINT portal_accounts_status_check');
        DB::statement('ALTER TABLE portal_accounts ADD CONSTRAINT portal_accounts_status_check CHECK (status IN ('.self::BASE.", 'login_limit'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE portal_accounts SET status = 'unavailable' WHERE status = 'login_limit'");
        DB::statement('ALTER TABLE portal_accounts DROP CONSTRAINT portal_accounts_status_check');
        DB::statement('ALTER TABLE portal_accounts ADD CONSTRAINT portal_accounts_status_check CHECK (status IN ('.self::BASE.'))');
    }
};
