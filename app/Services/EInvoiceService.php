<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Provider-agnostic e-invoicing service.
 * Adding a new ASP: implement a driver method (e.g. submitViaNewProvider())
 * and register it in the driver dispatch below. InvoiceController doesn't change.
 */
class EInvoiceService
{
    private ?string $lastContactError = null;

    public function submitInvoice(int $invoiceId, int $companyId): void
    {
        $company = DB::table('companies')->find($companyId);

        if (!$company || !$company->einvoicing_enabled) {
            return;
        }

        $provider = $company->einvoicing_provider ?? 'wafeq';
        $apiKey   = $this->decryptKey($company->einvoicing_api_key);

        if (!$apiKey) {
            $this->markFailed($invoiceId, 'E-invoicing API key not configured.');
            return;
        }

        match ($provider) {
            'wafeq'  => $this->submitViaWafeq($invoiceId, $companyId, $company, $apiKey),
            'azdan'  => $this->submitViaAzdan($invoiceId, $company, $apiKey),
            'fynamics' => (new FynamicsDriver())->submit($invoiceId, $company, $apiKey),
            default  => $this->markFailed($invoiceId, "Unknown provider: {$provider}"),
        };
    }

    // ─── Azdan (Peppol) Driver ───────────────────────────────────────────────

    private const AZDAN_API = '/api/v1/integrations/peppol';

    private const EMIRATE_CODES = [
        'abu dhabi' => 'AUH', 'dubai' => 'DXB', 'sharjah' => 'SHJ', 'ajman' => 'AJM',
        'umm al quwain' => 'UAQ', 'umm al-quwain' => 'UAQ', 'ras al khaimah' => 'RAK',
        'ras al-khaimah' => 'RAK', 'fujairah' => 'FUJ',
    ];

    /** Network + base URL. Pinned to Azdan's test environment unless production is explicitly allowed in .env. */
    private function azdanTarget(): array
    {
        $env = config('einvoicing.azdan.environment', 'test') === 'production' ? 'production' : 'test';

        if ($env === 'production' && !config('einvoicing.azdan.allow_production')) {
            throw new \RuntimeException('Azdan production sending is disabled (AZDAN_ALLOW_PRODUCTION is not set).');
        }

        return [$env, rtrim(config("einvoicing.azdan.base_urls.{$env}"), '/')];
    }

    private function submitViaAzdan(int $invoiceId, object $company, string $apiKey): void
    {
        try {
            [$env, $baseUrl] = $this->azdanTarget();
        } catch (\RuntimeException $e) {
            $this->markFailed($invoiceId, $e->getMessage());
            return;
        }

        $invoice = DB::table('invoices')
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.id', $invoiceId)
            ->select('invoices.*',
                'customers.peppol_id as customer_peppol_id',
                'customers.trn as customer_master_trn',
                'customers.address_line1 as c_address1', 'customers.address_line2 as c_address2',
                'customers.city as c_city', 'customers.emirate as c_emirate',
                'customers.po_box as c_po_box', 'customers.country as c_country')
            ->first();

        if (!$invoice) {
            $this->markFailed($invoiceId, 'Invoice not found.');
            return;
        }

        $lines = DB::table('invoice_lines')->where('invoice_id', $invoiceId)->orderBy('line_number')->get();

        $missing = [];
        $body    = $this->buildAzdanBody($company, $invoice, $lines, $env, $missing);

        if ($missing) {
            $this->markFailed($invoiceId, 'Missing e-invoice data: ' . implode('; ', $missing));
            return;
        }

        $http = Http::withToken($apiKey)->acceptJson()->timeout(30);

        if ($company->einvoicing_validate_only ?? true) {
            $response = $http->post($baseUrl . self::AZDAN_API . '/validate', $body);

            if ($response->successful() && $response->json('valid') === true) {
                DB::table('invoices')->where('id', $invoiceId)->update([
                    'einvoice_status' => 'VALIDATED',
                    'einvoice_error'  => null,
                    'updated_at'      => now(),
                ]);
            } else {
                $this->markFailed($invoiceId, $this->azdanError($response, 'validation'));
            }
            return;
        }

        $response = $http->withHeaders([
            'Idempotency-Key' => mb_substr("bamc-{$company->id}-{$invoiceId}-{$invoice->invoice_number}", 0, 120),
        ])->post($baseUrl . self::AZDAN_API . '/invoices', $body);

        if ($response->successful() && $response->json('transactionId')) {
            DB::table('invoices')->where('id', $invoiceId)->update([
                'einvoice_uuid'         => $response->json('transactionId'),
                'einvoice_status'       => 'SUBMITTED',
                'einvoice_submitted_at' => now(),
                'einvoice_error'        => null,
                'updated_at'            => now(),
            ]);
        } else {
            $this->markFailed($invoiceId, $this->azdanError($response, 'submit'));
        }
    }

    /** Poll the company's provider for the delivery status of a submitted invoice. */
    public function refreshStatus(int $invoiceId, int $companyId): string
    {
        $company = DB::table('companies')->find($companyId);

        if (($company->einvoicing_provider ?? '') !== 'fynamics') {
            return $this->refreshAzdanStatus($invoiceId, $companyId);
        }

        $invoice = DB::table('invoices')->where('id', $invoiceId)->where('company_id', $companyId)->first();
        if (!$invoice || !$invoice->einvoice_uuid) {
            return 'Nothing to refresh: this invoice has not been submitted to Fynamics.';
        }

        $apiKey = $this->decryptKey($company->einvoicing_api_key);

        return $apiKey ? (new FynamicsDriver())->refresh($invoice, $apiKey) : 'E-invoicing API key not configured.';
    }

    /** Poll Azdan for the delivery status of a submitted invoice. Returns a short message for the UI. */
    public function refreshAzdanStatus(int $invoiceId, int $companyId): string
    {
        $company = DB::table('companies')->find($companyId);
        $invoice = DB::table('invoices')->where('id', $invoiceId)->where('company_id', $companyId)->first();

        if (!$company || !$invoice || !$invoice->einvoice_uuid) {
            return 'Nothing to refresh: this invoice has not been submitted to Azdan.';
        }

        $apiKey = $this->decryptKey($company->einvoicing_api_key);
        if (!$apiKey) {
            return 'E-invoicing API key not configured.';
        }

        try {
            [, $baseUrl] = $this->azdanTarget();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        $response = Http::withToken($apiKey)->acceptJson()->timeout(30)
            ->get($baseUrl . self::AZDAN_API . '/transactions/' . $invoice->einvoice_uuid);

        if (!$response->successful()) {
            return $this->azdanError($response, 'status check');
        }

        $remote = strtolower((string) ($response->json('status') ?? $response->json('transaction.status') ?? ''));

        if ($remote === 'delivered') {
            DB::table('invoices')->where('id', $invoiceId)->update([
                'einvoice_status' => 'DELIVERED', 'einvoice_error' => null, 'updated_at' => now(),
            ]);
        } elseif ($remote === 'failed') {
            $reason = $response->json('failureReason') ?? $response->json('error.message') ?? mb_substr($response->body(), 0, 1000);
            $this->markFailed($invoiceId, 'Azdan: ' . (is_string($reason) ? $reason : json_encode($reason)));
        }

        return 'Azdan status: ' . ($remote ?: 'unknown');
    }

    private function buildAzdanBody(object $company, object $invoice, $lines, string $env, array &$missing): array
    {
        $fmt = fn ($n, int $dp = 2) => number_format((float) $n, $dp, '.', '');

        if (($invoice->invoice_type ?? 'TAX_INVOICE') !== 'TAX_INVOICE') {
            $missing[] = "document type {$invoice->invoice_type} is not supported yet (tax invoices only)";
        }
        if (($invoice->currency_code ?? 'AED') !== 'AED') {
            $missing[] = 'foreign-currency invoices are not supported yet';
        }
        if ($lines->isEmpty()) {
            $missing[] = 'invoice has no lines';
        }

        $senderPeppol   = trim((string) ($company->peppol_id ?? ''));
        $authority      = $company->legal_reg_authority_name ?? null;
        $receiverPeppol = trim((string) $invoice->customer_peppol_id);
        foreach (['Company Peppol ID' => $senderPeppol, 'Customer Peppol ID' => $receiverPeppol] as $label => $value) {
            if (!preg_match('/^\d{4}:\S+$/', $value)) {
                $missing[] = "{$label} (format 0235:1234567890)";
            }
        }
        [$sScheme, $sId] = array_pad(explode(':', $senderPeppol, 2), 2, '');
        [$rScheme, $rId] = array_pad(explode(':', $receiverPeppol, 2), 2, '');

        // The seller TRN is left out on purpose: Azdan fills in the FTA-verified one, and refuses a mismatch.
        $buyerTrn  = $invoice->customer_trn ?: $invoice->customer_master_trn;
        $regId     = $invoice->seller_legal_reg_id ?: $company->trade_license_no;
        $regType   = $invoice->seller_legal_reg_type ?: $company->seller_legal_reg_type;
        foreach ([
            'Customer TRN'                    => $buyerTrn,
            'Company trade licence number'    => $regId,
            'Company licence type'            => $regType,
            'Company registration authority'  => $authority,
        ] as $label => $value) {
            if (!$value) $missing[] = $label;
        }

        // Bank transfer (30) must name the account being paid into (PINT-AE rule ibr-192-ae).
        if (($invoice->payment_means_code ?: '30') === '30' && !trim((string) $company->bank_iban)) {
            $missing[] = 'Company bank IBAN (Settings > Company > Banking Details; required for bank-transfer invoices)';
        }

        $supplier = [
            'name'                           => $company->name,
            'schemeId'                       => $sScheme,
            'peppolId'                       => $sId,
            'legalRegistrationId'            => $regId,
            'legalRegistrationType'          => $regType,
            'legalRegistrationAuthorityName' => $authority,
            'address'                        => $this->azdanAddress(
                $company->address_line1, $company->address_line2, $company->city,
                $company->po_box, $company->emirate, $company->country, 'Company', $missing),
        ];
        $customer = [
            'name'     => $invoice->customer_name,
            'schemeId' => $rScheme,
            'peppolId' => $rId,
            'taxId'    => $buyerTrn,
            'address'  => $this->azdanAddress(
                $invoice->c_address1, $invoice->c_address2, $invoice->c_city,
                $invoice->c_po_box, $invoice->c_emirate, $invoice->c_country, 'Customer', $missing),
        ];

        $docLines = [];
        $groups   = [];
        $net = $vat = 0.0;

        foreach ($lines as $i => $l) {
            $qty      = (float) $l->quantity ?: 1.0;
            $lineNet  = (float) $l->line_amount;
            $lineVat  = (float) $l->vat_amount;
            $category = $l->tax_category_code ?: 'S';
            $rate     = (float) $l->vat_rate;

            $price = ['priceAmount' => $fmt($l->unit_price, 4)];
            if ((float) $l->discount_amount > 0) {
                $price = ['priceAmount' => $fmt($lineNet / $qty, 4), 'grossPriceAmount' => $fmt($l->unit_price, 4)];
            }

            $tax = ['category' => $category];
            if ($category === 'S' || $category === 'Z') {
                $tax['rate'] = rtrim(rtrim($fmt($rate, 2), '0'), '.') ?: '0';
            }
            if ($category === 'E' && $l->tax_exemption_reason) {
                $tax['exemptionReasonCode'] = $l->tax_exemption_reason;
            }

            $docLines[] = [
                'id'                  => (string) ($l->line_number ?: $i + 1),
                'quantity'            => rtrim(rtrim($fmt($qty, 4), '0'), '.'),
                'unitCode'            => $this->azdanUnitCode($l->unit_of_measure),
                'lineExtensionAmount' => $fmt($lineNet),
                'price'               => $price,
                'item'                => ['name' => mb_substr($l->description, 0, 100), 'description' => $l->description],
                'tax'                 => $tax,
            ];

            $key = $category . '|' . ($category === 'S' || $category === 'Z' ? $fmt($rate, 2) : '');
            $groups[$key]['category'] = $category;
            $groups[$key]['percent']  = ($category === 'S' || $category === 'Z') ? $fmt($rate, 2) : null;
            $groups[$key]['taxable']  = ($groups[$key]['taxable'] ?? 0) + $lineNet;
            $groups[$key]['tax']      = ($groups[$key]['tax'] ?? 0) + $lineVat;

            $net += $lineNet;
            $vat += $lineVat;
        }

        $subtotals = [];
        foreach ($groups as $g) {
            $row = ['category' => $g['category'], 'taxableAmount' => $fmt($g['taxable']), 'taxAmount' => $fmt($g['tax'])];
            if ($g['percent'] !== null) $row['percent'] = $g['percent'];
            $subtotals[] = $row;
        }

        $flags = preg_match('/^[01]{8}$/', (string) $invoice->transaction_type_flags) ? $invoice->transaction_type_flags : '00000000';

        $payload = [
            'invoiceKind'             => 'tax',
            'invoiceNumber'           => $invoice->invoice_number,
            'issueDate'               => substr((string) $invoice->invoice_date, 0, 10),
            'currency'                => 'AED',
            'transactionTypeCode'     => $flags,
            'paymentMeansCode'        => $invoice->payment_means_code ?: '30',
            'supplier'                => $supplier,
            'customer'                => $customer,
            'lines'                   => $docLines,
            'taxTotal'                => ['taxAmount' => $fmt($vat), 'taxSubtotals' => $subtotals],
            'legalMonetaryTotal'      => [
                'lineExtensionAmount' => $fmt($net),
                'taxExclusiveAmount'  => $fmt($net),
                'taxInclusiveAmount'  => $fmt($net + $vat),
                'payableAmount'       => $fmt($net + $vat),
            ],
        ];
        if ($invoice->due_date) $payload['dueDate'] = substr((string) $invoice->due_date, 0, 10);
        if ($invoice->notes)    $payload['note']    = mb_substr($invoice->notes, 0, 500);
        if ($company->bank_iban) $payload['paymentAccountId'] = preg_replace('/\s+/', '', $company->bank_iban);

        return [
            'inputType'        => 'json',
            'environment'      => $env,
            'documentType'     => 'invoice',
            'senderPeppolId'   => $senderPeppol,
            'receiverPeppolId' => $receiverPeppol,
            'payload'          => $payload,
        ];
    }

    /** Our free-text units to UN/ECE Rec 20 codes; unknown values pass through for the validator to judge. */
    private function azdanUnitCode(?string $unit): string
    {
        $u = strtoupper(trim((string) $unit));

        return match ($u) {
            ''                                              => 'EA',
            'PCE', 'PC', 'PCS', 'PIECE', 'PIECES', 'UNIT', 'NOS', 'NO' => 'H87',
            'KG', 'KGS'                                     => 'KGM',
            'G', 'GM', 'GRAM'                               => 'GRM',
            'L', 'LTR', 'LITRE', 'LITER'                    => 'LTR',
            'M', 'MTR', 'METER', 'METRE'                    => 'MTR',
            'HR', 'HRS', 'HOUR', 'HOURS'                    => 'HUR',
            'MONTH', 'MONTHS'                               => 'MON',
            default                                         => $u,
        };
    }

    private function azdanAddress(?string $l1, ?string $l2, ?string $city, ?string $postal, ?string $emirate, ?string $country, string $who, array &$missing): array
    {
        $code = self::EMIRATE_CODES[strtolower(trim((string) $emirate))] ?? null;
        if (!$code)         $missing[] = "{$who} emirate";
        if (!$l1)           $missing[] = "{$who} address line 1";
        if (!$city)         $missing[] = "{$who} city";

        $c = strtoupper(trim((string) $country));
        $countryCode = strlen($c) === 2 ? $c : (in_array($c, ['', 'UAE', 'UNITED ARAB EMIRATES'], true) ? 'AE' : null);
        if (!$countryCode)  $missing[] = "{$who} country (use a 2-letter code)";

        $addr = [
            'streetName'       => $l1,
            'cityName'         => $city,
            'postalZone'       => $postal ?: '00000',
            'countrySubentity' => $code,
            'countryCode'      => $countryCode,
        ];
        if ($l2) $addr['additionalStreetName'] = $l2;

        return $addr;
    }

    private function azdanError($response, string $stage): string
    {
        $err   = $response->json('error') ?? [];
        $parts = ["Azdan {$stage} failed ({$response->status()})"];

        if (!empty($err['code']))    $parts[] = $err['code'];
        if (!empty($err['message'])) $parts[] = $err['message'];

        $findings = $err['details'] ?? $err['issues'] ?? [];
        if (is_array($findings)) {
            foreach (array_slice($findings, 0, 8) as $f) {
                if (is_array($f)) {
                    $parts[] = trim(($f['code'] ?? $f['path'] ?? '') . ' ' . ($f['message'] ?? '') . (isset($f['xpath']) ? " [{$f['xpath']}]" : ''));
                }
            }
        }
        if (count($parts) === 1) $parts[] = mb_substr($response->body(), 0, 500);

        return mb_substr(implode(' | ', $parts), 0, 2000);
    }

    // ─── Wafeq Driver ────────────────────────────────────────────────────────

    private function submitViaWafeq(int $invoiceId, int $companyId, object $company, string $apiKey): void
    {
        $invoice = DB::table('invoices')
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.id', $invoiceId)
            ->select('invoices.*', 'customers.name as customer_name', 'customers.email as customer_email',
                     'customers.phone as customer_phone',
                     DB::raw("CONCAT_WS(', ', customers.address_line1, customers.address_line2, customers.city) as customer_address"),
                     'customers.trn as customer_trn')
            ->first();

        if (!$invoice) {
            $this->markFailed($invoiceId, 'Invoice not found.');
            return;
        }

        $lines = DB::table('invoice_lines')
            ->leftJoin('accounts', 'accounts.id', '=', 'invoice_lines.account_id')
            ->where('invoice_lines.invoice_id', $invoiceId)
            ->select('invoice_lines.*', 'accounts.name as account_name', 'accounts.code as account_code')
            ->get();

        // Ensure contact exists in Wafeq
        $contactId = $this->ensureWafeqContact($invoice, $apiKey);
        if (!$contactId) {
            $this->markFailed($invoiceId, $this->lastContactError ?? 'Failed to create/find contact in Wafeq.');
            return;
        }

        $wafeqAccountId = $company->einvoicing_revenue_account_id ?? null;
        $wafeqVatId     = $this->getWafeqVatId($apiKey);

        // Build line items
        $lineItems = [];
        foreach ($lines as $line) {
            $item = [
                'description' => $line->description,
                'quantity'    => (float) $line->quantity,
                'unit_amount' => (float) $line->unit_price,
            ];
            if ($wafeqAccountId) {
                $item['account'] = $wafeqAccountId;
            }
            if ($wafeqVatId && (float) $line->vat_amount > 0) {
                $item['tax_rate'] = $wafeqVatId;
            }
            $lineItems[] = $item;
        }

        $payload = [
            'contact'           => $contactId,
            'currency'          => 'AED',
            'invoice_date'      => $invoice->invoice_date,
            'invoice_due_date'  => $invoice->due_date ?? $invoice->invoice_date,
            'invoice_number'    => $invoice->invoice_number,
            'status'            => 'SENT',
            'tax_amount_type'   => 'TAX_EXCLUSIVE',
            'line_items'        => $lineItems,
            'external_id'       => (string) $invoiceId,
            'notes'             => $invoice->notes ?? '',
        ];

        $idempotencyKey = Str::uuid()->toString();

        $response = Http::withHeaders([
            'Authorization'         => 'Api-Key ' . $apiKey,
            'Content-Type'          => 'application/json',
            'X-Wafeq-Idempotency-Key' => $idempotencyKey,
        ])->post('https://api.wafeq.com/v1/invoices/', $payload);

        if ($response->successful()) {
            $data = $response->json();
            $uuid = $data['id'] ?? null;

            // QR code is issued by FTA after they stamp the invoice (not available until mandate is live)
            $qrCode = $data['qr_code'] ?? $data['qr'] ?? $data['qr_image'] ?? null;

            DB::table('invoices')->where('id', $invoiceId)->update([
                'einvoice_uuid'         => $uuid,
                'einvoice_qr_code'      => $qrCode,
                'einvoice_status'       => 'SUBMITTED',
                'einvoice_submitted_at' => now(),
                'einvoice_error'        => null,
                'updated_at'            => now(),
            ]);
        } else {
            $body = $response->body();
            $this->markFailed($invoiceId, "Wafeq API error ({$response->status()}): {$body}");
        }
    }

    private function getWafeqVatId(string $apiKey): ?string
    {
        $res = Http::withHeaders(['Authorization' => 'Api-Key ' . $apiKey])
            ->get('https://api.wafeq.com/v1/tax-rates/', ['limit' => 50]);

        if (!$res->successful()) {
            $res = Http::withHeaders(['Authorization' => 'Api-Key ' . $apiKey])
                ->get('https://api.wafeq.com/v1/taxes/', ['limit' => 50]);
        }

        if ($res->successful()) {
            $results = $res->json('results') ?? [];
            // Best match: 5% SALES type (standard output VAT)
            foreach ($results as $tax) {
                $rate = (float) ($tax['rate'] ?? 0);
                $type = $tax['tax_type'] ?? '';
                if (abs($rate - 0.05) < 0.001 && $type === 'SALES') return $tax['id'];
            }
            // Fallback: any 5% tax
            foreach ($results as $tax) {
                $rate = (float) ($tax['rate'] ?? 0);
                if (abs($rate - 0.05) < 0.001) return $tax['id'];
            }
        }
        return null;
    }

    private function ensureWafeqContact(object $invoice, string $apiKey): ?string
    {
        // Try to look up by external_id (customer id stored as external_id when we create)
        $searchRes = Http::withHeaders([
            'Authorization' => 'Api-Key ' . $apiKey,
        ])->get('https://api.wafeq.com/v1/contacts/', [
            'external_id' => 'cust-' . $invoice->customer_id,
        ]);

        if ($searchRes->successful()) {
            $results = $searchRes->json('results') ?? [];
            if (!empty($results)) {
                return $results[0]['id'];
            }
        }

        // Create new contact
        $payload = [
            'name'        => $invoice->customer_name,
            'external_id' => 'cust-' . $invoice->customer_id,
        ];
        if ($invoice->customer_email) $payload['email']      = $invoice->customer_email;
        if ($invoice->customer_phone) $payload['phone']      = $invoice->customer_phone;
        if ($invoice->customer_address) $payload['address']  = $invoice->customer_address;
        if ($invoice->customer_trn)   $payload['tax_number'] = $invoice->customer_trn;

        $createRes = Http::withHeaders([
            'Authorization' => 'Api-Key ' . $apiKey,
            'Content-Type'  => 'application/json',
        ])->post('https://api.wafeq.com/v1/contacts/', $payload);

        if ($createRes->successful()) {
            return $createRes->json('id');
        }

        // Store exact Wafeq error so we can debug
        $this->lastContactError = "Contact create failed ({$createRes->status()}): " . $createRes->body();
        return null;
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    public function testConnection(string $apiKey, string $provider = 'wafeq'): array
    {
        if ($provider === 'fynamics') {
            return (new FynamicsDriver())->testConnection($apiKey);
        }

        if ($provider === 'azdan') {
            try {
                [$env, $baseUrl] = $this->azdanTarget();
                $res = Http::withToken($apiKey)->acceptJson()->timeout(20)->get($baseUrl . self::AZDAN_API . '/key');

                if ($res->successful()) {
                    return ['success' => true, 'message' => "Connected to Azdan ({$env} environment)."];
                }
                return ['success' => false, 'message' => $this->azdanError($res, "connection test on the {$env} environment")];
            } catch (\Exception $e) {
                return ['success' => false, 'message' => $e->getMessage()];
            }
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Api-Key ' . $apiKey,
            ])->get('https://api.wafeq.com/v1/contacts/', ['limit' => 1]);

            if ($response->successful()) {
                return ['success' => true, 'message' => 'Connection successful.'];
            }
            return ['success' => false, 'message' => 'API returned ' . $response->status() . ': ' . $response->body()];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function markFailed(int $invoiceId, string $error): void
    {
        DB::table('invoices')->where('id', $invoiceId)->update([
            'einvoice_status' => 'FAILED',
            'einvoice_error'  => $error,
            'updated_at'      => now(),
        ]);
    }

    public function encryptKey(string $key): string
    {
        return encrypt($key);
    }

    private function decryptKey(?string $encrypted): ?string
    {
        if (!$encrypted) return null;
        try {
            return decrypt($encrypted);
        } catch (\Exception $e) {
            return null;
        }
    }
}
