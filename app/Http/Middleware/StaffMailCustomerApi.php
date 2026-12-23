<?php

namespace App\Http\Middleware;

use App\Models\Site;
use App\Models\User;
use App\Services\Comail\MailcowException;
use App\Services\MailCustomers\MailActor;
use App\Services\MailCustomers\MailCustomerUsage;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff on the mail API of a mail-only customer (routes/comail-endpoints.php inside Plane):
 * every role reads, Operators write, deletes and signing in to somebody's inbox are Super Admin.
 * Hands the customer and the actor to the shared controllers and keeps the stored usage fresh.
 */
final class StaffMailCustomerApi
{
    public function __construct(private readonly MailCustomerUsage $usage) {}

    public function handle(Request $request, Closure $next): Response
    {
        $site = $request->route('mailCustomer');
        $user = $request->user();
        if (! $site instanceof Site || $site->trashed()) {
            return $this->refuse('not_found', __('mail_customers.api.archived'), 404);
        }
        // The operator sets the package next to the panel; an order is the customer's own act.
        if (! $request->isMethodSafe() && $request->is('*/api/billing/*')) {
            return $this->refuse('forbidden', __('mail_customers.api.no_orders'), 403);
        }
        if (! $user instanceof User || ! $user->can($this->ability($request), $site)) {
            return $this->refuse('forbidden', __('mail_customers.api.forbidden'), 403);
        }
        // The ceiling of the panel's other "open webmail" buttons.
        if ($request->is('*/webmail-login') && RateLimiter::hit('comail-webmail-ops:'.$user->id) > 10) {
            return $this->refuse('rate_limited', __('mail_customers.api.too_many'), 429);
        }

        $request->attributes->set('mailSite', $site);
        $request->attributes->set(MailActor::ATTRIBUTE, MailActor::staff($user));
        // The shared controllers take their route values by position.
        $request->route()->forgetParameter('mailCustomer');

        return $next($request);
    }

    /**
     * After the answer went out. The overview already carries the usage; a write is measured again.
     */
    public function terminate(Request $request, Response $response): void
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site || ! $response->isSuccessful()) {
            return;
        }

        if (! $request->isMethodSafe()) {
            try {
                $this->usage->refresh($site);
            } catch (MailcowException) {
                // The hourly job measures again.
            }
        } elseif ($request->is('*/api/overview') && $response instanceof JsonResponse) {
            $usage = $response->getData(true)['usage'] ?? null;
            if (is_array($usage)) {
                $this->usage->store($site, $usage);
            }
        }
    }

    private function ability(Request $request): string
    {
        return match (true) {
            $request->isMethodSafe() => 'view',
            $request->isMethod('DELETE'),
            $request->is('*/webmail-login'),
            $request->is('*/mailboxes/bulk') && $request->input('action') === 'delete' => 'ops.danger',
            default => 'update',
        };
    }

    private function refuse(string $error, string $message, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $error, 'message' => $message], $status);
    }
}
