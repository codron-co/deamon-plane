<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\InstagramLive\InstagramLive;
use App\Services\InstagramLive\InstagramLiveException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Instagram live state of the signing site (`/internal/site/v1/instagram-live/*`), docs/modules/instagram-live.md. */
class SiteInstagramLiveController extends Controller
{
    public function __construct(private readonly InstagramLive $live) {}

    public function status(Request $request): JsonResponse
    {
        return $this->run($request, 'status', [], fn (Site $site): array => $this->live->status($site));
    }

    public function connect(Request $request): JsonResponse
    {
        return $this->run($request, 'connect', ['return'], fn (Site $site, array $body): array => [
            'ok' => true,
            'url' => $this->live->connectUrl($site, is_string($body['return']) ? $body['return'] : ''),
            'expires_in' => InstagramLive::LINK_SECONDS,
        ]);
    }

    public function live(Request $request): JsonResponse
    {
        return $this->run($request, 'live', [], fn (Site $site): array => ['ok' => true, 'live' => $this->live->live($site)]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        return $this->run($request, 'disconnect', [], function (Site $site): array {
            $this->live->disconnect($site);

            return ['ok' => true];
        });
    }

    /**
     * The signature does not cover the address, so the body names its purpose and nothing it does not need.
     *
     * @param  list<string>  $fields
     * @param  Closure(Site, array<string, mixed>): array<string, mixed>  $action
     */
    private function run(Request $request, string $call, array $fields, Closure $action): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site) {
            return SitePushController::error('unauthorized', 401);
        }
        $body = json_decode($request->getContent(), true);
        if (! is_array($body) || ($body['purpose'] ?? null) !== 'instagram-live.'.$call
            || array_diff(array_keys($body), ['purpose', ...$fields]) !== [] || array_diff($fields, array_keys($body)) !== []) {
            return SitePushController::error('invalid', 422);
        }
        try {
            return response()->json($action($site, $body));
        } catch (InstagramLiveException $exception) {
            return SitePushController::error($exception->error, $exception->status, $exception->retryAfter);
        }
    }
}
