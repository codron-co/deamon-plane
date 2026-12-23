<?php

use App\Http\Controllers\MailPortal\PasswordLinkController;
use Illuminate\Support\Facades\Route;

// The customer host (posta.codron.co), registered for that host only (docs/modules/mail-customers.md).

// Mailbox password link: works without sign-in and for the mailboxes of Deamon sites too.
Route::middleware('mail-portal-open')->group(function (): void {
    Route::get('/sifre/{token}', [PasswordLinkController::class, 'show'])->name('mail-portal.password-link');
    Route::post('/sifre/{token}', [PasswordLinkController::class, 'store']);
});
