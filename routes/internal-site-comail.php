<?php

use App\Http\Controllers\Internal\SiteComailController;
use App\Http\Middleware\EnsureSiteMailSignature;
use Illuminate\Support\Facades\Route;

// CMS → Plane CoMail API, prefix internal/site/v1/comail (docs/modules/comail.md).
// IP throttle first (cheap, against unsigned junk), then the signature, then the per-site quota
// keyed by the verified site: an unsigned X-Deamon-Site header cannot use up another site's quota.
Route::middleware(['throttle:site-comail-ip', EnsureSiteMailSignature::class, 'throttle:site-comail'])->group(function (): void {
    require __DIR__.'/comail-endpoints.php';

    // Site SMTP from a mailbox: SMTP-only app password (docs/modules/comail.md "Site SMTP").
    Route::get('/smtp-senders', [SiteComailController::class, 'smtpSenders']);
    Route::post('/smtp-credentials', [SiteComailController::class, 'smtpCredentials']);
    Route::post('/smtp-credentials/revoke', [SiteComailController::class, 'revokeSmtpCredentials']);
});
