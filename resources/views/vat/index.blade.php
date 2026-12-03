@extends('layouts.app')

@section('title', 'VAT Returns')

@section('content')

@php
    $cycleLabel = match((int)($company->vat_quarter_start_month ?? 1)) {
        2 => 'Cycle 2 (Feb/May/Aug/Nov)',
        3 => 'Cycle 3 (Mar/Jun/Sep/Dec)',
        default => 'Cycle 1 (Jan/Apr/Jul/Oct)',
    };
@endphp

<!-- Current Period Banner -->
<div class="mb-5 rounded-lg border overflow-hidden {{ $daysUntilDue < 0 ? 'border-red-200 bg-red-50' : ($daysUntilDue <= 14 ? 'border-yellow-200 bg-yellow-50' : 'border-blue-100 bg-blue-50') }}">
    <div class="px-5 py-3 border-b {{ $daysUntilDue < 0 ? 'border-red-200 bg-red-100' : ($daysUntilDue <= 14 ? 'border-yellow-200 bg-yellow-100' : 'border-blue-100 bg-blue-100') }} flex items-center justify-between">
        <div class="flex items-center gap-3">
            <span class="font-semibold text-sm {{ $daysUntilDue < 0 ? 'text-red-800' : 'text-blue-800' }}">
                Current VAT Period - {{ $currentPeriod['label'] }}
            </span>
            <span class="text-xs text-gray-500">{{ $cycleLabel }}</span>
        </div>
        <div class="flex items-center gap-3">
            @if($daysUntilDue < 0)
                <span class="text-xs font-semibold text-red-700 bg-red-200 px-2 py-0.5 rounded-full">⚠️ Due date passed {{ abs($daysUntilDue) }} days ago</span>
            @elseif($daysUntilDue <= 14)
                <span class="text-xs font-semibold text-yellow-700 bg-yellow-200 px-2 py-0.5 rounded-full">⏰ Due in {{ $daysUntilDue }} days</span>
            @else
                <span class="text-xs text-blue-600 bg-blue-200 px-2 py-0.5 rounded-full">Due in {{ $daysUntilDue }} days</span>
            @endif
            <span class="text-xs text-gray-500">Deadline: {{ \Carbon\Carbon::parse($currentPeriod['due'])->format('d M Y') }}</span>
        </div>
    </div>
    <div class="px-5 py-4 grid grid-cols-4 gap-6">
        <div>
            <p class="text-xs text-gray-500 mb-1">Output VAT (Collected)</p>
            <p class="text-xl font-bold text-blue-800">AED {{ number_format($currentVAT['outputVatAmount'], 2) }}</p>
            <p class="text-xs text-gray-400 mt-0.5">From {{ number_format($currentVAT['standardSales'], 2) }} in sales</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 mb-1">Input VAT (Recoverable)</p>
            <p class="text-xl font-bold text-orange-700">AED {{ number_format($currentVAT['inputVatAmount'], 2) }}</p>
            <p class="text-xs text-gray-400 mt-0.5">From {{ number_format($currentVAT['standardPurchases'], 2) }} in purchases</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 mb-1">Net VAT Due</p>
            <p class="text-xl font-bold {{ $currentVAT['netVat'] > 0 ? 'text-red-700' : 'text-green-700' }}">
                AED {{ number_format(abs($currentVAT['netVat']), 2) }}
                @if($currentVAT['netVat'] < 0) <span class="text-sm font-normal">(refund)</span>@endif
            </p>
            <p class="text-xs text-gray-400 mt-0.5">As of today - final at period close</p>
        </div>
        <div class="flex flex-col justify-center">
            @if($currentReturn)
                <a href="/vat/{{ $currentReturn->id }}" class="text-sm text-center bg-gray-700 text-white px-4 py-2 rounded hover:bg-gray-800">
                    View Filed Return →
                </a>
                <p class="text-xs text-center text-gray-400 mt-1">Return {{ $currentReturn->return_number }} ({{ ucfirst(strtolower($currentReturn->status)) }})</p>
            @else
                @php $periodEnded = now()->toDateString() > $currentPeriod['to']; @endphp
                @if($periodEnded)
                    @operate
                    <a href="/vat/create?date_from={{ $currentPeriod['from'] }}&date_to={{ $currentPeriod['to'] }}"
                        class="text-sm text-center bg-green-700 text-white px-4 py-2 rounded hover:bg-green-800">
                        ➕ File Return for This Period
                    </a>
                    @endoperate
                    <p class="text-xs text-center text-gray-400 mt-1">No return filed yet</p>
                @else
                    <span class="text-sm text-center bg-gray-100 text-gray-400 px-4 py-2 rounded cursor-not-allowed block">
                        ➕ File Return for This Period
                    </span>
                    <p class="text-xs text-center text-gray-400 mt-1">Available after {{ \Carbon\Carbon::parse($currentPeriod['to'])->format('d M Y') }}</p>
                @endif
            @endif
        </div>
    </div>
</div>

<!-- Previous Period Quick Check -->
@php
    $prevReturn = $returns->where('period_from', $prevPeriod['from'])->first();
    $prevDaysAgo = (int) now()->diffInDays(\Carbon\Carbon::parse($prevPeriod['due']), false);
@endphp
<div class="mb-5 bg-white rounded-lg border border-gray-200 px-5 py-3 flex items-center justify-between">
    <div>
        <p class="text-xs text-gray-400 mb-0.5">Previous Period</p>
        <p class="text-sm font-medium text-gray-700">{{ $prevPeriod['label'] }}</p>
        <p class="text-xs text-gray-400">Due: {{ \Carbon\Carbon::parse($prevPeriod['due'])->format('d M Y') }}</p>
    </div>
    @if($prevReturn)
        <div class="text-center">
            <p class="text-xs text-gray-400 mb-1">Net Payable</p>
            <p class="font-bold {{ $prevReturn->box13_net_payable > 0 ? 'text-red-600' : 'text-green-600' }}">
                AED {{ number_format($prevReturn->box13_net_payable, 2) }}
            </p>
        </div>
        <div class="text-center">
            <p class="text-xs text-gray-400 mb-1">Amount Paid</p>
            <p class="font-bold {{ $prevReturn->amount_paid > 0 ? 'text-green-600' : 'text-gray-400' }}">
                AED {{ number_format($prevReturn->amount_paid ?? 0, 2) }}
            </p>
        </div>
        @php $prevBalance = ($prevReturn->box13_net_payable ?? 0) - ($prevReturn->amount_paid ?? 0); @endphp
        <div class="text-center">
            <p class="text-xs text-gray-400 mb-1">Balance</p>
            <p class="font-bold {{ abs($prevBalance) < 0.01 ? 'text-green-600' : 'text-red-600' }}">
                {{ abs($prevBalance) < 0.01 ? '✅ Settled' : 'AED ' . number_format($prevBalance, 2) . ' outstanding' }}
            </p>
        </div>
        <a href="/vat/{{ $prevReturn->id }}" class="text-xs text-blue-500 hover:text-blue-700">View Return →</a>
    @else
        <span class="text-xs text-red-500 font-medium bg-red-50 px-3 py-1.5 rounded-full">⚠️ No return filed for this period</span>
        @operate
        <a href="/vat/create?date_from={{ $prevPeriod['from'] }}&date_to={{ $prevPeriod['to'] }}"
            class="text-sm bg-red-700 text-white px-4 py-2 rounded hover:bg-red-800">File Now</a>
        @endoperate
    @endif
</div>

@php
    // Count periods with outstanding balances. Filed returns are authoritative; unfiled periods
    // show GL estimates and are excluded so the banner shows only confirmed liabilities.
    $pendingReturnEntries = collect($history)->filter(fn($q) => isset($q['vatReturn']) && $q['vatReturn'] && $q['balance'] > 0.01);
    $totalPendingReturns  = $pendingReturnEntries->sum('balance');
    $pendingReturnCount   = $pendingReturnEntries->count();
@endphp

@if(($totalPendingPenalties ?? 0) > 0 || $totalPendingReturns > 0 || ($surplusBalance ?? 0) > 0.01)
<div class="mb-5 flex gap-4">
    @if(($totalPendingPenalties ?? 0) > 0)
    <div class="flex-1 bg-orange-50 rounded-lg border border-orange-200 px-5 py-4">
        <p class="text-xs text-orange-600 font-semibold uppercase tracking-wide mb-1">⚠️ FTA Penalties Outstanding</p>
        <p class="text-2xl font-bold text-orange-700">AED {{ number_format($totalPendingPenalties, 2) }}</p>
        <p class="text-xs text-orange-500 mt-1">{{ $pendingPenaltyBills->count() }} unpaid penalty bill(s) — enter amount in Penalties field when recording a VAT payment</p>
    </div>
    @endif

    @if($totalPendingReturns > 0)
    <div class="flex-1 bg-red-50 rounded-lg border border-red-200 px-5 py-4">
        <p class="text-xs text-red-600 font-semibold uppercase tracking-wide mb-1">⏳ VAT Returns Pending Payment</p>
        <p class="text-2xl font-bold text-red-700">AED {{ number_format($totalPendingReturns, 2) }}</p>
        <p class="text-xs text-red-500 mt-1">{{ $pendingReturnCount }} filed return(s) with outstanding balance</p>
    </div>
    @endif

    @if(($surplusBalance ?? 0) > 0.01)
    <div class="flex-1 bg-green-50 rounded-lg border border-green-200 px-5 py-4">
        <p class="text-xs text-green-700 font-semibold uppercase tracking-wide mb-1">✅ VAT Surplus Available</p>
        <p class="text-2xl font-bold text-green-700">AED {{ number_format($surplusBalance, 2) }}</p>
        <p class="text-xs text-green-600 mt-1">Accumulated credit from refund quarters, net of amounts already offset. Select "VAT Tax Surplus" when paying a return.</p>
    </div>
    @endif
</div>
@endif

<!-- Historical Quarters -->
<div class="mb-3 flex items-center justify-between">
    <p class="text-sm text-gray-500">All VAT quarters since registration</p>
    @operate
    <a href="/vat/create" class="bg-green-700 text-white text-sm px-4 py-2 rounded hover:bg-green-800">➕ New VAT Return</a>
    @endoperate
</div>

<div class="bg-white rounded-lg border border-gray-200 overflow-hidden">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-xs text-gray-400 uppercase border-b border-gray-200 bg-gray-50">
                <th class="px-4 py-2 text-left">Period</th>
                <th class="px-4 py-2 text-left">Due Date</th>
                <th class="px-4 py-2 text-right">Sales</th>
                <th class="px-4 py-2 text-right">Output VAT</th>
                <th class="px-4 py-2 text-right">Purchases</th>
                <th class="px-4 py-2 text-right">Input VAT</th>
                <th class="px-4 py-2 text-right">Net VAT</th>
                <th class="px-4 py-2 text-right">Penalties</th>
                <th class="px-4 py-2 text-right">Total Due</th>
                <th class="px-4 py-2 text-right">Paid</th>
                <th class="px-4 py-2 text-right">Balance</th>
                <th class="px-4 py-2 text-center">Return</th>
                <th class="px-4 py-2"></th>
            </tr>
        </thead>
        <tbody>
            @forelse($history as $q)
            @php
                $hasActivity      = $q['sales'] > 0 || $q['purchases'] > 0 || $q['vatReturn'];
                $netDue           = $q['netDue']; // always GL: outputVAT - inputVAT
                $balance          = $q['balance']; // (box13 + penalty_total) - amount_paid
                $r                = $q['vatReturn'];
                $penaltyTotal     = (float) ($q['penaltyTotal'] ?? ($r->penalty_total ?? 0));
                $penaltyPaid      = $q['penaltyPaid'] ?? 0;
                $penaltyOwed      = max(0, $penaltyTotal - $penaltyPaid);
                $totalDue         = $q['netDisplay'] + $penaltyTotal;

                if (!$hasActivity) {
                    $rowClass = 'bg-gray-50 text-gray-400';
                } elseif (abs($balance) < 0.01) {
                    $rowClass = 'hover:bg-green-50';
                } elseif ($netDue > 0 && !$r) {
                    $rowClass = 'bg-red-50 hover:bg-red-100'; // no return filed
                } else {
                    $rowClass = 'hover:bg-gray-50';
                }

                $statusColor = !$r ? 'bg-red-100 text-red-600'
                    : match(strtolower($r->status)) {
                        'paid'      => 'bg-green-100 text-green-700',
                        'submitted' => 'bg-blue-100 text-blue-700',
                        'draft'     => 'bg-yellow-100 text-yellow-700',
                        default     => 'bg-gray-100 text-gray-500',
                    };
                $statusLabel = !$r ? 'Not Filed' : strtoupper($r->status);
            @endphp
            <tr class="border-b border-gray-100 {{ $rowClass }}">
                <td class="px-4 py-2 font-medium text-gray-700 text-xs">{{ $q['label'] }}</td>
                <td class="px-4 py-2 text-xs text-gray-500">{{ \Carbon\Carbon::parse($q['due'])->format('d M Y') }}</td>
                <td class="px-4 py-2 text-right text-xs text-gray-600">
                    {{ $q['sales'] > 0 ? number_format($q['sales'], 2) : '-' }}
                </td>
                <td class="px-4 py-2 text-right text-xs font-medium text-blue-700">
                    {{ $q['outputVAT'] > 0 ? number_format($q['outputVAT'], 2) : '-' }}
                </td>
                <td class="px-4 py-2 text-right text-xs text-gray-600">
                    {{ $q['purchases'] > 0 ? number_format($q['purchases'], 2) : '-' }}
                </td>
                <td class="px-4 py-2 text-right text-xs font-medium text-orange-600">
                    {{ $q['inputVAT'] > 0 ? number_format($q['inputVAT'], 2) : '-' }}
                </td>
                {{-- Net VAT (output - input, GL-computed) --}}
                <td class="px-4 py-2 text-right font-semibold text-xs {{ $q['netDisplay'] > 0 ? 'text-red-600' : ($q['netDisplay'] < 0 ? 'text-green-600' : 'text-gray-400') }}">
                    @if(abs($q['netDisplay']) < 0.01) -
                    @elseif($q['netDisplay'] < 0) ({{ number_format(abs($q['netDisplay']), 2) }})
                    @else {{ number_format($q['netDisplay'], 2) }}
                    @endif
                </td>

                {{-- Penalties column --}}
                <td class="px-4 py-2 text-right text-xs {{ $penaltyTotal > 0 ? 'text-orange-600 font-medium' : 'text-gray-400' }}">
                    @if($penaltyTotal > 0.01)
                        {{ number_format($penaltyTotal, 2) }}
                        @if($penaltyPaid > 0.01 && $penaltyPaid < $penaltyTotal)
                            <br><span class="text-gray-400 text-[10px]">{{ number_format($penaltyPaid, 2) }} paid</span>
                        @elseif($penaltyPaid >= $penaltyTotal - 0.01)
                            <br><span class="text-green-600 text-[10px]">✓ paid</span>
                        @endif
                    @else
                        -
                    @endif
                </td>

                {{-- Total Due (VAT + Penalties) --}}
                <td class="px-4 py-2 text-right font-bold text-xs {{ $totalDue > 0 ? 'text-red-700' : 'text-gray-400' }}">
                    @if($totalDue > 0.01) {{ number_format($totalDue, 2) }}
                    @else -
                    @endif
                </td>
                <td class="px-4 py-2 text-right text-xs text-green-700">
                    @if(($q['amountPaid'] ?? 0) > 0)
                        {{ number_format($q['amountPaid'], 2) }}
                        @if($r?->payment_date)
                            <br><span class="text-gray-400">{{ \Carbon\Carbon::parse($r->payment_date)->format('d M Y') }}</span>
                        @endif
                        @if($r?->payment_source === 'split')
                            <br><span class="text-gray-400 text-[10px]">Bank {{ number_format($r->bank_amount, 2) }} + Surplus {{ number_format($r->surplus_used, 2) }}</span>
                        @elseif($r?->payment_source === 'vat_surplus')
                            <br><span class="text-gray-400 text-[10px]">From VAT Surplus</span>
                        @elseif($r?->payment_source === 'owner_card')
                            <br><span class="text-gray-400 text-[10px]">Owner's Card</span>
                        @endif
                        @if($r?->payment_journal_entry_id)
                            <br><a href="/journals/{{ $r->payment_journal_entry_id }}" class="text-blue-500 hover:text-blue-700">Pay JE →</a>
                        @elseif($r?->journal_entry_id)
                            <br><a href="/journals/{{ $r->journal_entry_id }}" class="text-blue-500 hover:text-blue-700">JE →</a>
                        @endif
                    @else
                        -
                    @endif
                </td>
                @php
                    $carryOut = $q['carryOut'] ?? 0;
                    // Always show the per-period GL balance (netDue - amountPaid).
                    // carryOut is the cumulative outstanding across all periods — used by the surplus tracker only.
                    $displayBalance = $balance;
                @endphp
                <td class="px-4 py-2 text-right font-semibold text-xs">
                    @if(!$hasActivity)
                        @if(($q['carryIn'] ?? 0) < -0.01)
                            <span class="text-green-600">{{ number_format(abs($q['carryIn']), 2) }} surplus b/f</span>
                        @else
                            -
                        @endif
                    @elseif(abs($displayBalance) < 0.01)
                        <span class="text-green-600">✅ Nil</span>
                    @elseif($displayBalance < 0)
                        <span class="text-green-600 bg-green-50 px-1.5 py-0.5 rounded">{{ number_format(abs($displayBalance), 2) }} surplus c/f</span>
                    @else
                        <span class="text-red-600">{{ number_format($displayBalance, 2) }}</span>
                    @endif
                </td>
                <td class="px-4 py-2 text-center">
                    <span class="text-xs px-2 py-0.5 rounded-full {{ $statusColor }}">{{ $statusLabel }}</span>
                </td>
                <td class="px-4 py-2 text-right">
                    <div class="flex items-center gap-1 justify-end">
                        @if($r)
                            <a href="/vat/{{ $r->id }}" class="text-xs text-blue-500 hover:text-blue-700">View</a>
                            @if(strtolower($r->status) !== 'paid' && ($r->box13_net_payable ?? 0) > 0)
                            <button onclick="document.getElementById('pay-modal-{{ $r->id }}').classList.remove('hidden')"
                                class="text-xs text-green-600 hover:text-green-800 border border-green-200 px-2 py-0.5 rounded">
                                Pay
                            </button>
                            @endif
                        @elseif($hasActivity)
                            @operate
                            <a href="/vat/create?date_from={{ $q['from'] }}&date_to={{ $q['to'] }}"
                                class="text-xs text-white bg-red-600 hover:bg-red-700 px-2 py-0.5 rounded">
                                File
                            </a>
                            @endoperate
                        @endif
                    </div>
                </td>
            </tr>

            @if($r && strtolower($r->status) !== 'paid' && ($r->box13_net_payable ?? 0) > 0)
            <tr id="pay-modal-{{ $r->id }}" class="hidden bg-green-50 border-b border-green-100">
                <td colspan="13" class="px-6 py-4">
                    @php
                        $vatBalance  = max(0, (float)$r->box13_net_payable - (float)($r->amount_paid ?? 0));
                        $vatAed      = number_format($vatBalance, 2, '.', '');
                        $penAed      = number_format($penaltyOwed, 2, '.', '');
                        $totalAed    = number_format($vatBalance + $penaltyOwed, 2, '.', '');
                    @endphp
                    <form method="POST" action="/vat/{{ $r->id }}/pay" class="flex flex-wrap items-end gap-4">
                        @csrf

                        {{-- VAT amount display (read-only) --}}
                        <div>
                            <label class="text-xs text-gray-500 block mb-1">VAT Balance (AED)</label>
                            <input type="text" value="{{ $vatAed }}" readonly
                                class="border border-gray-100 bg-gray-50 rounded px-3 py-1.5 text-sm w-32 text-gray-500 cursor-default">
                        </div>

                        {{-- Penalties field (pre-filled from penalty_total) --}}
                        <div>
                            <label class="text-xs text-gray-500 block mb-1">
                                Penalties (AED)
                                @if($penaltyOwed > 0.01)
                                <span class="text-orange-500 font-medium">— {{ number_format($penaltyOwed, 2) }} outstanding</span>
                                @endif
                            </label>
                            <input type="number" name="penalty_amount" step="0.01"
                                id="pay-penalty-{{ $r->id }}"
                                value="{{ $penAed }}"
                                oninput="vatRecalcTotal('{{ $r->id }}', {{ $vatBalance }})"
                                class="border border-gray-200 rounded px-3 py-1.5 text-sm w-32"
                                placeholder="0.00">
                        </div>

                        {{-- Total display --}}
                        <div>
                            <label class="text-xs text-gray-500 block mb-1">Total (AED)</label>
                            <input type="text" id="pay-total-{{ $r->id }}" value="{{ $totalAed }}" readonly
                                class="border border-gray-100 bg-gray-50 rounded px-3 py-1.5 text-sm w-36 text-gray-700 font-semibold cursor-default">
                        </div>

                        {{-- Bank account selector --}}
                        <div id="pay-bank-acct-{{ $r->id }}">
                            <label class="text-xs text-gray-500 block mb-1">Bank Account</label>
                            <select name="bank_account_id" class="border border-gray-200 rounded px-3 py-1.5 text-sm bg-white">
                                @foreach($bankAccounts as $ba)
                                    <option value="{{ $ba->id }}">{{ $ba->name }} ({{ $ba->code }})</option>
                                @endforeach
                            </select>
                        </div>

                        {{-- Payment source --}}
                        <div>
                            <label class="text-xs text-gray-500 block mb-1">Payment Source</label>
                            <select name="payment_source"
                                onchange="vatPaySource('{{ $r->id }}', this.value, {{ $balance }}, 0, {{ max(0, -($q['carryIn'] ?? 0)) }})"
                                class="border border-gray-200 rounded px-3 py-1.5 text-sm bg-white">
                                <option value="bank">Bank Transfer</option>
                                <option value="owner_card">Owner's Card / SCA</option>
                                <option value="vat_surplus">VAT Tax Surplus</option>
                                <option value="split">Split (Bank + Surplus)</option>
                            </select>
                        </div>

                        {{-- Bank / card amount (shown for bank, owner_card, split) --}}
                        <div id="pay-bank-{{ $r->id }}">
                            <label class="text-xs text-gray-500 block mb-1">
                                <span id="pay-bank-lbl-{{ $r->id }}">Bank Amount (AED)</span>
                            </label>
                            <input type="number" name="bank_amount" step="0.01" id="pay-bank-amt-{{ $r->id }}"
                                value="{{ $totalAed }}"
                                class="border border-gray-200 rounded px-3 py-1.5 text-sm w-36">
                        </div>

                        {{-- Surplus amount (hidden by default; shown for vat_surplus, split) --}}
                        <div id="pay-surplus-{{ $r->id }}" class="hidden">
                            @php $rowSurplus = max(0, -($q['carryIn'] ?? 0)); @endphp
                            <label class="text-xs text-gray-500 block mb-1">
                                Surplus Amount (AED)
                                @if($rowSurplus > 0.01)
                                    <span class="ml-1 text-green-600 font-semibold">— {{ number_format($rowSurplus, 2) }} available</span>
                                @endif
                            </label>
                            <input type="number" name="surplus_amount" step="0.01" id="pay-surplus-amt-{{ $r->id }}"
                                value="0" max="{{ $surplusBalance ?? 0 }}"
                                class="border border-gray-200 rounded px-3 py-1.5 text-sm w-36">
                        </div>

                        <div>
                            <label class="text-xs text-gray-500 block mb-1">Payment Date</label>
                            <input type="date" name="payment_date" value="{{ date('Y-m-d') }}"
                                class="border border-gray-200 rounded px-3 py-1.5 text-sm">
                        </div>

                        <button type="submit" class="bg-green-700 text-white text-sm px-4 py-1.5 rounded hover:bg-green-800">Confirm</button>
                        <button type="button" onclick="document.getElementById('pay-modal-{{ $r->id }}').classList.add('hidden')"
                            class="text-sm text-gray-400 px-2 py-1.5">Cancel</button>
                    </form>
                </td>
            </tr>
            @endif

            @empty
            <tr>
                <td colspan="13" class="px-4 py-8 text-center text-gray-400">
                    No historical quarters found. Set your VAT registration date in Company Settings.
                </td>
            </tr>
            @endforelse
        </tbody>
    </table>
</div>

@push('scripts')
<script>
function vatRecalcTotal(id, vatNet) {
    const penEl    = document.getElementById('pay-penalty-' + id);
    const totalEl  = document.getElementById('pay-total-' + id);
    const bankWrap = document.getElementById('pay-bank-' + id);
    const bankEl   = document.getElementById('pay-bank-amt-' + id);
    const penalty  = parseFloat(penEl?.value) || 0;
    const total    = vatNet + penalty;
    if (totalEl) totalEl.value = total.toFixed(2);
    if (bankEl && bankWrap && !bankWrap.classList.contains('hidden')) {
        bankEl.value = total.toFixed(2);
    }
}

function vatPaySource(id, source, net, penalty, availSurplus) {
    const bankWrap    = document.getElementById('pay-bank-' + id);
    const surplusWrap = document.getElementById('pay-surplus-' + id);
    const bankAcctWrap = document.getElementById('pay-bank-acct-' + id);
    const bankAmt     = document.getElementById('pay-bank-amt-' + id);
    const surplusAmt  = document.getElementById('pay-surplus-amt-' + id);
    const bankLbl     = document.getElementById('pay-bank-lbl-' + id);
    const total       = net + (parseFloat(penalty) || 0);
    const avail       = parseFloat(availSurplus) || 0;

    // Show bank account selector only when a bank is involved
    if (bankAcctWrap) {
        const needsBank = (source !== 'vat_surplus');
        bankAcctWrap.classList.toggle('hidden', !needsBank);
    }

    if (source === 'vat_surplus') {
        // Cap surplus at what is actually available; if less than total, force split
        const surplusUse = Math.min(avail, total);
        if (surplusUse < total) {
            // Not enough surplus to cover in full — auto-switch to split
            bankWrap.classList.remove('hidden');
            surplusWrap.classList.remove('hidden');
            bankLbl.textContent = 'Bank Amount (AED)';
            surplusAmt.value = surplusUse.toFixed(2);
            bankAmt.value    = (total - surplusUse).toFixed(2);
            // Update the select to show split
            const sel = document.querySelector('[onchange*="vatPaySource(\'' + id + '\'"]');
            if (sel) sel.value = 'split';
        } else {
            bankWrap.classList.add('hidden');
            surplusWrap.classList.remove('hidden');
            surplusAmt.value = surplusUse.toFixed(2);
            bankAmt.value    = '0';
        }
    } else if (source === 'split') {
        bankWrap.classList.remove('hidden');
        surplusWrap.classList.remove('hidden');
        bankLbl.textContent = 'Bank Amount (AED)';
        const surplusUse = Math.min(avail, total);
        surplusAmt.value = surplusUse.toFixed(2);
        bankAmt.value    = (total - surplusUse).toFixed(2);
    } else {
        bankWrap.classList.remove('hidden');
        surplusWrap.classList.add('hidden');
        bankLbl.textContent = source === 'owner_card' ? "Owner's Card / SCA Amount (AED)" : 'Bank Amount (AED)';
        bankAmt.value    = total.toFixed(2);
        surplusAmt.value = '0';
    }
}
</script>
@endpush

@endsection
