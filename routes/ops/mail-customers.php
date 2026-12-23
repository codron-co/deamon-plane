<?php

use App\Http\Controllers\Ops\MailCustomerController;
use App\Http\Middleware\StaffMailCustomerApi;
use Illuminate\Support\Facades\Route;

// Mail-only customers (docs/modules/mail-customers.md). `{mailCustomer}` is bound in AppServiceProvider.
Route::prefix('/mail-customers')->name('ops.mail-customers.')->group(function (): void {
    Route::get('/', [MailCustomerController::class, 'index'])->name('index');
    Route::get('/create', [MailCustomerController::class, 'create'])->name('create');
    Route::post('/', [MailCustomerController::class, 'store'])->name('store');

    Route::prefix('/{mailCustomer}')->group(function (): void {
        Route::get('/', [MailCustomerController::class, 'show'])->name('show');
        Route::post('/package', [MailCustomerController::class, 'package'])->name('package');
        Route::post('/open', [MailCustomerController::class, 'open'])->name('open');
        Route::post('/close', [MailCustomerController::class, 'close'])->name('close');
        Route::post('/archive', [MailCustomerController::class, 'archive'])->name('archive');
        Route::post('/restore', [MailCustomerController::class, 'restore'])->name('restore');
        Route::post('/domains', [MailCustomerController::class, 'addDomain'])->name('domains.store');
        Route::post('/dns/check', [MailCustomerController::class, 'checkDns'])->name('dns.check');
        Route::post('/managers', [MailCustomerController::class, 'invite'])->name('managers.store');
        Route::delete('/managers/{manager}', [MailCustomerController::class, 'revoke'])->name('managers.destroy');
    });
});

// The CoMail API of the CMS, for the panel embedded in the customer page. Outside the named group:
// the shared list has no route names, and a common one would break route:cache.
Route::prefix('/mail-customers/{mailCustomer}/api')->middleware(StaffMailCustomerApi::class)
    ->group(base_path('routes/comail-endpoints.php'));
