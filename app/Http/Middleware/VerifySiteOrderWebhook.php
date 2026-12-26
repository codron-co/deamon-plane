<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Webhooks\SiteOrderWebhookController;
use App\Models\SiteOrderSetting;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Support\ControlPlaneAgentSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/** Signed orders of the shop (docs/modules/site-orders.md). Without a stored secret the address does not exist. */
class VerifySiteOrderWebhook
{
    public const HEADER_TIMESTAMP = 'X-Site-Order-Timestamp';

    public const HEADER_NONCE = 'X-Site-Order-Nonce';

    public const HEADER_SIGNATURE = 'X-Site-Order-Signature';

    public const SKEW_SECONDS = 300;

    public const MAX_BYTES = 32 * 1024;

    public function handle(Request $request, Closure $next): Response
    {
        $settings = SiteOrderSetting::current();
        abort_unless($settings->hasSecret(), 404);

        if ((int) $request->header('Content-Length', '0') > self::MAX_BYTES || strlen($request->getContent()) > self::MAX_BYTES) {
            return SiteOrderWebhookController::error('body_too_large', 413);
        }

        $timestamp = (string) $request->header(self::HEADER_TIMESTAMP, '');
        $nonce = (string) $request->header(self::HEADER_NONCE, '');
        if (! ctype_digit($timestamp) || strlen($timestamp) > 12 || abs(now()->timestamp - (int) $timestamp) > self::SKEW_SECONDS || ! self::nonceIsWellFormed($nonce)) {
            return $this->denied();
        }
        if (! ControlPlaneAgentSignature::matches((string) $settings->webhook_secret, $timestamp, $nonce, $request->getContent(), (string) $request->header(self::HEADER_SIGNATURE, ''))) {
            return $this->denied();
        }

        // After the signature, so nobody else can use up a nonce. Kept longer than a timestamp stays valid.
        if (! Cache::add('site-order-webhook:nonce:'.hash('sha256', $nonce), 1, self::SKEW_SECONDS * 2 + 60)) {
            return $this->denied();
        }

        return $next($request);
    }

    private static function nonceIsWellFormed(string $nonce): bool
    {
        return strlen($nonce) >= ControlPlaneAgentContract::NONCE_MIN_LENGTH
            && strlen($nonce) <= ControlPlaneAgentContract::NONCE_MAX_LENGTH
            && preg_match('/\A[A-Za-z0-9._-]+\z/', $nonce) === 1;
    }

    private function denied(): Response
    {
        return SiteOrderWebhookController::error('unauthorized', 401);
    }
}
