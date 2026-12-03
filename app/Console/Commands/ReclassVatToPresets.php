<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReclassVatToPresets extends Command
{
    protected $signature = 'vat:reclass-to-presets
                            {--company= : Limit to one company id}
                            {--dry-run : Report only, do not post journals}
                            {--date= : Reclass journal date (YYYY-MM-DD), default today}';

    protected $description = 'Post auditable reclass journals so VAT output / FTA payable / VAT penalty expense sit on company presets';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $date = $this->option('date') ?: now()->toDateString();
        $onlyCompany = $this->option('company');

        $query = DB::table('companies')->orderBy('id');
        if ($onlyCompany) {
            $query->where('id', (int) $onlyCompany);
        }

        $companies = $query->get([
            'id', 'code', 'name',
            'default_vat_output_id', 'default_vat_input_id',
            'default_fta_payable_id', 'default_vat_penalty_expense_id',
            'default_ap_account_id',
        ]);

        $report = [];

        foreach ($companies as $company) {
            $moves = $this->planMoves($company);
            $posted = [];

            foreach ($moves as $move) {
                if (abs($move['amount']) < 0.005) {
                    continue;
                }

                if ($dryRun) {
                    $posted[] = $move + ['je_id' => null, 'entry_number' => '(dry-run)'];
                    continue;
                }

                $je = $this->postReclass($company->id, $date, $move);
                $posted[] = $move + $je;
            }

            $report[] = [
                'company_id' => $company->id,
                'code' => $company->code,
                'presets' => [
                    'output' => $company->default_vat_output_id,
                    'input' => $company->default_vat_input_id,
                    'fta' => $company->default_fta_payable_id,
                    'penalty' => $company->default_vat_penalty_expense_id,
                ],
                'moves' => $posted,
            ];

            $this->info(sprintf(
                'Company %d (%s): %d reclass move(s)%s',
                $company->id,
                $company->code,
                count($posted),
                $dryRun ? ' [dry-run]' : ''
            ));
            foreach ($posted as $m) {
                $this->line(sprintf(
                    '  %s → %s amount %.2f (%s)%s',
                    $m['from_label'],
                    $m['to_label'],
                    $m['amount'],
                    $m['reason'],
                    isset($m['entry_number']) ? " [{$m['entry_number']}]" : ''
                ));
            }
        }

        $path = storage_path('logs/vat-presets-reclass-'.date('Ymd-His').'.json');
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT));
        $this->info('Wrote '.$path);

        return self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function planMoves(object $company): array
    {
        $moves = [];
        $cid = (int) $company->id;

        // 1) FTA penalty bill JE credits that landed on AP (or other liability) instead of FTA preset.
        if ($company->default_fta_payable_id && $company->default_vat_penalty_expense_id) {
            $ftaId = (int) $company->default_fta_payable_id;
            $penaltyId = (int) $company->default_vat_penalty_expense_id;

            $rows = DB::table('bills as b')
                ->join('bill_lines as bl', 'bl.bill_id', '=', 'b.id')
                ->join('journal_entries as je', 'je.id', '=', 'b.journal_entry_id')
                ->join('journal_lines as jl', function ($join) {
                    $join->on('jl.journal_entry_id', '=', 'je.id')
                        ->where('jl.credit_amount', '>', 0);
                })
                ->join('accounts as a', 'a.id', '=', 'jl.account_id')
                ->where('b.company_id', $cid)
                ->where('b.is_deleted', false)
                ->where('je.is_deleted', false)
                ->where('bl.account_id', $penaltyId)
                ->where('jl.account_id', '!=', $ftaId)
                ->select(
                    'b.id as bill_id',
                    'b.bill_number',
                    'jl.account_id as from_account_id',
                    'a.code as from_code',
                    'a.name as from_name',
                    'jl.credit_amount as amount'
                )
                ->get();

            foreach ($rows as $row) {
                $moves[] = [
                    'from_account_id' => (int) $row->from_account_id,
                    'to_account_id' => $ftaId,
                    'amount' => (float) $row->amount,
                    'from_label' => trim(($row->from_code ?? '').' '.($row->from_name ?? '')),
                    'to_label' => 'FTA payable preset #'.$ftaId,
                    'reason' => 'Penalty bill '.$row->bill_number.' credit → FTA payable preset',
                    'bill_id' => (int) $row->bill_id,
                ];
            }
        }

        // 2) Consolidate alternate VAT-output liability accounts onto the output preset (net only).
        if ($company->default_vat_output_id) {
            $outputId = (int) $company->default_vat_output_id;
            $alts = $this->alternateRoleAccounts($cid, 'output', $outputId);
            foreach ($alts as $alt) {
                $net = $this->accountNet($cid, (int) $alt->id); // dr - cr; liability credit balance => negative
                $creditBalance = -$net;
                if ($creditBalance > 0.005) {
                    $moves[] = [
                        'from_account_id' => (int) $alt->id,
                        'to_account_id' => $outputId,
                        'amount' => $creditBalance,
                        'from_label' => trim($alt->code.' '.$alt->name),
                        'to_label' => 'VAT output preset #'.$outputId,
                        'reason' => 'Consolidate alternate VAT output liability onto preset',
                    ];
                }
            }
        }

        // 3) Consolidate alternate FTA-payable liabilities onto FTA preset (exclude trade AP unless it was a penalty outlier already handled).
        if ($company->default_fta_payable_id) {
            $ftaId = (int) $company->default_fta_payable_id;
            $alts = $this->alternateRoleAccounts($cid, 'fta', $ftaId);
            foreach ($alts as $alt) {
                // Skip generic AP — only move named FTA / Federal Tax leftovers, not whole trade AP.
                if ($this->isGenericTradeAp($alt)) {
                    continue;
                }
                $net = $this->accountNet($cid, (int) $alt->id);
                $creditBalance = -$net;
                if ($creditBalance > 0.005) {
                    $moves[] = [
                        'from_account_id' => (int) $alt->id,
                        'to_account_id' => $ftaId,
                        'amount' => $creditBalance,
                        'from_label' => trim($alt->code.' '.$alt->name),
                        'to_label' => 'FTA payable preset #'.$ftaId,
                        'reason' => 'Consolidate alternate FTA payable onto preset',
                    ];
                }
            }
        }

        // 4) Consolidate alternate VAT penalty expense accounts onto penalty preset (debit balance).
        if ($company->default_vat_penalty_expense_id) {
            $penaltyId = (int) $company->default_vat_penalty_expense_id;
            $alts = $this->alternateRoleAccounts($cid, 'penalty', $penaltyId);
            foreach ($alts as $alt) {
                $net = $this->accountNet($cid, (int) $alt->id);
                if ($net > 0.005) {
                    $moves[] = [
                        'from_account_id' => (int) $alt->id,
                        'to_account_id' => $penaltyId,
                        'amount' => $net,
                        'from_label' => trim($alt->code.' '.$alt->name),
                        'to_label' => 'VAT penalty expense preset #'.$penaltyId,
                        'reason' => 'Consolidate alternate VAT penalty expense onto preset',
                        'expense' => true,
                    ];
                }
            }
        }

        return $moves;
    }

    /**
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function alternateRoleAccounts(int $companyId, string $role, int $presetId)
    {
        $q = DB::table('accounts')
            ->where('company_id', $companyId)
            ->where('id', '!=', $presetId);

        if ($role === 'output') {
            $q->where('account_type', 'LIABILITY')
                ->where(function ($w) {
                    $w->where('code', '2301')
                        ->orWhere('name', 'ilike', '%VAT Tax%')
                        ->orWhere('name', 'ilike', '%Output VAT%')
                        ->orWhere('name', 'ilike', '%Accounts Payable VAT%');
                });
        } elseif ($role === 'fta') {
            $q->where('account_type', 'LIABILITY')
                ->where(function ($w) {
                    $w->where('code', '2108')
                        ->orWhere('name', 'ilike', '%Federal Tax%')
                        ->orWhere(function ($w2) {
                            $w2->where('name', 'ilike', '%FTA%')
                                ->where('name', 'not ilike', '%VAT%');
                        });
                });
        } else { // penalty
            $q->where('account_type', 'EXPENSE')
                ->where(function ($w) {
                    $w->where('code', '4307')
                        ->orWhere('name', 'ilike', '%VAT Penalt%')
                        ->orWhere(function ($w2) {
                            $w2->where('name', 'ilike', '%VAT%')
                                ->where('name', 'ilike', '%Fine%');
                        });
                });
        }

        return $q->get(['id', 'code', 'name', 'account_type']);
    }

    private function isGenericTradeAp(object $account): bool
    {
        $name = (string) $account->name;
        if (stripos($name, 'VAT') !== false || stripos($name, 'Federal Tax') !== false || stripos($name, 'FTA') !== false) {
            return false;
        }

        return stripos($name, 'Accounts Payable') !== false
            || in_array((string) $account->code, ['2100', '2000'], true);
    }

    private function accountNet(int $companyId, int $accountId): float
    {
        $row = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $companyId)
            ->where('je.is_deleted', false)
            ->where('je.status', 'POSTED')
            ->where('jl.account_id', $accountId)
            ->selectRaw('COALESCE(SUM(jl.debit_amount),0) as dr, COALESCE(SUM(jl.credit_amount),0) as cr')
            ->first();

        return (float) $row->dr - (float) $row->cr;
    }

    /**
     * @param  array<string, mixed>  $move
     * @return array{je_id:int, entry_number:string}
     */
    private function postReclass(int $companyId, string $date, array $move): array
    {
        $amount = round((float) $move['amount'], 2);
        $fromId = (int) $move['from_account_id'];
        $toId = (int) $move['to_account_id'];
        $isExpense = !empty($move['expense']);

        return DB::transaction(function () use ($companyId, $date, $amount, $fromId, $toId, $isExpense, $move) {
            $period = DB::table('accounting_periods')
                ->where('company_id', $companyId)
                ->whereDate('start_date', '<=', $date)
                ->whereDate('end_date', '>=', $date)
                ->first();

            $year = date('Y', strtotime($date));
            $count = DB::table('journal_entries')->where('company_id', $companyId)->whereYear('entry_date', $year)->count() + 1;
            $jeNumber = 'JE-'.$year.'-'.str_pad((string) $count, 5, '0', STR_PAD_LEFT);

            $desc = 'VAT preset reclass: '.$move['reason'];

            $jeId = DB::table('journal_entries')->insertGetId([
                'company_id' => $companyId,
                'period_id' => $period?->id,
                'entry_number' => $jeNumber,
                'entry_date' => $date,
                'journal_type' => 'GENERAL',
                'status' => 'POSTED',
                'description' => $desc,
                'reference' => 'VAT-PRESET-RECLASS',
                'total_debit' => $amount,
                'total_credit' => $amount,
                'currency_code' => 'AED',
                'exchange_rate' => 1.0,
                'is_reversal' => false,
                'is_recurring' => false,
                'is_deleted' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($isExpense) {
                // Move debit balance from old expense to preset expense:
                // Dr preset, Cr old.
                $lines = [
                    [$toId, $amount, 0, 'To VAT penalty expense preset'],
                    [$fromId, 0, $amount, 'From alternate VAT penalty expense'],
                ];
            } else {
                // Move credit balance from old liability to preset liability:
                // Dr old (clear), Cr preset (park).
                $lines = [
                    [$fromId, $amount, 0, 'Clear alternate/outlier liability'],
                    [$toId, 0, $amount, 'To VAT role preset'],
                ];
            }

            $n = 1;
            foreach ($lines as [$accountId, $dr, $cr, $lineDesc]) {
                DB::table('journal_lines')->insert([
                    'journal_entry_id' => $jeId,
                    'company_id' => $companyId,
                    'account_id' => $accountId,
                    'line_number' => $n++,
                    'description' => $lineDesc,
                    'debit_amount' => $dr,
                    'credit_amount' => $cr,
                    'currency_code' => 'AED',
                    'exchange_rate' => 1.0,
                    'is_reconciled' => false,
                ]);
            }

            return ['je_id' => $jeId, 'entry_number' => $jeNumber];
        });
    }
}
