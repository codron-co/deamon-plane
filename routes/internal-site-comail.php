<?php

use App\Http\Controllers\Internal\SiteComailBillingController;
use App\Http\Controllers\Internal\SiteComailController;
use App\Http\Controllers\Internal\SiteComailSecurityController;
use App\Http\Middleware\EnsureSiteMailSignature;
use Illuminate\Support\Facades\Route;

// CMS → Plane CoMail API, prefix internal/site/v1/comail (docs/modules/comail.md).
// IP throttle first (cheap, against unsigned junk), then the signature, then the per-site quota
// keyed by the verified site: an unsigned X-Deamon-Site header cannot use up another site's quota.
Route::middleware(['throttle:site-comail-ip', EnsureSiteMailSignature::class, 'throttle:site-comail'])->group(function (): void {
    Route::get('/overview', [SiteComailController::class, 'overview']);

    // v3: mail security, spam filter and quarantine (CONTRACT-v3-security).
    Route::get('/security', [SiteComailSecurityController::class, 'show']);
    Route::post('/domains/{domain}/dmarc', [SiteComailSecurityController::class, 'dmarc']);
    Route::get('/mailboxes/{address}/spam', [SiteComailSecurityController::class, 'spam']);
    Route::put('/mailboxes/{address}/spam', [SiteComailSecurityController::class, 'updateSpam']);
    Route::post('/mailboxes/{address}/spam/{list}', [SiteComailSecurityController::class, 'storeSpamEntry'])
        ->whereIn('list', ['allow', 'block']);
    Route::delete('/mailboxes/{address}/spam/{list}/{id}', [SiteComailSecurityController::class, 'destroySpamEntry'])
        ->whereIn('list', ['allow', 'block']);
    Route::get('/quarantine', [SiteComailSecurityController::class, 'quarantine']);
    Route::post('/quarantine/{id}/release', [SiteComailSecurityController::class, 'releaseQuarantine']);
    Route::delete('/quarantine/{id}', [SiteComailSecurityController::class, 'destroyQuarantine']);

    Route::post('/domains', [SiteComailController::class, 'storeDomain']);
    Route::delete('/domains/{domain}', [SiteComailController::class, 'destroyDomain']);
    Route::get('/domains/{domain}/dns', [SiteComailController::class, 'dns']);
    Route::post('/domains/{domain}/dns', [SiteComailController::class, 'applyDns']);
    Route::post('/domains/{domain}/activate', [SiteComailController::class, 'activate']);

    Route::get('/mailboxes', [SiteComailController::class, 'mailboxes']);
    Route::post('/mailboxes', [SiteComailController::class, 'storeMailbox']);
    Route::post('/mailboxes/bulk', [SiteComailController::class, 'bulkMailboxes']);
    Route::patch('/mailboxes/{address}', [SiteComailController::class, 'updateMailbox']);
    Route::delete('/mailboxes/{address}', [SiteComailController::class, 'destroyMailbox']);
    Route::get('/mailboxes/{address}/autoreply', [SiteComailController::class, 'autoreply']);
    Route::put('/mailboxes/{address}/autoreply', [SiteComailController::class, 'updateAutoreply']);
    Route::post('/mailboxes/{address}/webmail-login', [SiteComailController::class, 'webmailLogin']);

    // Site SMTP from a mailbox: SMTP-only app password (docs/modules/comail.md "Site SMTP").
    Route::get('/smtp-senders', [SiteComailController::class, 'smtpSenders']);
    Route::post('/smtp-credentials', [SiteComailController::class, 'smtpCredentials']);
    Route::post('/smtp-credentials/revoke', [SiteComailController::class, 'revokeSmtpCredentials']);

    Route::get('/aliases', [SiteComailController::class, 'aliases']);
    Route::post('/aliases', [SiteComailController::class, 'storeAlias']);
    Route::patch('/aliases/{id}', [SiteComailController::class, 'updateAlias']);
    Route::delete('/aliases/{id}', [SiteComailController::class, 'destroyAlias']);

    // Toplayıcı: catch-all + outgoing copies, targets only the site's own mailboxes (docs/modules/comail.md).
    Route::get('/collector', [SiteComailController::class, 'collector']);
    Route::put('/collector/catch-all', [SiteComailController::class, 'updateCatchAll']);
    Route::post('/collector/copies', [SiteComailController::class, 'storeCopy']);
    Route::patch('/collector/copies/{id}', [SiteComailController::class, 'updateCopy']);
    Route::delete('/collector/copies/{id}', [SiteComailController::class, 'destroyCopy']);

    Route::get('/migrations/hposta', [SiteComailController::class, 'hpostaMailboxes']);
    Route::post('/migrations/hposta', [SiteComailController::class, 'hpostaMigrate']);
    Route::get('/migrations', [SiteComailController::class, 'migrations']);
    Route::post('/migrations', [SiteComailController::class, 'storeMigration']);
    Route::delete('/migrations/{id}', [SiteComailController::class, 'destroyMigration']);

    // v2: package purchase (CONTRACT-v2).
    Route::get('/billing', [SiteComailBillingController::class, 'show']);
    Route::post('/billing/orders', [SiteComailBillingController::class, 'store']);
    Route::post('/billing/orders/{id}/transfer-reported', [SiteComailBillingController::class, 'transferReported']);
    Route::post('/billing/orders/{id}/cancel', [SiteComailBillingController::class, 'cancel']);
});
