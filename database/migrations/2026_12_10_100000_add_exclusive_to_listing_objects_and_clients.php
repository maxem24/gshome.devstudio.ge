<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Эксклюзив аренды (спека 2026-12-09-exclusive-rent): отметка на объекте и на клиенте, не на участии агента. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['listing_objects', 'clients'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestampTz('exclusive_at')->nullable();
                $t->foreignId('exclusive_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
        DB::statement('ALTER TABLE listing_objects ADD CONSTRAINT listing_objects_exclusive_check CHECK (exclusive_at IS NOT NULL OR exclusive_by IS NULL)');
        DB::statement('ALTER TABLE clients ADD CONSTRAINT clients_exclusive_check CHECK (exclusive_at IS NOT NULL OR exclusive_by IS NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE listing_objects DROP CONSTRAINT IF EXISTS listing_objects_exclusive_check');
        DB::statement('ALTER TABLE clients DROP CONSTRAINT IF EXISTS clients_exclusive_check');
        foreach (['listing_objects', 'clients'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('exclusive_by');
                $t->dropColumn('exclusive_at');
            });
        }
    }
};
