<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vat_returns', function (Blueprint $table) {
            // Total penalties associated with this VAT quarter (set when recording penalties)
            $table->decimal('penalty_total', 15, 4)->default(0)->after('penalty_amount_paid');
        });
    }

    public function down(): void
    {
        Schema::table('vat_returns', function (Blueprint $table) {
            $table->dropColumn('penalty_total');
        });
    }
};
