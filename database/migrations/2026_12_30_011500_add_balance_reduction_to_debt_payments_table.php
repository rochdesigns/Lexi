<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How much of a payment came off a card's revolving balance, so deleting
     * the payment puts back exactly that. Earlier payments never lowered it.
     */
    public function up(): void
    {
        Schema::table('debt_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('balance_reduction')->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('debt_payments', function (Blueprint $table): void {
            $table->dropColumn('balance_reduction');
        });
    }
};
