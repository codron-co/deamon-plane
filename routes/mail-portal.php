<?php

use App\Http\Controllers\MailPortal\AuthController;
use App\Http\Controllers\MailPortal\PanelController;
use App\Http\Controllers\MailPortal\PasswordLinkController;
use App\Http\Middleware\ResolveMailCustomer;
use Illuminate\Support\Facades\Route;

// The customer host (posta.codron.co), registered for that host only (docs/modules/mail-customers.md).
// RestrictMailPortalHost lets nothing but these routes answer there; `/` goes to /kutular.

// Mailbox password link: works without sign-in and for the mailboxes of Deamon sites too.
Route::middleware('mail-portal-open')->group(function (): void {
    Route::get('/sifre/{token}', [PasswordLinkController::class, 'show'])->name('mail-portal.password-link');
    Route::post('/sifre/{token}', [PasswordLinkController::class, 'store']);
});

Route::middleware(['mail-portal', 'throttle:mail-portal'])->group(function (): void {
    Route::get('/giris', [AuthController::class, 'login'])->name('mail-portal.login');
    Route::post('/giris', [AuthController::class, 'authenticate']);
    Route::post('/cikis', [AuthController::class, 'logout']);
    Route::get('/davet/{token}', [AuthController::class, 'invite']);
    Route::post('/davet/{token}', [AuthController::class, 'accept']);
    Route::get('/sifremi-unuttum', [AuthController::class, 'forgot']);
    Route::post('/sifremi-unuttum', [AuthController::class, 'sendReset']);
    Route::get('/sifre-belirle/{token}', [AuthController::class, 'reset']);
    Route::post('/sifre-belirle/{token}', [AuthController::class, 'storeReset']);

    Route::middleware(ResolveMailCustomer::class.':person')->group(function (): void {
        Route::get('/musteri', [AuthController::class, 'customers']);
        Route::post('/musteri', [AuthController::class, 'choose']);
    });

    Route::middleware(ResolveMailCustomer::class)->group(function (): void {
        foreach (PanelController::PAGES as $page) {
            Route::get('/'.$page, [PanelController::class, 'show']);
        }
        Route::put('/favoriler', [PanelController::class, 'favorite']);
    });

    // The CMS mail API for the signed-in customer, with the same per-customer ceiling.
    Route::prefix('api')
        ->middleware([ResolveMailCustomer::class, 'throttle:site-comail'])
        ->group(base_path('routes/comail-endpoints.php'));
});
