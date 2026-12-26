<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SiteAgreement;
use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Services\SiteOrders\SiteOrderRefused;
use App\Services\SiteOrders\SiteOrders;
use App\Services\SitePackages\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Orders and renewals paid in the shop. The contract is in docs/modules/site-orders.md. */
class SiteOrderWebhookController extends Controller
{
    public const EVENT_PAID = 'order.paid';

    public const EVENT_RENEWED = 'order.renewed';

    public function __invoke(Request $request, SiteOrders $orders): JsonResponse
    {
        // Off: nothing is recorded. The shop keeps the order and sends it again.
        if (! SiteOrderSetting::isOn()) {
            return self::error('closed', 503)->header('Retry-After', '900');
        }

        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $validator = Validator::make($body, self::rules($body['event'] ?? null));
        if ($validator->fails()) {
            return self::error('validation_failed', 422, ['errors' => $validator->errors()->toArray()]);
        }
        $data = $validator->validated();
        $data['amount'] = (string) Money::toDecimal(Money::toMinor((string) $data['amount']));
        // Not validated: what the cart asked for never refuses a paid order.
        $data['meta'] = $body['meta'] ?? null;

        try {
            ['order' => $order, 'duplicate' => $duplicate] = $data['event'] === self::EVENT_PAID
                ? $orders->place($data, $request->ip())
                : $orders->renew($data, $request->ip());
        } catch (SiteOrderRefused $refused) {
            if ($refused->status < 500) {
                $this->reject($request, $data, $refused);
            }

            return self::error($refused->error, $refused->status);
        }

        return response()->json([
            'ok' => true,
            'duplicate' => $duplicate,
            'order_no' => $order->order_no,
            'status' => $order->status,
            'address' => $order->url(),
            'period_end' => $order->period_end?->toIso8601String(),
        ], $duplicate || $data['event'] === self::EVENT_RENEWED ? 200 : 201);
    }

    /** @param  array<string, mixed>  $extra */
    public static function error(string $code, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $code, 'message' => trans('site_orders.refused.'.$code, [], 'tr')] + $extra, $status);
    }

    /** @return array<string, mixed> */
    private static function rules(mixed $event): array
    {
        $number = ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]{2,63}\z/'];
        $rules = [
            'event' => ['required', Rule::in([self::EVENT_PAID, self::EVENT_RENEWED])],
            'order_no' => [...$number, 'not_regex:/\A'.preg_quote(SiteOrders::MANUAL_PREFIX, '/').'/i'],
            'payment_no' => $number,
            'period' => ['required', Rule::in(SiteAgreement::PERIODS)],
            'amount' => ['required', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (! (is_string($value) || is_int($value) || is_float($value)) || Money::toMinor((string) $value) === null) {
                    $fail('The amount must be a number with at most two decimals.');
                }
            }],
            'currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
        ];
        if ($event === self::EVENT_RENEWED) {
            // An order opened in the panel can be renewed in the shop.
            $rules['order_no'] = $number;

            return $rules;
        }

        return $rules + [
            'package' => ['required', 'string', 'max:64'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'customer.email' => ['required', 'string', 'email:rfc', 'max:190'],
            'customer.phone' => ['nullable', 'string', 'max:40', 'regex:/\A[0-9+() .-]+\z/'],
            'site' => ['required', 'array'],
            'site.name' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'site.subdomain' => ['nullable', 'string', 'max:63'],
            'site.domain' => ['nullable', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]\z/i'],
        ];
    }

    /** A signed order that was refused is money without a site, so the operators see it in the activity list. */
    private function reject(Request $request, array $data, SiteOrderRefused $refused): void
    {
        AuditLog::query()->create([
            'actor_user_id' => null,
            'action' => 'site_order.rejected',
            'subject_type' => SiteOrder::class,
            'subject_id' => substr((string) $data['order_no'], 0, 26),
            'before' => null,
            'after' => [
                'order' => $data['order_no'], 'reason' => $refused->error, 'package' => $data['package'] ?? null,
                'period' => $data['period'], 'amount' => $data['amount'], 'currency' => $data['currency'],
            ],
            'ip' => $request->ip(),
        ]);
    }
}
