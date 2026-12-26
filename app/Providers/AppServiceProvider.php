<?php

namespace App\Providers;

use App\Enums\OpsRole;
use App\Http\Controllers\Internal\SiteAutomationMarketController;
use App\Http\Controllers\Internal\SitePackageRequestController;
use App\Http\Controllers\Internal\SitePushController;
use App\Http\Controllers\Internal\SiteSearchConsoleController;
use App\Http\Controllers\Internal\SiteSeoProController;
use App\Models\AutomationMarketListing;
use App\Models\CoolifyConnection;
use App\Models\Site;
use App\Models\SitePackageRequest;
use App\Models\Theme;
use App\Models\ThemeGitConnection;
use App\Models\User;
use App\Policies\AutomationMarketListingPolicy;
use App\Policies\CoolifyConnectionPolicy;
use App\Policies\SitePackageRequestPolicy;
use App\Policies\SitePolicy;
use App\Policies\ThemeGitConnectionPolicy;
use App\Policies\ThemePolicy;
use App\Services\Comail\DnsResolver;
use App\Services\Comail\NativeDnsResolver;
use App\Services\Coolify\CoolifyDeployGate;
use App\Services\Coolify\CoolifyRateGuard;
use App\Services\MailCustomers\MailPortal;
use App\Services\SeoPro\SeoProException;
use App\Support\OpsAppearance;
use App\Support\ProductionDebugGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One guard per process so a bulk sweep shares the Coolify cooldown.
        $this->app->singleton(CoolifyRateGuard::class);
        // Same reason: the gate has to recognise the sweep that opened it, and
        // the deploy paths resolve it from the container one site at a time.
        $this->app->singleton(CoolifyDeployGate::class);
        // CoMail DNS check; tests bind a fake resolver.
        $this->app->bind(DnsResolver::class, NativeDnsResolver::class);
    }

    public function boot(): void
    {
        Gate::define('ops.write', static fn (User $user): bool => $user->canWriteOps());
        Gate::define('ops.danger', static fn (User $user): bool => $user->canRunDangerousOps());
        // Site packages and add-ons (docs/modules/site-packages.md); also who may pick an internal package.
        Gate::define('ops.packages', static fn (User $user): bool => $user->hasRole(OpsRole::SuperAdmin->value));
        // `{mailCustomer}`: mail-only customers alone, archived ones included (their page restores them).
        Route::bind('mailCustomer', static fn (string $value): Site => Site::mailOnly()->withTrashed()->whereKey($value)->firstOrFail());
        Gate::policy(Site::class, SitePolicy::class);
        Gate::policy(Theme::class, ThemePolicy::class);
        Gate::policy(ThemeGitConnection::class, ThemeGitConnectionPolicy::class);
        Gate::policy(CoolifyConnection::class, CoolifyConnectionPolicy::class);
        Gate::policy(AutomationMarketListing::class, AutomationMarketListingPolicy::class);
        Gate::policy(SitePackageRequest::class, SitePackageRequestPolicy::class);

        // Keyed by the bearer token (hashed), so one runaway agent cannot starve another.
        RateLimiter::for('mcp', static fn (Request $request): Limit => Limit::perMinute((int) config('ops.mcp.rate_limit_per_minute', 240))
            ->by('mcp:'.hash('sha256', (string) ($request->bearerToken() ?? $request->ip()))));

        // CoMail site API: 60/min per site. Every CMS calls from the same Coolify host IP,
        // so an IP key would let one busy admin panel starve the rest.
        // Runs after EnsureSiteMailSignature: keyed by the verified site, never by a raw header.
        RateLimiter::for('site-comail', static function (Request $request): Limit {
            $site = $request->attributes->get('mailSite');

            return Limit::perMinute(60)->by('site-comail:'.($site instanceof Site ? (string) $site->id : 'ip:'.$request->ip()));
        });

        // Before the signature check: a coarse per-IP ceiling (every CMS shares the Coolify host IP).
        RateLimiter::for('site-comail-ip', static fn (Request $request): Limit => Limit::perMinute((int) config('ops.comail.site_api_ip_per_minute', 1200))
            ->by('site-comail-ip:'.$request->ip()));

        // Automation market site API: the same two ceilings, answered in the market's own error shape.
        $tooMany = static fn (): JsonResponse => SiteAutomationMarketController::error('rate_limited', 'Çok fazla istek gönderildi. Biraz sonra yeniden deneyin.', 429);
        RateLimiter::for('site-automation-market', static function (Request $request) use ($tooMany): Limit {
            $site = $request->attributes->get('mailSite');

            return Limit::perMinute(60)->by('site-automation-market:'.($site instanceof Site ? (string) $site->id : 'ip:'.$request->ip()))->response($tooMany);
        });
        RateLimiter::for('site-automation-market-ip', static fn (Request $request): Limit => Limit::perMinute((int) config('ops.automation_market.site_api_ip_per_minute', 1200))
            ->by('site-automation-market-ip:'.$request->ip())
            ->response($tooMany));

        // Package requests of a site (docs/modules/site-packages.md): the same two ceilings, and a
        // lower one for receipts, which carry a file.
        $tooManyPackage = static fn (): JsonResponse => SitePackageRequestController::error('rate_limited', 'Çok fazla istek gönderildi. Biraz sonra yeniden deneyin.', 429);
        RateLimiter::for('site-package', static function (Request $request) use ($tooManyPackage): array {
            $site = $request->attributes->get('mailSite');
            $key = $site instanceof Site ? (string) $site->id : 'ip:'.$request->ip();

            return [
                Limit::perMinute(60)->by('site-package:'.$key)->response($tooManyPackage),
                ...($request->is('*/receipt') ? [Limit::perMinute(10)->by('site-package-receipt:'.$key)->response($tooManyPackage)] : []),
            ];
        });
        RateLimiter::for('site-package-ip', static fn (Request $request): Limit => Limit::perMinute((int) config('ops.entitlements.site_api_ip_per_minute', 1200))
            ->by('site-package-ip:'.$request->ip())
            ->response($tooManyPackage));

        // Search data of a site (docs/modules/search-console.md): the same two ceilings.
        $tooManySearch = static fn (): JsonResponse => SiteSearchConsoleController::error('rate_limited', 'Çok fazla istek gönderildi. Biraz sonra yeniden deneyin.', 429);
        RateLimiter::for('site-search-console', static function (Request $request) use ($tooManySearch): Limit {
            $site = $request->attributes->get('mailSite');

            return Limit::perMinute(60)->by('site-search-console:'.($site instanceof Site ? (string) $site->id : 'ip:'.$request->ip()))->response($tooManySearch);
        });
        RateLimiter::for('site-search-console-ip', static fn (Request $request): Limit => Limit::perMinute((int) config('ops.search_console.site_api_ip_per_minute', 1200))
            ->by('site-search-console-ip:'.$request->ip())
            ->response($tooManySearch));

        // Paid measurements of a site (docs/modules/seo-pro.md): the same two ceilings.
        $tooManySeo = static fn (): JsonResponse => SiteSeoProController::error(SeoProException::rateLimited());
        RateLimiter::for('site-seo-pro', static function (Request $request) use ($tooManySeo): Limit {
            $site = $request->attributes->get('mailSite');

            return Limit::perMinute((int) config('seo_pro.site_per_minute'))->by('site-seo-pro:'.($site instanceof Site ? (string) $site->id : 'ip:'.$request->ip()))->response($tooManySeo);
        });
        RateLimiter::for('site-seo-pro-ip', static fn (Request $request): Limit => Limit::perMinute((int) config('seo_pro.ip_per_minute'))
            ->by('site-seo-pro-ip:'.$request->ip())
            ->response($tooManySeo));

        // "A request waits" from a site (docs/modules/site-assistant.md): the same two ceilings.
        RateLimiter::for('site-assistant', static function (Request $request): Limit {
            $site = $request->attributes->get('mailSite');

            return Limit::perMinute(30)->by('site-assistant:'.($site instanceof Site ? (string) $site->id : 'ip:'.$request->ip()));
        });
        RateLimiter::for('site-assistant-ip', static fn (Request $request): Limit => Limit::perMinute(600)->by('site-assistant-ip:'.$request->ip()));

        // Push notifications of a site (docs/modules/push-gateway.md), after its signature is checked;
        // forged requests have their own ceiling (LimitForgedPush).
        $tooManyPush = static fn (Request $request, array $headers): JsonResponse => SitePushController::error('rate_limited', 429, max(1, (int) ($headers['Retry-After'] ?? 60)));
        RateLimiter::for('site-push', static function (Request $request) use ($tooManyPush): Limit {
            $site = $request->attributes->get('mailSite');

            return Limit::perMinute((int) config('ops.push.site_per_minute', 60))
                ->by('site-push:'.($site instanceof Site ? (string) $site->id : 'ip:'.$request->ip()))
                ->response($tooManyPush);
        });

        // Instagram live state of a site (docs/modules/instagram-live.md): the same two ceilings.
        RateLimiter::for('site-instagram-live', static function (Request $request) use ($tooManyPush): Limit {
            $site = $request->attributes->get('mailSite');

            return Limit::perMinute((int) config('ops.instagram_live.site_per_minute', 30))
                ->by('site-instagram-live:'.($site instanceof Site ? (string) $site->id : 'ip:'.$request->ip()))
                ->response($tooManyPush);
        });
        RateLimiter::for('site-instagram-live-ip', static fn (Request $request): Limit => Limit::perMinute((int) config('ops.instagram_live.ip_per_minute', 1200))
            ->by('site-instagram-live-ip:'.$request->ip())
            ->response($tooManyPush));

        // Scraping credit ledger (deamon-scraper worker): per-IP ceiling before the token check.
        RateLimiter::for('scraper-api', static fn (Request $request): Limit => Limit::perMinute((int) config('scraper.api_per_minute', 600))
            ->by('scraper-api:'.$request->ip()));

        // Customer host, everything with a session: a coarse ceiling per IP. Sign-in and reset
        // have their own (AuthController), the mail API the per-customer one above.
        RateLimiter::for('mail-portal', static fn (Request $request): Limit => Limit::perMinute(300)
            ->by('mail-portal:'.MailPortal::network($request))
            ->response(static fn (Request $request, array $headers): Response|JsonResponse => $request->is('api/*', 'favoriler')
                ? response()->json(['ok' => false, 'error' => 'rate_limited', 'message' => 'Çok fazla istek gönderildi. Biraz sonra yeniden deneyin.'], 429, $headers)
                : response()->view('mail-portal.message', ['title' => 'Çok fazla istek gönderildi', 'text' => 'Bir dakika bekleyip sayfayı yeniden açın.'], 429, $headers)));

        // Customer host, pages without sign-in (mailbox password link). An office shares one IP.
        RateLimiter::for('mail-portal-open', static fn (Request $request): Limit => Limit::perMinute($request->isMethodSafe() ? 60 : 20)
            ->by('mail-portal-open:'.($request->isMethodSafe() ? 'read:' : 'write:').MailPortal::network($request))
            ->response(static fn (Request $request, array $headers): Response => response()->view('mail-portal.message', [
                'title' => 'Çok fazla deneme yapıldı',
                'text' => 'Bir dakika bekleyip sayfayı yeniden açın.',
            ], 429, $headers)));

        // CoMail webmail SSO redeem (called by the webmail server).
        RateLimiter::for('comail-sso', static fn (Request $request): Limit => Limit::perMinute(30)
            ->by('comail-sso:'.$request->ip()));

        // Ops "Webmail'e gir": 10/min per signed-in user.
        RateLimiter::for('comail-webmail-ops', static fn (Request $request): Limit => Limit::perMinute(10)
            ->by('comail-webmail-ops:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        ProductionDebugGuard::assert();

        View::composer(['layouts.ops', 'layouts.guest'], function ($view): void {
            $view->with('opsAppearance', OpsAppearance::fromRequest(request()));
        });
    }
}
