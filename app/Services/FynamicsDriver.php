<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Fynamics (UAE ASP) driver. API: https://sandbox-uae.fynamicstax.com/docs
 *
 * The stored API key is "clientId:clientSecret" (OAuth client credentials).
 * Fynamics answers most errors with HTTP 200, so the body is always checked.
 * Built from the published spec; not yet run against a Fynamics sandbox.
 */
class FynamicsDriver
{
    private const API = '/api/partner';

    private const EMIRATE_CODES = [
        'abu dhabi' => 'AUH', 'dubai' => 'DXB', 'sharjah' => 'SHJ', 'ajman' => 'AJM',
        'umm al quwain' => 'UAQ', 'umm al-quwain' => 'UAQ', 'ras al khaimah' => 'RAK',
        'ras al-khaimah' => 'RAK', 'fujairah' => 'FUJ',
    ];

    /** Predefined endpoints (deemed supply / buyer not on e-invoicing / export): reported to the FTA only. */
    private const PREDEFINED_BUYERS = ['9900000097', '9900000098', '9900000099'];

    public function submit(int $invoiceId, object $company, string $apiKey): void
    {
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
            $this->fail($invoiceId, 'Invoice not found.');
            return;
        }

        $lines   = DB::table('invoice_lines')->where('invoice_id', $invoiceId)->orderBy('line_number')->get();
        $missing = [];
        $body    = $this->buildBody($company, $invoice, $lines, $missing);

        if ($missing) {
            $this->fail($invoiceId, 'Missing e-invoice data: ' . implode('; ', $missing));
            return;
        }

        try {
            [$env, $baseUrl] = $this->target();
            $http = Http::withToken($this->token($baseUrl, $apiKey))->acceptJson()->timeout(30);

            if ($company->einvoicing_validate_only ?? true) {
                $res = $http->post($baseUrl . self::API . '/sales-invoice/pre-validate', $body);

                if ($res->successful() && $res->json('valid') === true) {
                    $this->update($invoiceId, ['einvoice_status' => 'VALIDATED', 'einvoice_error' => null]);
                } else {
                    $this->fail($invoiceId, $this->error($res, 'validation', $res->json('validationResults')));
                }
                return;
            }

            $res = $http->post($baseUrl . self::API . '/sales-invoice/invoice', $body);
        } catch (\Exception $e) {
            $this->fail($invoiceId, 'Fynamics: ' . $e->getMessage());
            return;
        }

        $uuid = $res->json('status') === 'success' ? $res->json('uuid') : null;

        // A duplicate (e.g. a retry after a timeout) returns the existing document: adopt it if it is alive.
        if (!$uuid && in_array($res->json('data.documentStatus'), ['SUCCESS', 'QUEUED'], true)) {
            $uuid = $res->json('data.messageUuid');
        }

        if ($res->successful() && $uuid) {
            $this->update($invoiceId, [
                'einvoice_uuid'         => $uuid,
                'einvoice_status'       => 'SUBMITTED',
                'einvoice_submitted_at' => now(),
                'einvoice_error'        => null,
            ]);
        } else {
            $this->fail($invoiceId, $this->error($res, 'submit', $res->json('from_c2.validationResults')));
        }
    }

    /** Poll the delivery status of a submitted invoice. Returns a short message for the UI. */
    public function refresh(object $invoice, string $apiKey): string
    {
        try {
            [, $baseUrl] = $this->target();
            $res = Http::withToken($this->token($baseUrl, $apiKey))->acceptJson()->timeout(30)
                ->get($baseUrl . self::API . '/sales-invoice/get-document-status/' . $invoice->einvoice_uuid);
        } catch (\Exception $e) {
            return 'Fynamics: ' . $e->getMessage();
        }

        $remote = (string) $res->json('documentStatus');

        if ($remote === 'SUCCESS') {
            $this->update($invoice->id, ['einvoice_status' => 'DELIVERED', 'einvoice_error' => null]);
        } elseif ($remote === 'FAILED') {
            $findings = array_merge(
                (array) $res->json('from_c2.validationResults'),
                (array) $res->json('to_c3.transmissionErrors'),
                (array) $res->json('to_c5.transmissionErrors'),
            );
            $this->fail($invoice->id, $this->error($res, 'delivery', $findings));
        } elseif ($remote === '') {
            return $this->error($res, 'status check');
        }

        return 'Fynamics status: ' . $remote;
    }

    public function testConnection(string $apiKey): array
    {
        try {
            [$env, $baseUrl] = $this->target();
            $this->token($baseUrl, $apiKey);
            return ['success' => true, 'message' => "Connected to Fynamics ({$env} environment)."];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /** Environment + base URL. Pinned to the sandbox unless production is explicitly allowed in .env. */
    private function target(): array
    {
        $env = config('einvoicing.fynamics.environment', 'sandbox') === 'production' ? 'production' : 'sandbox';

        if ($env === 'production' && !config('einvoicing.fynamics.allow_production')) {
            throw new \RuntimeException('Fynamics production sending is disabled (FYNAMICS_ALLOW_PRODUCTION is not set).');
        }

        return [$env, rtrim(config("einvoicing.fynamics.base_urls.{$env}"), '/')];
    }

    private function token(string $baseUrl, string $apiKey): string
    {
        [$clientId, $secret] = array_pad(explode(':', trim($apiKey), 2), 2, '');
        if ($clientId === '' || $secret === '') {
            throw new \RuntimeException('The Fynamics key must be entered as clientId:clientSecret.');
        }

        $res = Http::withBasicAuth($clientId, $secret)->asForm()->acceptJson()->timeout(20)
            ->post($baseUrl . self::API . '/auth/authenticate', ['grant_type' => 'client_credentials']);

        $token = $res->json('data.accessToken');
        if (!$res->successful() || !$token) {
            throw new \RuntimeException('Fynamics sign-in failed (' . $res->status() . '): '
                . ($res->json('message') ?? $res->json('error_description') ?? 'no access token returned'));
        }

        return $token;
    }

    private function buildBody(object $company, object $invoice, $lines, array &$missing): array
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

        $sender   = trim((string) ($company->peppol_id ?? ''));
        $receiver = trim((string) $invoice->customer_peppol_id);
        if (!preg_match('/^\d{4}:\S+$/', $sender)) {
            $missing[] = 'Company Peppol ID (format 0235:1234567890)';
        }
        if (!preg_match('/^\d{4}:\S+$/', $receiver)) {
            $missing[] = 'Customer Peppol ID (format 0235:1234567890; use 0235:9900000098 if the customer is not on e-invoicing)';
        }
        [$sScheme, $sId] = array_pad(explode(':', $sender, 2), 2, '');
        [$rScheme, $rId] = array_pad(explode(':', $receiver, 2), 2, '');

        $buyerTrn = $invoice->customer_trn ?: $invoice->customer_master_trn;
        $regId    = $invoice->seller_legal_reg_id ?: $company->trade_license_no;
        $regType  = $invoice->seller_legal_reg_type ?: $company->seller_legal_reg_type;
        $required = [
            'Company TRN'                    => $company->trn,
            'Company trade licence number'   => $regId,
            'Company licence type'           => $regType,
            'Company registration authority' => $company->legal_reg_authority_name ?? null,
        ];
        if (!($rScheme === '0235' && in_array($rId, self::PREDEFINED_BUYERS, true))) {
            $required['Customer TRN'] = $buyerTrn;
        }
        foreach ($required as $label => $value) {
            if (!$value) $missing[] = $label;
        }

        $means = (string) ($invoice->payment_means_code ?: '30');
        $iban  = preg_replace('/\s+/', '', (string) $company->bank_iban);
        if ($means === '30' && $iban === '') {
            $missing[] = 'Company bank IBAN (Settings > Company > Banking Details; required for bank-transfer invoices)';
        }

        $supplier = [
            'schemeID'          => $sScheme,
            'EndpointID'        => $sId,
            'PartyName'         => $company->name,
            'PostalAddress'     => $this->address(
                $company->address_line1, $company->address_line2, $company->city,
                $company->po_box, $company->emirate, $company->country, 'Company', $missing),
            'PartyTaxCompanyID' => $company->trn,
            'PartyTaxCode'      => 'VAT',
            'PartyLegalEntity'  => [
                'RegistrationName' => $company->name,
                'CompanyID'        => $regId,
                'schemeAgencyID'   => $regType,
                'schemeAgencyName' => $company->legal_reg_authority_name ?? null,
            ],
        ];

        $customer = [
            'schemeID'         => $rScheme,
            'EndpointID'       => $rId,
            'PartyName'        => $invoice->customer_name,
            'PostalAddress'    => $this->address(
                $invoice->c_address1, $invoice->c_address2, $invoice->c_city,
                $invoice->c_po_box, $invoice->c_emirate, $invoice->c_country, 'Customer', $missing),
            'PartyLegalEntity' => ['RegistrationName' => $invoice->customer_name],
        ];
        if ($buyerTrn) {
            $customer['PartyTaxCompanyID'] = $buyerTrn;
            $customer['PartyTaxCode']      = 'VAT';
        }

        $docLines = [];
        $groups   = [];
        $net = $vat = 0.0;

        foreach ($lines as $i => $l) {
            $qty      = (float) $l->quantity ?: 1.0;
            $lineNet  = (float) $l->line_amount;
            $lineVat  = (float) $l->vat_amount;
            $category = $l->tax_category_code ?: 'S';
            $hasRate  = in_array($category, ['S', 'Z'], true);
            $rate     = $hasRate ? $fmt($l->vat_rate) : null;
            $unit     = $this->unitCode($l->unit_of_measure);
            $price    = (float) $l->discount_amount > 0 ? $lineNet / $qty : (float) $l->unit_price;

            $tax = ['TaxCategoryID' => $category, 'TaxCategorySchemeID' => 'VAT'];
            if ($hasRate) $tax['TaxCategoryPercent'] = $rate;
            if ($category === 'E' && $l->tax_exemption_reason) {
                $tax['TaxExemptionReasonCode'] = $l->tax_exemption_reason;
            }

            $docLines[] = [
                'ID'                              => (string) ($l->line_number ?: $i + 1),
                'InvoicedQuantity'                => rtrim(rtrim($fmt($qty, 4), '0'), '.'),
                'InvoicedUniteCode'               => $unit, // their spelling
                'LineExtensionAmount'             => $fmt($lineNet),
                'LineExtensionAmountCurrencyCode' => 'AED',
                'Item'                            => [
                    'Name'                  => mb_substr($l->description, 0, 100),
                    'Description'           => $l->description,
                    'ClassifiedTaxCategory' => [$tax],
                ],
                'Price'                           => [
                    'PriceAmount'             => $fmt($price, 4),
                    'PriceAmountCurrencyCode' => 'AED',
                    'BaseQuantity'            => '1',
                    'BaseUnitCode'            => $unit,
                ],
                'ItemPriceExtension'              => [
                    'Amount'                => $fmt($lineNet + $lineVat),
                    'CurrencyCode'          => 'AED',
                    'TaxAmount'             => $fmt($lineVat),
                    'TaxAmountCurrencyCode' => 'AED',
                ],
            ];

            $key = $category . '|' . $rate;
            $groups[$key]['category'] = $category;
            $groups[$key]['percent']  = $rate;
            $groups[$key]['taxable']  = ($groups[$key]['taxable'] ?? 0) + $lineNet;
            $groups[$key]['tax']      = ($groups[$key]['tax'] ?? 0) + $lineVat;

            $net += $lineNet;
            $vat += $lineVat;
        }

        $subtotals = [];
        foreach ($groups as $g) {
            $row = [
                'TaxableAmount'             => $fmt($g['taxable']),
                'TaxableAmountCurrencyCode' => 'AED',
                'TaxAmount'                 => $fmt($g['tax']),
                'TaxAmountCurrencyCode'     => 'AED',
                'TaxCategoryID'             => $g['category'],
                'TaxCategorySchemeID'       => 'VAT',
            ];
            if ($g['percent'] !== null) $row['TaxCategoryPercent'] = $g['percent'];
            $subtotals[] = $row;
        }

        $totals = [];
        foreach ([
            'LineExtensionAmount' => $net,
            'TaxExclusiveAmount'  => $net,
            'TaxInclusiveAmount'  => $net + $vat,
            'PayableAmount'       => $net + $vat,
        ] as $name => $amount) {
            $totals[$name]                  = $fmt($amount);
            $totals[$name . 'CurrencyCode'] = 'AED';
        }

        $header = [
            'InvoiceNumber'        => $invoice->invoice_number,
            'IssueDate'            => substr((string) $invoice->invoice_date, 0, 10),
            'InvoiceTypeCode'      => '380',
            'TransactionType'      => preg_match('/^[01]{8}$/', (string) $invoice->transaction_type_flags)
                                        ? $invoice->transaction_type_flags : '00000000',
            'DocumentCurrencyCode' => 'AED',
        ];
        if ($invoice->due_date) $header['DueDate'] = substr((string) $invoice->due_date, 0, 10);
        if ($invoice->notes)    $header['Note']    = mb_substr($invoice->notes, 0, 500);

        $payment = ['PaymentMeansCode' => $means];
        if ($iban !== '') $payment['PayeeFinancialAccount'] = ['ID' => 'IBAN', 'AccountNumber' => $iban];

        return [
            'Invoice'                 => $header,
            'AccountingSupplierParty' => $supplier,
            'AccountingCustomerParty' => $customer,
            'PaymentMeans'            => [$payment],
            'TaxTotal'                => [
                'TaxIncludedIndicator'          => 'false',
                'TaxAmount'                     => $fmt($vat),
                'TaxAmountCurrencyCode'         => 'AED',
                'DocumentTaxAmount'             => $fmt($vat),
                'DocumentTaxAmountCurrencyCode' => 'AED',
                'DocumentTaxSubtotal'           => $subtotals,
            ],
            'LegalMonetaryTotal'      => $totals,
            'InvoiceLine'             => $docLines,
        ];
    }

    private function address(?string $l1, ?string $l2, ?string $city, ?string $postal, ?string $emirate, ?string $country, string $who, array &$missing): array
    {
        $c    = strtoupper(trim((string) $country));
        $code = strlen($c) === 2 ? $c : (in_array($c, ['', 'UAE', 'UNITED ARAB EMIRATES'], true) ? 'AE' : null);
        if (!$code) $missing[] = "{$who} country (use a 2-letter code)";
        if (!$l1)   $missing[] = "{$who} address line 1";
        if (!$city) $missing[] = "{$who} city";

        $sub = self::EMIRATE_CODES[strtolower(trim((string) $emirate))] ?? null;
        if ($code === 'AE' && !$sub) $missing[] = "{$who} emirate";

        return array_filter([
            'StreetName'           => $l1,
            'AdditionalStreetName' => $l2,
            'CityName'             => $city,
            'PostalZone'           => $postal,
            'CountrySubentity'     => $sub,
            'CountryCode'          => $code,
        ]);
    }

    /** Our free-text units to UN/ECE Rec 20 codes; unknown values pass through for the validator to judge. */
    private function unitCode(?string $unit): string
    {
        $u = strtoupper(trim((string) $unit));

        return match ($u) {
            ''                                                         => 'EA',
            'PCE', 'PC', 'PCS', 'PIECE', 'PIECES', 'UNIT', 'NOS', 'NO' => 'H87',
            'KG', 'KGS'                                                => 'KGM',
            'G', 'GM', 'GRAM'                                          => 'GRM',
            'L', 'LTR', 'LITRE', 'LITER'                               => 'LTR',
            'M', 'MTR', 'METER', 'METRE'                               => 'MTR',
            'HR', 'HRS', 'HOUR', 'HOURS'                               => 'HUR',
            'MONTH', 'MONTHS'                                          => 'MON',
            default                                                    => $u,
        };
    }

    private function error($response, string $stage, $findings = null): string
    {
        $parts = ["Fynamics {$stage} failed ({$response->status()})"];

        $message = $response->json('message') ?? $response->json('error_description') ?? $response->json('error');
        if (is_string($message)) $parts[] = $message;

        foreach (array_slice((array) $findings, 0, 8) as $f) {
            if (is_array($f)) {
                $parts[] = trim(($f['rule'] ?? $f['errorCode'] ?? '') . ' ' . ($f['text'] ?? $f['errorMessage'] ?? ''));
            }
        }
        if (count($parts) === 1) $parts[] = mb_substr($response->body(), 0, 500);

        return mb_substr(implode(' | ', $parts), 0, 2000);
    }

    private function fail(int $invoiceId, string $error): void
    {
        $this->update($invoiceId, ['einvoice_status' => 'FAILED', 'einvoice_error' => $error]);
    }

    private function update(int $invoiceId, array $values): void
    {
        DB::table('invoices')->where('id', $invoiceId)->update($values + ['updated_at' => now()]);
    }
}
