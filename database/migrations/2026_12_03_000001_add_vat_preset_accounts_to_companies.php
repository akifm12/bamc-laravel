<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedBigInteger('default_fta_payable_id')->nullable()->after('default_vat_input_id');
            $table->unsignedBigInteger('default_vat_penalty_expense_id')->nullable()->after('default_fta_payable_id');
        });

        $companies = DB::table('companies')->orderBy('id')->get([
            'id',
            'default_vat_input_id',
            'default_vat_output_id',
            'default_ap_account_id',
        ]);

        foreach ($companies as $company) {
            $accounts = DB::table('accounts')
                ->where('company_id', $company->id)
                ->get(['id', 'code', 'name', 'account_type', 'is_payable']);

            $outputId = $company->default_vat_output_id
                ?: $this->firstAccountId($accounts, [
                    fn ($a) => $a->code === '2301',
                    fn ($a) => $a->account_type === 'LIABILITY' && $this->nameHas($a, 'VAT Tax'),
                    fn ($a) => $a->account_type === 'LIABILITY' && $this->nameHas($a, 'Output VAT'),
                    fn ($a) => $a->account_type === 'LIABILITY' && $this->nameHas($a, 'Accounts Payable VAT'),
                    fn ($a) => $a->account_type === 'LIABILITY' && $this->nameHas($a, 'VAT') && $this->nameHas($a, 'Output'),
                ]);

            $inputId = $company->default_vat_input_id
                ?: $this->firstAccountId($accounts, [
                    fn ($a) => $a->code === '1500' && $this->nameHas($a, 'VAT'),
                    fn ($a) => $a->account_type === 'ASSET' && $this->nameHas($a, 'Input VAT'),
                    fn ($a) => $a->account_type === 'ASSET' && $this->nameHas($a, 'VAT Receivable') && !$this->nameHas($a, 'NET'),
                    fn ($a) => $a->account_type === 'ASSET' && $this->nameHas($a, 'VAT') && $this->nameHas($a, 'Receivable') && !$this->nameHas($a, 'NET'),
                ]);

            $ftaId = $this->firstAccountId($accounts, [
                fn ($a) => $a->code === '2108',
                fn ($a) => $a->account_type === 'LIABILITY' && $this->nameHas($a, 'Federal Tax'),
                fn ($a) => $a->account_type === 'LIABILITY' && $this->nameHas($a, 'FTA') && !$this->nameHas($a, 'VAT'),
            ]);

            if (!$ftaId) {
                $ftaId = $company->default_ap_account_id
                    ?: $this->firstAccountId($accounts, [
                        fn ($a) => (bool) $a->is_payable && $this->nameHas($a, 'Accounts Payable') && !$this->nameHas($a, 'VAT'),
                        fn ($a) => $a->code === '2100' && $this->nameHas($a, 'Payable') && !$this->nameHas($a, 'VAT'),
                        fn ($a) => $a->code === '2000' && $this->nameHas($a, 'Payable') && !$this->nameHas($a, 'VAT'),
                        fn ($a) => $a->account_type === 'LIABILITY' && $this->nameHas($a, 'Accounts Payable') && !$this->nameHas($a, 'VAT'),
                    ]);
            }

            $penaltyId = $this->firstAccountId($accounts, [
                fn ($a) => $a->code === '4307',
                fn ($a) => $a->account_type === 'EXPENSE' && $this->nameHas($a, 'VAT Penalt'),
                fn ($a) => $a->account_type === 'EXPENSE' && $this->nameHas($a, 'VAT') && $this->nameHas($a, 'Fine'),
            ]);

            DB::table('companies')->where('id', $company->id)->update([
                'default_vat_output_id' => $outputId,
                'default_vat_input_id' => $inputId,
                'default_fta_payable_id' => $ftaId,
                'default_vat_penalty_expense_id' => $penaltyId,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['default_fta_payable_id', 'default_vat_penalty_expense_id']);
        });
    }

    private function nameHas(object $account, string $needle): bool
    {
        return stripos((string) $account->name, $needle) !== false;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $accounts
     * @param  array<int, callable(object): bool>  $matchers
     */
    private function firstAccountId($accounts, array $matchers): ?int
    {
        foreach ($matchers as $matcher) {
            $hit = $accounts->first($matcher);
            if ($hit) {
                return (int) $hit->id;
            }
        }

        return null;
    }
};
