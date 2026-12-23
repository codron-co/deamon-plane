<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Push\PushException;
use App\Services\Push\PushGate;
use App\Services\Push\PushSend;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Push notifications of a site's app (`/internal/site/v1/push/*`), docs/modules/push-gateway.md. */
class SitePushController extends Controller
{
    public function __construct(private readonly PushGate $gate) {}

    public function status(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): array {
            PushSend::body($request->getContent(), 'push.status');

            return $this->gate->status($site);
        });
    }

    public function send(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): array => [
            'ok' => true,
            'results' => $this->gate->send($site, PushSend::from($request->getContent())),
        ]);
    }

    public static function error(string $error, int $status, ?int $retryAfter = null): JsonResponse
    {
        return response()->json(
            ['ok' => false, 'error' => $error] + ($retryAfter === null ? [] : ['retry_after' => $retryAfter]),
            $status,
            $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter],
        );
    }

    /** @param  Closure(Site): array<string, mixed>  $action */
    private function run(Request $request, Closure $action): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site) {
            return self::error('unauthorized', 401);
        }
        try {
            return response()->json($action($site));
        } catch (PushException $exception) {
            return self::error($exception->error, $exception->status, $exception->retryAfter);
        }
    }
}
