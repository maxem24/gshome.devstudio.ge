<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Наше изменено, не отправлено»: ставит «Изменить» и «Принять с портала», снимает успешная отправка на портал. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->timestampTz('ours_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('portal_publications', function (Blueprint $table) {
            $table->dropColumn('ours_changed_at');
        });
    }
};
