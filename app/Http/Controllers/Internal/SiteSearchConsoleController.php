<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\SearchConsole\SearchConsoleException;
use App\Services\SearchConsole\SearchConsoleInput;
use App\Services\SearchConsole\SiteSearchConsole;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Search data for the "Deamon SEO+" add-on (`/internal/site/v1/search-console/*`),
 * docs/modules/search-console.md. Same signature as CoMail; a site sees its own hosts only.
 */
class SiteSearchConsoleController extends Controller
{
    public function __construct(private readonly SiteSearchConsole $search) {}

    public function status(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): array {
            SearchConsoleInput::nothing($request);

            return $this->search->status($site);
        });
    }

    public function query(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => ['rows' => $this->search->query($site, SearchConsoleInput::query($request))]);
    }

    public function inspect(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => ['result' => $this->search->inspect($site, SearchConsoleInput::url($request))]);
    }

    public function sitemaps(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): array {
            SearchConsoleInput::nothing($request);

            return ['sitemaps' => $this->search->sitemaps($site)];
        });
    }

    public function submitSitemap(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): array {
            $this->search->submitSitemap($site, SearchConsoleInput::sitemap($request));

            return ['submitted' => true];
        });
    }

    public static function error(string $error, string $message, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $error, 'message' => $message], $status, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  Closure(Site): array<string, mixed>  $action
     */
    private function run(Request $request, Closure $action): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site) {
            return self::error('unauthorized', 'İstek doğrulanamadı.', 401);
        }

        try {
            $this->search->requireAddon($site);

            return response()->json(
                ['ok' => true, ...$action($site)],
                200,
                [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE,
            );
        } catch (SearchConsoleException $exception) {
            return self::error($exception->error, $exception->getMessage(), $exception->status);
        }
    }
}
