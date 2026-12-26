<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use App\Models\SitePackageRequest;
use App\Services\SitePackages\SitePackageRequestException;
use App\Services\SitePackages\SitePackageRequests;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "My package" screen of a customer site (`/internal/site/v1/package/*`),
 * docs/modules/site-packages.md. Same signature as CoMail; a site sees its own requests only.
 */
class SitePackageRequestController extends Controller
{
    public function __construct(private readonly SitePackageRequests $requests) {}

    public function options(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site): JsonResponse {
            $agreement = $site->agreement()->with('package')->first();
            $open = $this->requests->waiting($site);
            $last = $this->requests->last($site);

            return $this->ok([
                'current' => $agreement?->package === null ? null : [
                    'slug' => $agreement->package->slug,
                    'name' => $agreement->package->name,
                    'period' => $agreement->period,
                ],
                'currency' => SitePackageRequests::CURRENCY,
                'packages' => $this->requests->packages()->map(fn (SitePackage $package): array => [
                    ...$this->item($package),
                    'limits' => $package->limits(),
                    'all_modules' => $package->all_modules,
                    'modules' => $package->moduleSlugs(),
                ])->all(),
                'addons' => $this->requests->addons()->map(fn (SiteAddon $addon): array => [
                    ...$this->item($addon),
                    'modules' => $addon->moduleSlugs(),
                    'limits' => (object) $addon->limitSteps(),
                    // One-time fee; `from` = the amount is agreed later, this is where it starts.
                    'price_setup' => $addon->currency === SitePackageRequests::CURRENCY ? $addon->price_setup : null,
                    'price_setup_from' => $addon->price_setup_from,
                    // At most one add-on of a group, and one unit of it.
                    'exclusive_group' => $addon->exclusive_group,
                ])->all(),
                'bank' => $this->requests->bank(),
                'open_request' => $open === null ? null : self::present($open),
                'last_request' => $last === null ? null : self::present($last),
            ]);
        });
    }

    public function store(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): JsonResponse => $this->ok([
            'request' => self::present($this->requests->create($site, $this->body($request), $request->ip())),
        ], 201));
    }

    public function receipt(Request $request, string $packageRequest): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request, $packageRequest): JsonResponse {
            $body = $this->body($request);

            // The claimed `mime` is not read: the type comes from the content.
            return $this->ok(['request' => self::present($this->requests->attachReceipt(
                $site,
                $packageRequest,
                $body['filename'] ?? null,
                $body['content_base64'] ?? null,
                $request->ip(),
            ))]);
        });
    }

    public function cancel(Request $request, string $packageRequest): JsonResponse
    {
        return $this->run($request, fn (Site $site): JsonResponse => $this->ok([
            'request' => self::present($this->requests->cancel($site, $packageRequest, $request->ip())),
        ]));
    }

    public static function error(string $error, string $message, int $status, ?SitePackageRequest $request = null): JsonResponse
    {
        return response()->json(
            ['ok' => false, 'error' => $error, 'message' => $message] + ($request === null ? [] : ['request' => self::present($request)]),
            $status,
            [],
            JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(SitePackageRequest $request): array
    {
        return [
            'id' => $request->id,
            'reference' => $request->reference,
            'status' => $request->status,
            'package' => $request->package_slug === null ? null : ['slug' => $request->package_slug, 'name' => $request->package_name],
            'addons' => array_map(static fn (array $row): array => ['slug' => $row['slug'], 'name' => $row['name'], 'quantity' => $row['quantity']], $request->addons),
            'period' => $request->period,
            // null = the price will be told, never zero.
            'total' => $request->total,
            'currency' => $request->currency,
            'note' => $request->note,
            'has_receipt' => $request->hasReceipt(),
            'decision_note' => $request->decision_note,
            'created_at' => $request->created_at->toIso8601String(),
            'updated_at' => $request->updated_at->toIso8601String(),
        ];
    }

    /**
     * The answer has one currency; a price in another one is "to be told", not the wrong amount.
     *
     * @return array<string, mixed>
     */
    private function item(SitePackage|SiteAddon $item): array
    {
        $priced = $item->currency === SitePackageRequests::CURRENCY;

        return [
            'slug' => $item->slug,
            'name' => $item->name,
            'description' => $item->description,
            'price_monthly' => $priced ? $item->priceFor(SiteAgreement::PERIOD_MONTHLY) : null,
            'price_yearly' => $priced ? $item->priceFor(SiteAgreement::PERIOD_YEARLY) : null,
        ];
    }

    /**
     * @param  Closure(Site): JsonResponse  $action
     */
    private function run(Request $request, Closure $action): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site) {
            return self::error('unauthorized', 'İstek doğrulanamadı.', 401);
        }

        try {
            return $action($site);
        } catch (SitePackageRequestException $exception) {
            return self::error($exception->error, $exception->getMessage(), $exception->status, $exception->request);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true, 8);
        if (! is_array($body)) {
            throw SitePackageRequestException::validation('Gönderilen bilgiler okunamadı.');
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['ok' => true, ...$data], $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
