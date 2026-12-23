<?php

use App\Http\Controllers\Internal\SiteComailBillingController;
use App\Http\Controllers\Internal\SiteComailController;
use App\Http\Controllers\Internal\SiteComailSecurityController;
use Illuminate\Support\Facades\Route;

// The CoMail API, required inside a route group: the CMS (signed, internal-site-comail.php)
// and the screens of mail-only customers mount the same list, so their features stay equal.
// The including group authenticates and sets the `mailSite` request attribute. No route
// names here (the list is mounted more than once).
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
Route::post('/mailboxes/{address}/password-link', [SiteComailController::class, 'passwordLink']);
Route::get('/mailboxes/{address}/autoreply', [SiteComailController::class, 'autoreply']);
Route::put('/mailboxes/{address}/autoreply', [SiteComailController::class, 'updateAutoreply']);
Route::post('/mailboxes/{address}/webmail-login', [SiteComailController::class, 'webmailLogin']);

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
