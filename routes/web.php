<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\JournalController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\BillController;
use App\Http\Controllers\CompanySetupController;
use App\Http\Controllers\BankAccountController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\VATController;
use App\Http\Controllers\CTController;
use App\Http\Controllers\FixedAssetController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\DataController;
use App\Http\Controllers\AutoLoginController;
use App\Http\Controllers\BankReconciliationController;

Route::pattern('id', '[0-9]+');
Route::pattern('companyId', '[0-9]+');
Route::pattern('stmtId', '[0-9]+');

Route::get('/auto-login', [AutoLoginController::class, 'login'])->name('auto.login');

Route::get('/', function () { return redirect('/dashboard'); });

Route::middleware(['auth'])->group(function () {
    Route::post('/company/switch', [CompanyController::class, 'switch'])->name('company.switch');
    Route::get('/pending-approval', fn () => view('auth.pending-approval'))->name('pending-approval');

    // Misplaced duplicates also exist under guest auth.php; keep these for compatibility.
    Route::get('/forgot-password', [PasswordResetController::class, 'showForm'])->name('password.request.auth');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->name('password.email.auth');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showReset'])->name('password.reset.auth');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->name('password.update.auth');

    /*
    |--------------------------------------------------------------------------
    | VIEWER+ — read-only lists, show pages, reports, exports
    |--------------------------------------------------------------------------
    */
    Route::middleware(['company.role:VIEWER'])->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/{id}', [CustomerController::class, 'show'])->name('customers.show');
        Route::get('/customers/{id}/details', [CustomerController::class, 'details'])->name('customers.details');
        Route::get('/customers/{id}/statement', [CustomerController::class, 'statement'])->name('customers.statement');
        Route::get('/customers/{id}/statement/pdf', [CustomerController::class, 'statementPdf'])->name('customers.statement.pdf');
        Route::get('/customers/{id}/statement/csv', [CustomerController::class, 'statementCsv'])->name('customers.statement.csv');

        Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/{id}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{id}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf');

        Route::get('/vendors', [VendorController::class, 'index'])->name('vendors.index');
        Route::get('/vendors/{id}', [VendorController::class, 'show'])->name('vendors.show');

        Route::get('/bills', [BillController::class, 'index'])->name('bills.index');
        Route::get('/bills/{id}', [BillController::class, 'show'])->name('bills.show');

        Route::get('/banking', [BankAccountController::class, 'index'])->name('banking.index');
        Route::get('/banking/{id}', [BankAccountController::class, 'show'])->name('banking.show');

        Route::get('/reconciliation', [BankReconciliationController::class, 'index'])->name('reconciliation.index');
        Route::get('/reconciliation/{id}', [BankReconciliationController::class, 'show'])->name('reconciliation.show');

        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');

        Route::get('/journals', [JournalController::class, 'index'])->name('journals.index');
        Route::get('/journals/{id}', [JournalController::class, 'show'])->name('journals.show');

        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial_balance');
        Route::get('/reports/pnl', [ReportController::class, 'pnl'])->name('reports.pnl');
        Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance_sheet');
        Route::get('/reports/trial-balance/export', [ReportController::class, 'exportTrialBalance'])->name('reports.trial_balance.export');
        Route::get('/reports/pnl/export', [ReportController::class, 'exportPnl'])->name('reports.pnl.export');
        Route::get('/reports/balance-sheet/export', [ReportController::class, 'exportBalanceSheet'])->name('reports.balance_sheet.export');
        Route::get('/reports/aged-ar', [ReportController::class, 'agedAR'])->name('reports.aged_ar');
        Route::get('/reports/aged-ap', [ReportController::class, 'agedAP'])->name('reports.aged_ap');
        Route::get('/reports/cash-flow', [ReportController::class, 'cashFlow'])->name('reports.cash_flow');
        Route::get('/reports/ar-ledger', [ReportController::class, 'arLedger'])->name('reports.ar_ledger');
        Route::get('/reports/vat-ledger', [ReportController::class, 'vatLedger'])->name('reports.vat_ledger');

        Route::get('/ai', [AIController::class, 'index'])->name('ai.index');

        Route::get('/assets', [FixedAssetController::class, 'index'])->name('assets.index');
        Route::get('/assets/{id}', [FixedAssetController::class, 'show'])->name('assets.show');

        Route::get('/payroll', [PayrollController::class, 'index'])->name('payroll.index');
        Route::get('/payroll/employees', [PayrollController::class, 'employees'])->name('payroll.employees');
        Route::get('/payroll/employees/{id}', [PayrollController::class, 'showEmployee'])->name('payroll.employees.show');
        Route::get('/payroll/{id}', [PayrollController::class, 'showRun'])->name('payroll.show');

        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
        Route::get('/inventory/items/{id}', [InventoryController::class, 'showItem'])->name('inventory.items.show');
        Route::get('/inventory/movements', [InventoryController::class, 'movements'])->name('inventory.movements');

        Route::get('/vat', [VATController::class, 'index'])->name('vat.index');
        Route::get('/vat/{id}', [VATController::class, 'show'])->name('vat.show');

        Route::get('/ct', [CTController::class, 'index'])->name('ct.index');
        Route::get('/ct/sbr', [CTController::class, 'sbr'])->name('ct.sbr');
        Route::get('/ct/{id}', [CTController::class, 'show'])->name('ct.show');

    });

    /*
    |--------------------------------------------------------------------------
    | ACCOUNTANT+ — day-to-day AR/AP/GL/banking/VAT/ops mutations
    |--------------------------------------------------------------------------
    */
    Route::middleware(['company.role:ACCOUNTANT'])->group(function () {
        Route::get('/customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{id}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('/customers/{id}', [CustomerController::class, 'update'])->name('customers.update');

        Route::get('/invoices/create', [InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/invoices', [InvoiceController::class, 'store'])->name('invoices.store');
        Route::get('/invoices/{id}/edit', [InvoiceController::class, 'edit'])->name('invoices.edit');
        Route::put('/invoices/{id}', [InvoiceController::class, 'update'])->name('invoices.update');
        Route::post('/invoices/{id}/approve', [InvoiceController::class, 'approve'])->name('invoices.approve');
        Route::post('/invoices/{id}/retry-einvoice', [InvoiceController::class, 'retryEInvoice'])->name('invoices.retry_einvoice');
        Route::get('/invoices/{id}/payment', [InvoiceController::class, 'paymentForm'])->name('invoices.payment');
        Route::post('/invoices/{id}/payment', [InvoiceController::class, 'recordPayment'])->name('invoices.recordPayment');
        Route::post('/invoices/{id}/send-email', [InvoiceController::class, 'sendEmail'])->name('invoices.send_email');
        // Void remains super-admin-checked inside the controller.
        Route::post('/invoices/{id}/void', [InvoiceController::class, 'void'])->name('invoices.void');

        Route::get('/vendors/create', [VendorController::class, 'create'])->name('vendors.create');
        Route::post('/vendors', [VendorController::class, 'store'])->name('vendors.store');
        Route::get('/vendors/{id}/edit', [VendorController::class, 'edit'])->name('vendors.edit');
        Route::put('/vendors/{id}', [VendorController::class, 'update'])->name('vendors.update');

        Route::get('/bills/create', [BillController::class, 'create'])->name('bills.create');
        Route::post('/bills', [BillController::class, 'store'])->name('bills.store');
        Route::get('/bills/{id}/edit', [BillController::class, 'edit'])->name('bills.edit');
        Route::put('/bills/{id}', [BillController::class, 'update'])->name('bills.update');
        Route::post('/bills/{id}/approve', [BillController::class, 'approve'])->name('bills.approve');
        Route::get('/bills/{id}/payment', [BillController::class, 'paymentForm'])->name('bills.payment');
        Route::post('/bills/{id}/payment', [BillController::class, 'recordPayment'])->name('bills.recordPayment');
        Route::post('/bills/{id}/void', [BillController::class, 'void'])->name('bills.void');

        Route::get('/banking/create', [BankAccountController::class, 'create'])->name('banking.create');
        Route::post('/banking', [BankAccountController::class, 'store'])->name('banking.store');
        Route::post('/banking/{id}/transaction', [BankAccountController::class, 'addTransaction'])->name('banking.transaction');

        Route::get('/reconciliation/create', [BankReconciliationController::class, 'create'])->name('reconciliation.create');
        Route::post('/reconciliation', [BankReconciliationController::class, 'store'])->name('reconciliation.store');
        Route::post('/reconciliation/{id}/match', [BankReconciliationController::class, 'matchLines'])->name('reconciliation.match');
        Route::post('/reconciliation/{id}/unmatch/{stmtId}', [BankReconciliationController::class, 'unmatch'])->name('reconciliation.unmatch');
        Route::post('/reconciliation/{id}/lock', [BankReconciliationController::class, 'lock'])->name('reconciliation.lock');
        Route::post('/reconciliation/{id}/create-entry', [BankReconciliationController::class, 'createEntry'])->name('reconciliation.createEntry');

        Route::get('/accounts/create', [AccountController::class, 'create'])->name('accounts.create');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::delete('/accounts/{id}', [AccountController::class, 'destroy'])->name('accounts.destroy');
        Route::get('/accounts/{id}/edit', [AccountController::class, 'edit'])->name('accounts.edit');
        Route::post('/accounts/{id}/update', [AccountController::class, 'update'])->name('accounts.update');

        Route::get('/journals/create', [JournalController::class, 'create'])->name('journals.create');
        Route::post('/journals', [JournalController::class, 'store'])->name('journals.store');
        Route::get('/journals/{id}/edit', [JournalController::class, 'edit'])->name('journals.edit');
        Route::put('/journals/{id}', [JournalController::class, 'update'])->name('journals.update');
        Route::post('/journals/{id}/post', [JournalController::class, 'post'])->name('journals.post');
        Route::post('/journals/{id}/void', [JournalController::class, 'void'])->name('journals.void');

        Route::post('/ai/query', [AIController::class, 'query'])->name('ai.query');

        Route::get('/assets/create', [FixedAssetController::class, 'create'])->name('assets.create');
        Route::post('/assets', [FixedAssetController::class, 'store'])->name('assets.store');
        Route::post('/assets/{id}/depreciate', [FixedAssetController::class, 'runDepreciation'])->name('assets.depreciate');
        Route::post('/assets/{id}/dispose', [FixedAssetController::class, 'dispose'])->name('assets.dispose');

        Route::get('/payroll/employees/create', [PayrollController::class, 'createEmployee'])->name('payroll.employees.create');
        Route::post('/payroll/employees', [PayrollController::class, 'storeEmployee'])->name('payroll.employees.store');
        Route::get('/payroll/run', [PayrollController::class, 'runForm'])->name('payroll.run');
        Route::post('/payroll/run', [PayrollController::class, 'processPayroll'])->name('payroll.process');
        Route::get('/payroll/directors/create', [PayrollController::class, 'directorPaymentForm'])->name('payroll.directors.create');
        Route::post('/payroll/directors', [PayrollController::class, 'storeDirectorPayment'])->name('payroll.directors.store');
        Route::post('/payroll/directors/{id}/post', [PayrollController::class, 'postDirectorPayment'])->name('payroll.directors.post');
        Route::delete('/payroll/directors/{id}', [PayrollController::class, 'deleteDirectorPayment'])->name('payroll.directors.delete');

        Route::get('/inventory/items/create', [InventoryController::class, 'createItem'])->name('inventory.items.create');
        Route::post('/inventory/items', [InventoryController::class, 'storeItem'])->name('inventory.items.store');
        Route::post('/inventory/movements', [InventoryController::class, 'recordMovement'])->name('inventory.movements.store');

        Route::get('/vat/create', [VATController::class, 'create'])->name('vat.create');
        Route::post('/vat', [VATController::class, 'store'])->name('vat.store');
        Route::post('/vat/{id}/submit', [VATController::class, 'submit'])->name('vat.submit');
        Route::post('/vat/{id}/pay', [VATController::class, 'pay'])->name('vat.pay');

        Route::get('/ct/create', [CTController::class, 'create'])->name('ct.create');
        Route::post('/ct', [CTController::class, 'store'])->name('ct.store');
        Route::post('/ct/{id}/submit', [CTController::class, 'submit'])->name('ct.submit');
        Route::post('/ct/{id}/pay', [CTController::class, 'pay'])->name('ct.pay');
        Route::post('/ct/{id}/delete', [CTController::class, 'destroy'])->name('ct.destroy');
    });

    /*
    |--------------------------------------------------------------------------
    | ADMIN+ — company users, company settings, fiscal years, data management
    |--------------------------------------------------------------------------
    */
    Route::middleware(['company.role:ADMIN'])->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{id}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::post('/users/{id}/update', [UserController::class, 'update'])->name('users.update');
        Route::post('/users/{id}/activate', [UserController::class, 'activate'])->name('users.activate');
        Route::post('/users/{id}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
        Route::post('/users/{id}/make-admin', [UserController::class, 'makeAdmin'])->name('users.makeAdmin');
        Route::delete('/users/{id}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::get('/users/{id}/companies', [UserController::class, 'companies'])->name('users.companies');
        Route::post('/users/{id}/companies', [UserController::class, 'assignCompany'])->name('users.assignCompany');
        Route::delete('/users/{id}/companies/{companyId}', [UserController::class, 'removeCompany'])->name('users.removeCompany');

        Route::get('/settings/company', [CompanySetupController::class, 'index'])->name('settings.company');
        Route::post('/settings/company/test-einvoice', [CompanySetupController::class, 'testEInvoiceConnection'])->name('settings.company.test_einvoice');
        Route::get('/settings/company/wafeq-accounts', [CompanySetupController::class, 'fetchWafeqAccounts'])->name('settings.company.wafeq_accounts');
        Route::post('/settings/company/{id}', [CompanySetupController::class, 'update'])->name('settings.company.update');

        Route::get('/settings/fiscal-years', [CompanySetupController::class, 'fiscalYears'])->name('settings.fiscal_years');
        Route::post('/settings/fiscal-years', [CompanySetupController::class, 'storeFiscalYear'])->name('settings.fiscal_years.store');
        Route::post('/settings/fiscal-years/{id}/close', [CompanySetupController::class, 'closeFiscalYear'])->name('settings.fiscal_years.close');
        Route::post('/settings/fiscal-years/{id}/reopen', [CompanySetupController::class, 'reopenFiscalYear'])->name('settings.fiscal_years.reopen');
        Route::post('/settings/fiscal-years/{id}/recalculate-closing', [CompanySetupController::class, 'recalculateClosing'])->name('settings.fiscal_years.recalculate_closing');

        // Creating/listing all companies stays super-admin in the controller.
        Route::get('/settings/companies', [CompanySetupController::class, 'companies'])->name('settings.companies');
        Route::get('/settings/companies/create', [CompanySetupController::class, 'createCompany'])->name('settings.companies.create');
        Route::post('/settings/companies', [CompanySetupController::class, 'storeCompany'])->name('settings.companies.store');

        Route::get('/data', [DataController::class, 'index'])->name('data.index');
        Route::get('/data/export/journals', [DataController::class, 'exportJournals'])->name('data.export.journals');
        Route::get('/data/export/accounts', [DataController::class, 'exportAccounts'])->name('data.export.accounts');
        Route::get('/data/export/customers', [DataController::class, 'exportCustomers'])->name('data.export.customers');
        Route::get('/data/export/vendors', [DataController::class, 'exportVendors'])->name('data.export.vendors');
        Route::get('/data/export/dbdump', [DataController::class, 'dbDump'])->name('data.export.dbdump');
        Route::get('/data/templates/{type}', [DataController::class, 'downloadTemplate'])->name('data.template');
        Route::post('/data/import/accounts', [DataController::class, 'importAccounts'])->name('data.import.accounts');
        Route::post('/data/import/journals', [DataController::class, 'importJournals'])->name('data.import.journals');
        Route::post('/data/import/gnucash', [DataController::class, 'importGnuCash'])->name('data.import.gnucash');
        Route::post('/data/import/customers', [DataController::class, 'importCustomers'])->name('data.import.customers');
    });
});

require __DIR__.'/auth.php';
