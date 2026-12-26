<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\SiteAddon;
use App\Models\SitePackage;
use App\Models\SitePackageRequest;
use App\Services\SitePackages\ReceiptFile;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteAgreementRefused;
use App\Services\SitePackages\SitePackageRequestPlan;
use App\Services\SitePackages\SitePackageRequestRefused;
use App\Services\SitePackages\SitePackageRequests;
use App\Support\Lists\ListFragment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Site packages → Requests: what customer sites asked for, what approving would change,
 * and the decision. JSON answers serve the MCP tools; they never carry the receipt.
 */
class SitePackageRequestController extends Controller
{
    public function __construct(
        private readonly SiteAgreementManager $agreements,
        private readonly SitePackageRequests $requests,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->authorize('viewAny', SitePackageRequest::class);

        if ($request->wantsJson()) {
            $request->validate(['status' => ['nullable', 'string', Rule::in(['waiting', ...SitePackageRequest::STATUSES])]]);
        }
        $status = $request->query('status', '');
        $filters = [
            'q' => mb_substr(trim($request->string('q')->toString()), 0, 100),
            'status' => is_string($status) && in_array($status, ['waiting', ...SitePackageRequest::STATUSES], true) ? $status : '',
        ];

        $rows = SitePackageRequest::query()
            ->with('site')
            ->when($filters['status'] === 'waiting', fn (Builder $query) => $query->waiting())
            ->when($filters['status'] !== '' && $filters['status'] !== 'waiting', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $like = '%'.addcslashes($filters['q'], '%_\\').'%';
                $query->where(fn (Builder $inner) => $inner
                    ->where('reference', 'like', $like)
                    ->orWhere('package_name', 'like', $like)
                    ->orWhere('contact_name', 'like', $like)
                    ->orWhereHas('site', fn (Builder $site) => $site->where(fn (Builder $names) => $names->where('name', 'like', $like)->orWhere('primary_domain', 'like', $like))));
            })
            // Waiting ones on top, then the newest.
            ->orderByRaw('case when open_site_id is null then 1 else 0 end')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->wantsJson() ? min(100, max(1, $request->integer('per_page', 50))) : 50)
            ->withQueryString();

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'requests' => $rows->getCollection()->map(self::row(...))->all(),
                'waiting' => SitePackageRequest::waitingCount(),
                'page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ]);
        }

        $chips = $this->chips($filters);

        return ListFragment::respond($request, 'ops.site-packages.requests.index', 'ops.site-packages.requests._region', [
            'requests' => $rows,
            'filters' => $filters,
            'activeFilters' => $chips,
            'filtersActive' => $chips !== [],
            'total' => $rows->total() > 0 ? $rows->total() : SitePackageRequest::query()->count(),
            'packageCount' => ListFragment::wanted($request) ? 0 : SitePackage::query()->count(),
            'addonCount' => ListFragment::wanted($request) ? 0 : SiteAddon::query()->count(),
        ]);
    }

    public function show(Request $request, SitePackageRequest $packageRequest): Response|JsonResponse
    {
        $this->authorize('view', $packageRequest);

        $packageRequest->load(['site', 'decider']);
        // A decided request is history: what it would change now says nothing.
        $plan = $packageRequest->isWaiting() ? SitePackageRequestPlan::for($packageRequest) : null;

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'request' => self::row($packageRequest) + [
                    'note' => $packageRequest->note,
                    'contact_name' => $packageRequest->contact_name,
                    'contact_phone' => $packageRequest->contact_phone,
                    'receipt' => $packageRequest->hasReceipt() ? [
                        'type' => $packageRequest->receipt_mime,
                        'size' => $packageRequest->receipt_size,
                        'sent_at' => $packageRequest->receipt_at?->toIso8601String(),
                        // false = the file was deleted at the end of its retention
                        'stored' => ! $packageRequest->receiptExpired(),
                    ] : null,
                    'decided_by' => $packageRequest->decider?->name,
                    'decided_at' => $packageRequest->decided_at?->toIso8601String(),
                    'url' => route('ops.site-package-requests.show', $packageRequest),
                ],
                'change' => $plan === null ? null : [
                    'now' => $plan->now === null ? null : SitePackageRequestPlan::describe($plan->now),
                    'after' => $plan->after === null ? null : SitePackageRequestPlan::describe($plan->after),
                    'reset_to_list_price' => $plan->resets,
                    'list_price_changes' => array_map(static fn (array $row): array => ['name' => $row['name'] ?? 'total'] + $row, $plan->priceChanges),
                    'list_price_note' => $plan->priceLines() === [] ? null : implode("\n", $plan->priceLines()),
                    'limits' => (object) $plan->limitChanges(),
                    'lost_modules' => $plan->lostModules(),
                    'lost_modules_note' => $plan->lostLines() === [] ? null : implode("\n", $plan->lostLines()),
                    'blockers' => $plan->blockers,
                    'seen' => $plan->token(),
                ],
            ]);
        }

        return ListFragment::respond($request, 'ops.site-packages.requests.show', 'ops.site-packages.requests._detail', [
            'packageRequest' => $packageRequest,
            'plan' => $plan,
            'canDecide' => $request->user()?->can('decide', SitePackageRequest::class) ?? false,
            'canDownload' => $request->user()?->can('downloadReceipt', $packageRequest) ?? false,
        ]);
    }

    /** Apply to the agreement and close the request, in one transaction. */
    public function approve(Request $request, SitePackageRequest $packageRequest): RedirectResponse
    {
        $this->authorize('decide', SitePackageRequest::class);
        // What the user saw; without it nothing is applied.
        $seen = (string) $request->validate(['seen' => ['required', 'string', 'max:64']])['seen'];

        try {
            $agreement = $this->agreements->applyRequest($packageRequest, $seen, $request->user(), $request->ip());
        } catch (SitePackageRequestRefused|SiteAgreementRefused $refused) {
            return $this->back($packageRequest, 'error', $refused->getMessage());
        }

        return $this->back($packageRequest, 'status', trim(
            __('site_package_requests.flash.approved', ['reference' => $packageRequest->reference, 'site' => $packageRequest->site?->name])
            .' '.SiteAgreementController::resetSentence($agreement->resetPrices)
        ));
    }

    public function decline(Request $request, SitePackageRequest $packageRequest): RedirectResponse
    {
        $this->authorize('decide', SitePackageRequest::class);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], [], ['reason' => __('site_package_requests.actions.reason')]);

        try {
            $this->requests->decline($packageRequest, trim($validated['reason']), $request->user(), $request->ip());
        } catch (SitePackageRequestRefused $refused) {
            return $this->back($packageRequest, 'error', $refused->getMessage());
        }

        return $this->back($packageRequest, 'status', (string) __('site_package_requests.flash.declined', ['reference' => $packageRequest->reference]));
    }

    /** Always a download with a name of our own: the file came from outside. */
    public function receipt(Request $request, SitePackageRequest $packageRequest): Response
    {
        $this->authorize('downloadReceipt', $packageRequest);

        $content = base64_decode((string) $packageRequest->receipt?->content, true);
        abort_if($content === false || $content === '', 404);

        $packageRequest->site?->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'site.package_request.receipt_downloaded',
            'before' => null,
            'after' => ['request' => $packageRequest->reference],
            'ip' => $request->ip(),
        ]);

        $extension = ReceiptFile::EXTENSIONS[$packageRequest->receipt_mime] ?? 'bin';

        return response($content, 200, [
            'Content-Type' => isset(ReceiptFile::EXTENSIONS[$packageRequest->receipt_mime]) ? (string) $packageRequest->receipt_mime : 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$packageRequest->reference.'-dekont.'.$extension.'"',
            'Content-Length' => (string) strlen($content),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function back(SitePackageRequest $packageRequest, string $kind, string $message): RedirectResponse
    {
        return redirect()->route('ops.site-package-requests.show', $packageRequest)->with($kind, $message);
    }

    /**
     * @param  array{q: string, status: string}  $filters
     * @return list<array{key: string, label: string, value: string, url: string}>
     */
    private function chips(array $filters): array
    {
        $chips = [];
        foreach (array_filter($filters, static fn (string $value): bool => $value !== '') as $key => $value) {
            $chips[] = [
                'key' => $key,
                'label' => (string) __('site_package_requests.filters.'.$key),
                'value' => $key === 'status' ? (string) __('site_package_requests.statuses.'.$value) : $value,
                'url' => route('ops.site-package-requests.index', array_filter([...$filters, $key => ''])),
            ];
        }

        return $chips;
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(SitePackageRequest $request): array
    {
        return [
            'id' => $request->id,
            'reference' => $request->reference,
            'status' => $request->status,
            'site' => $request->site?->slug,
            'package' => $request->package_slug,
            // Units asked for on top of what the site has.
            // setup = one-time list price, not in `total`; from = the amount is agreed per site.
            'addons' => array_map(static fn (array $row): array => ['slug' => $row['slug'], 'name' => $row['name'], 'quantity' => $row['quantity'], 'setup' => $row['setup'] ?? null], $request->addons),
            'period' => $request->period,
            // List price of what was asked; null = a price was not set, not zero.
            'total' => $request->total,
            'currency' => $request->currency,
            'has_receipt' => $request->hasReceipt(),
            'decision_note' => $request->decision_note,
            'created_at' => $request->created_at->toIso8601String(),
        ];
    }
}
