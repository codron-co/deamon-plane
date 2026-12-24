<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\SeoPro\SeoPro;
use App\Services\SeoPro\SeoProException;
use App\Services\SeoPro\SeoProInput;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Paid measurements for the "Deamon SEO Pro" add-on (`/internal/site/v1/seo-pro/*`),
 * docs/modules/seo-pro.md. Same signature as the search data; a site measures its own hosts only.
 */
class SiteSeoProController extends Controller
{
    public function __construct(private readonly SeoPro $seo) {}

    public function status(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): array {
            SeoProInput::nothing($request);

            return $this->seo->status($site);
        });
    }

    public function keywords(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => $this->seo->keywords($site, SeoProInput::keywords($request)));
    }

    public function rank(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => $this->seo->rank($site, SeoProInput::rank($request)));
    }

    public function backlinks(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => $this->seo->backlinks($site, SeoProInput::backlinks($request)));
    }

    public function mapPoint(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => $this->seo->mapPoint($site, SeoProInput::mapPoint($request)));
    }

    public function answer(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => $this->seo->answer($site, SeoProInput::question($request)));
    }

    public function pageSpeed(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => $this->seo->pageSpeed($site, SeoProInput::page($request)));
    }

    public static function error(SeoProException $exception): JsonResponse
    {
        return response()->json(
            ['ok' => false, 'error' => $exception->error, 'message' => $exception->getMessage()],
            $exception->status,
            $exception->retryAfter === null ? [] : ['Retry-After' => (string) $exception->retryAfter],
            JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * @param  Closure(Site): array<string, mixed>  $action
     */
    private function run(Request $request, Closure $action): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site) {
            return response()->json(['ok' => false, 'error' => 'unauthorized', 'message' => 'İstek doğrulanamadı.'], 401, [], JSON_UNESCAPED_UNICODE);
        }

        try {
            $this->seo->requireAddon($site);

            return response()->json(
                ['ok' => true, ...$action($site)],
                200,
                [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE,
            );
        } catch (SeoProException $exception) {
            return self::error($exception);
        }
    }
}
