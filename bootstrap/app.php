<?php

use App\Http\Controllers\Internal\WatchListController;
use App\Http\Controllers\Mcp\McpController;
use App\Http\Middleware\AuthenticateMcpToken;
use App\Http\Middleware\ConvertOpsAjaxRedirect;
use App\Http\Middleware\MailPortalHeaders;
use App\Http\Middleware\RestrictGatewayHost;
use App\Http\Middleware\RestrictMailPortalHost;
use App\Http\Middleware\RestrictOpsByIp;
use App\Http\Middleware\SetOpsLocale;
use App\Http\Middleware\StartMailPortalSession;
use App\Http\Middleware\VerifyMailPortalCsrfToken;
use App\Services\MailCustomers\MailPortal;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::prefix('webhooks')
                ->name('webhooks.')
                ->group(base_path('routes/webhooks.php'));

            Route::prefix('internal/site/v1/mail')
                ->group(base_path('routes/internal-site.php'));

            Route::prefix('internal/site/v1/comail')
                ->group(base_path('routes/internal-site-comail.php'));

            Route::prefix('internal/site/v1/automation-market')
                ->group(base_path('routes/internal-site-automation-market.php'));

            Route::prefix('internal/site/v1/package')
                ->group(base_path('routes/internal-site-package.php'));

            Route::prefix('internal/site/v1/search-console')
                ->group(base_path('routes/internal-site-search-console.php'));

            Route::prefix('internal/site/v1/seo-pro')
                ->group(base_path('routes/internal-site-seo-pro.php'));

            Route::prefix('internal/site/v1/assistant')
                ->group(base_path('routes/internal-site-assistant.php'));

            Route::prefix('internal/site/v1/push')
                ->group(base_path('routes/internal-site-push.php'));

            Route::prefix('internal/site/v1/instagram-live')
                ->group(base_path('routes/internal-site-instagram-live.php'));

            Route::prefix('internal/comail/v1')
                ->group(base_path('routes/internal-comail.php'));

            // deamon-scraper worker → credit ledger: service token, no session/CSRF.
            Route::prefix('api/scraper')
                ->group(base_path('routes/api-scraper.php'));

            // CoMail hosted checkout: no session, CSRF or ops IP allowlist (providers post here).
            Route::group([], base_path('routes/pay.php'));

            Route::get('internal/ops/v1/watch-list', WatchListController::class)
                ->middleware('throttle:30,1')
                ->name('internal.watch-list');

            // Deamon MCP gateway for customers' ChatGPT: OAuth + proxy (docs/modules/deamon-mcp-gateway.md).
            Route::group([], base_path('routes/deamon-mcp.php'));

            // Customer host (posta.codron.co): mailbox password links, screen of mail-only customers.
            if (MailPortal::host() !== '') {
                Route::domain(MailPortal::host())
                    ->group(base_path('routes/mail-portal.php'));
            }

            // MCP for AI agents: bearer token, no session/CSRF (docs/modules/mcp.md).
            Route::match(['GET', 'POST', 'DELETE'], 'mcp', McpController::class)
                ->middleware(['throttle:mcp', AuthenticateMcpToken::class])
                ->name('mcp');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: env('TRUSTED_PROXIES', '*'),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        // mcp.codron.co: yalnız eklenti kapısının yolları; Plane'in geri kalanı bu alan adında 404.
        $middleware->prepend(RestrictGatewayHost::class);

        // posta.codron.co: only the customer routes; the rest of Plane is 404 there.
        $middleware->prepend(RestrictMailPortalHost::class);

        $middleware->web(append: [
            RestrictOpsByIp::class,
            SetOpsLocale::class,
            ConvertOpsAjaxRedirect::class,
        ]);

        // Customer host. Never the staff `web` group: no ops IP list, own cookie, own guard.
        $middleware->group('mail-portal', [
            MailPortalHeaders::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartMailPortalSession::class,
            ShareErrorsFromSession::class,
            VerifyMailPortalCsrfToken::class,
            SubstituteBindings::class,
        ]);

        // No session, no cookie: pages whose proof is the link itself.
        $middleware->group('mail-portal-open', [
            MailPortalHeaders::class,
            'throttle:mail-portal-open',
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('ops.fleet'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A form that fails validation puts its fields into the session. Secrets never go there.
        $exceptions->dontFlash([
            'secret', 'login', 'token', 'api_key', 'api_token', 'app_secret', 'client_secret', 'webhook_secret', 'admin_password',
            'iyzico_api_key', 'iyzico_secret', 'paytr_merchant_key', 'paytr_merchant_salt',
        ]);
    })->create();
