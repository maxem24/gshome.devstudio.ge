<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Полный номер вместо маски MyHome: агент открыл его на сайте и вписал в карточку (решение 26.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_phones', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('listing_id')->unique();
            $t->string('phone_e164', 20);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_phones');
    }
};
