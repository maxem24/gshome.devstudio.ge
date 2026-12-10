<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Когда показ назначили или перенесли в последний раз. Нужен напоминанию «за 24 часа»:
 * если показ поставили ближе чем за сутки, «за 24 часа» ему слать нельзя.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('viewings', function (Blueprint $table): void {
            $table->timestampTz('scheduled_set_at')->nullable()->after('scheduled_at');
        });
        DB::table('viewings')->update(['scheduled_set_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('viewings', function (Blueprint $table): void {
            $table->dropColumn('scheduled_set_at');
        });
    }
};
