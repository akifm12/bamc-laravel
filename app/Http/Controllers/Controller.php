<?php

namespace App\Http\Controllers;

abstract class Controller
{
    //

    /**
     * The VAT account to post to: the company's configured default, and only when
     * none is set, the first account of that type with VAT or Tax in its name.
     */
    protected function vatAccount($companyId, string $defaultColumn, string $type): ?object
    {
        $accounts = fn() => \Illuminate\Support\Facades\DB::table('accounts')->where('company_id', $companyId);
        $defaultId = \Illuminate\Support\Facades\DB::table('companies')->where('id', $companyId)->value($defaultColumn);

        if ($defaultId && ($account = $accounts()->where('id', $defaultId)->first())) {
            return $account;
        }

        return $accounts()
            ->where('account_type', $type)
            ->where(fn($q) => $q->where('name', 'like', '%VAT%')->orWhere('name', 'like', '%Tax%'))
            ->orderBy('code')
            ->first();
    }
}
