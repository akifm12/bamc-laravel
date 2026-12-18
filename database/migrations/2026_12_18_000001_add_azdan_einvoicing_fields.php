<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'peppol_id')) {
                $table->string('peppol_id', 50)->nullable();                        // e.g. 0235:1000000001
            }
            if (!Schema::hasColumn('companies', 'legal_reg_authority_name')) {
                $table->string('legal_reg_authority_name', 255)->nullable();        // e.g. Department of Economic Development Dubai
            }
            if (!Schema::hasColumn('companies', 'einvoicing_validate_only')) {
                $table->boolean('einvoicing_validate_only')->default(true);         // Azdan: validate, never send
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'peppol_id')) {
                $table->string('peppol_id', 50)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['peppol_id', 'legal_reg_authority_name', 'einvoicing_validate_only']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('peppol_id');
        });
    }
};
