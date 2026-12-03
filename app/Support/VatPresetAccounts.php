<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class VatPresetAccounts
{
    public static function forCompany(int $companyId): ?object
    {
        return DB::table('companies')->where('id', $companyId)->first([
            'id',
            'name',
            'trn',
            'vat_registration_date',
            'default_vat_input_id',
            'default_vat_output_id',
            'default_fta_payable_id',
            'default_vat_penalty_expense_id',
            'default_ap_account_id',
        ]);
    }

    public static function isVatRegistered(?object $company): bool
    {
        if (!$company) {
            return false;
        }

        $trn = trim((string) ($company->trn ?? ''));
        if ($trn !== '' && strtoupper($trn) !== 'NA') {
            return true;
        }

        return !empty($company->vat_registration_date);
    }

    /**
     * @return list<string>
     */
    public static function missingForSubmitPay(?object $company): array
    {
        if (!$company || !self::isVatRegistered($company)) {
            return [];
        }

        $missing = [];
        if (empty($company->default_vat_output_id)) {
            $missing[] = 'VAT Output';
        }
        if (empty($company->default_fta_payable_id)) {
            $missing[] = 'FTA Payable';
        }

        return $missing;
    }

    public static function requireForSubmitPay(object $company): void
    {
        $missing = self::missingForSubmitPay($company);
        if ($missing) {
            abort(422, 'Company VAT presets incomplete: set '.implode(', ', $missing).' under Settings → Company before submitting or paying a VAT return.');
        }
    }
}
