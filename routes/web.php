<?php

use Illuminate\Support\Facades\Route;
use App\Livewire\Login;
use App\Livewire\Dashboard;
use App\Livewire\Transactions;
use App\Livewire\Users;
use App\Livewire\Wallets;
use App\Livewire\AppLog;
use App\Livewire\LogDetails;
use App\Livewire\LogTransactions;
use App\Livewire\CreateRole;
use App\Livewire\ViewTransaction;
use App\Livewire\AccessControl;
use App\Livewire\ViewContrologs;
use App\Livewire\AllAgencies;
use App\Livewire\AddAgencyTarget;
use App\Livewire\AgenctTransactions;
use App\Livewire\TransactionDetails;
use App\Livewire\Complaints;
use App\Livewire\AgencyDashboard;
use App\Livewire\ViewComplains;
use App\Livewire\ApplicationSettings;
use App\Livewire\CommissionSettings;
use App\Livewire\WalletAccount;
use App\Livewire\WalletDetaisls;
use App\Livewire\AuditLogs;
use App\Livewire\UserVirtualAccount;
use App\Livewire\UserVirtualAccountDetails;

use App\Livewire\AccountDetails;
use App\Livewire\TrackApplication;
use App\Livewire\NewAccount;
use App\Livewire\TrackingDetails;
use App\Livewire\NewAccountDetails;
use App\Livewire\Evaluation;
use App\Livewire\AccountSummary;

use App\Livewire\CustomerPendingAccount;
use App\Livewire\ServiceCenterAreaCode;

use App\Livewire\AddAreaCode;
use App\Livewire\AddUser;
use App\Livewire\ChangePassword;
use App\Livewire\ViewWalletTopUp;

use App\Livewire\RecordsTable;

use App\Livewire\CreditUserWallet;
use App\Livewire\ReportUpdate;
use App\Http\Controllers\NAC\ReportExportController;
use App\Http\Controllers\ApiDocsController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/
Route::get('/', Login::class);
Route::get('/login', Login::class)->name('login');
Route::get('/track', TrackApplication::class)->name('track');

// Developer API documentation for routes/api.php and routes/account.php.
// Restricted to the emails in config/api_docs.php (not menu-based access).
Route::get('/api-docs', [ApiDocsController::class, 'index'])
    ->middleware(['auth', 'api_docs_access'])
    ->name('api_docs');



Route::middleware(['auth', 'check_access'])->group(function () {

  //  Route::middleware('auth:sanctum')->group(function() {

    Route::get('/dashboard', Dashboard::class)->name('dashboard');
    Route::get('/transactions', Transactions::class)->name('transactions');
    Route::get('/transaction_details/{transaction_id}', TransactionDetails::class)->name('transaction_details');
    Route::get('/users', Users::class)->name('users');
    Route::get('/wallet_users', Wallets::class)->name('wallet_users');
  
    Route::get('/details/{id}', LogDetails::class)->name('details.show');  //Application logs
    Route::get('/log_transactions', LogTransactions::class)->name('log_transactions');
    Route::get('/roles', CreateRole::class)->name('roles');
    Route::get('/view_transactions/{transactions}', ViewTransaction::class)->name('view_transactions'); // view transaction v1
    Route::get('/assign_role', AccessControl::class)->name('assign_role');
    Route::get('/view_access_log/{id}', ViewContrologs::class)->name('view_access_log');
    Route::get('/agencies', AllAgencies::class)->name('agencies');
    Route::get('/add_target/{id}', AddAgencyTarget::class)->name('add_target');
    Route::get('/agency_transaction/{id}', AgenctTransactions::class)->name('agency_transaction');
    Route::get('/complaints', Complaints::class)->name('complaints');
    Route::get('/view_complaints/{id}', ViewComplains::class)->name('view_complaints');
    Route::get('/user_virtual_account', UserVirtualAccount::class)->name('user_virtual_account');
    Route::get('/view_user_virtual_account/{id}/{user_id}/{email}', UserVirtualAccountDetails::class)->name('view_user_virtual_account');
    
    

    Route::middleware(['auth', 'agency_access'])->group(function () { 
        Route::get('/agency_dashboard', AgencyDashboard::class)->name('agency_dashboard');
    });


    //only super admin can access wallet user accounts and payment channel
    Route::get('/wallet_user_accounts', WalletAccount::class)->name('wallet_user_accounts');
    Route::get('/view_wallet/{id}/{user_id}', WalletDetaisls::class)->name('view_wallet');

    Route::get('/records/{status}', RecordsTable::class)->name('records.status');

    //// super_admin_access
    Route::middleware(['auth', 'super_admin_access'])->group(function () { 
      Route::get('/application_settings', ApplicationSettings::class)->name('application_settings');
      Route::get('/syslog', AppLog::class)->name('syslog');
      Route::get('/auditlogs', AuditLogs::class)->name('auditlog');

      Route::get('/credit_wallet', CreditUserWallet::class)->name('credit_wallet');
      
      
      Route::get('/commission_settings', CommissionSettings::class)->name('commission_settings');

      Route::get('/new_account', NewAccount::class)->name('new_account');
      Route::get('/account_details/{tracking_id}', AccountDetails::class)->name('account_details');
      Route::get('/service_area_code', ServiceCenterAreaCode::class)->name('service_area_code');
      Route::get('/add_users', AddUser::class)->name('add_users');
       Route::get('/view_wallet_topup', ViewWalletTopUp::class)->name('view_wallet_topup');

    });


     //// super_admin_access
    Route::middleware(['auth', 'new_account_access'])->group(function () {
      Route::get('/new_account', NewAccount::class)->name('new_account');
      Route::get('/account_details/{tracking_id}', AccountDetails::class)->name('account_details');
      Route::get('/tracking_details/{id}/{tracking_id}', NewAccountDetails::class)->name('tracking_details');
      Route::get('/customers_pending_accounts', CustomerPendingAccount::class)->name('customers_pending_accounts');
      Route::get('/evaluation/{tracking_id}', Evaluation::class)->name('evaluation');
      Route::get('/auditlogs', AuditLogs::class)->name('auditlog');
      Route::get('/service_area_code', ServiceCenterAreaCode::class)->name('service_area_code');
      Route::get('/area_code', AddAreaCode::class)->name('area_code');
      Route::get('/account_summary', AccountSummary::class)->name('account_summary');
      Route::get('/summary/{status?}', [RecordsTable::class, 'show'])->name('summary.records');
      Route::get('/report-update', ReportUpdate::class)->name('report_update');
      Route::get('/report-update/export', [ReportExportController::class, 'download'])->name('report_update.export');

     // Route::get('/tracking_details', NewAccountDetails::class)->name('tracking_details');

    });



     Route::get('/change_password', ChangePassword::class)->name('change_password');
    

 // });

});


