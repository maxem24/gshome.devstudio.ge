<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Испытательный срок эксклюзива (решение 17.12.2026): после сданной аренды арендатор и объект
 * сдающего на пробе до конца первого договора; потом их подтверждают в эксклюзив или убирают.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['clients', 'listing_objects'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->date('probation_until')->nullable();
                $t->foreignId('probation_deal_id')->nullable()->constrained('deals')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['clients', 'listing_objects'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('probation_deal_id');
                $t->dropColumn('probation_until');
            });
        }
    }
};
