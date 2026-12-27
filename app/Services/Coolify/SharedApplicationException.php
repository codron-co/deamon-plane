<?php

namespace App\Services\Coolify;

use App\Models\AppInstance;
use App\Models\Site;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * An application-level Coolify operation was refused because more than one site
 * depends on the application. Nothing was sent to Coolify.
 *
 * A CoolifyApiException, so every caller that already reports Coolify failures
 * reports this one; 423 is neither "not found", "conflict" nor "transient", the
 * three statuses callers swallow, force or retry.
 */
class SharedApplicationException extends CoolifyApiException implements HttpExceptionInterface
{
    public const STATUS = 423;

    public static function pooledSite(Site $site, AppInstance $pool): self
    {
        return new self((string) __('coolify.errors.app_pooled', ['site' => $site->name, 'pool' => $pool->name]), self::STATUS);
    }

    public static function poolApplication(AppInstance $pool): self
    {
        return new self((string) __('coolify.errors.app_is_pool', ['pool' => $pool->name]), self::STATUS);
    }

    /**
     * @param  list<string>  $names  sites on the application
     */
    public static function sharedApplication(array $names): self
    {
        return new self((string) __('coolify.errors.app_shared', ['sites' => implode(', ', $names)]), self::STATUS);
    }

    /**
     * A cancel whose deployment could not be tied to the caller's own application.
     */
    public static function unknownDeployment(string $deploymentUuid): self
    {
        return new self((string) __('coolify.errors.deployment_owner_unknown', ['deployment' => $deploymentUuid]), self::STATUS);
    }

    public static function notRecognised(string $method, string $path): self
    {
        return new self("Coolify write [{$method} {$path}] is unknown to CoolifyAppGuard and was refused.", self::STATUS);
    }

    public function getStatusCode(): int
    {
        return self::STATUS;
    }

    /**
     * @return array<string, mixed>
     */
    public function getHeaders(): array
    {
        return [];
    }

    /**
     * For a controller that does not catch it: the panel shows the reason like any
     * other refused action instead of an error page.
     */
    public function render(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => false, 'type' => 'error', 'message' => $this->getMessage()], self::STATUS);
        }

        if ($request->isMethodSafe() || ! $request->hasSession()) {
            return response(e($this->getMessage()), self::STATUS);
        }

        return back()->with('error', $this->getMessage());
    }
}
