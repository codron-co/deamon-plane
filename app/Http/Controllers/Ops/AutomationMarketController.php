<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AutomationMarketListing;
use App\Models\AutomationMarketReport;
use App\Models\AutomationMarketVersion;
use App\Services\AutomationMarket\MarketGraphReader;
use App\Services\AutomationMarket\MarketReview;
use App\Support\Lists\ListFragment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Automation market for operators: what sites published, read step by step, and the
 * decisions about it. JSON answers serve the MCP tools.
 */
class AutomationMarketController extends Controller
{
    public function __construct(
        private readonly MarketReview $review,
        private readonly MarketGraphReader $reader,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->authorize('viewAny', AutomationMarketListing::class);

        $filters = [
            'q' => mb_substr(trim($request->string('q')->toString()), 0, 100),
            'badge' => $this->choice($request, 'badge', AutomationMarketListing::BADGES),
            'status' => $this->choice($request, 'status', AutomationMarketListing::STATUSES),
            'reports' => $this->choice($request, 'reports', ['open']),
        ];

        $query = AutomationMarketListing::query()
            ->with(['site', 'marketSite'])
            ->withCount(['reports as open_reports_count' => $this->openReports(...)])
            ->withStatus($filters['status'])
            ->withBadge($filters['badge'])
            ->when($filters['reports'] === 'open', fn (Builder $query): Builder => $query->whereHas('reports', $this->openReports(...)))
            ->when($filters['q'] !== '', static fn (Builder $query): Builder => $query->where(static function (Builder $inner) use ($filters): void {
                $inner->where(static fn (Builder $texts): Builder => $texts->matching($filters['q'], ['name', 'summary', 'publisher', 'description', 'trigger_key', 'actions']))
                    ->orWhereHas('site', static fn (Builder $site): Builder => $site->where('name', 'like', '%'.addcslashes($filters['q'], '%_\\').'%')
                        ->orWhere('primary_domain', 'like', '%'.addcslashes($filters['q'], '%_\\').'%'));
            }))
            ->orderByDesc('version_published_at')
            ->orderByDesc('id');

        $listings = $query->paginate($request->wantsJson() ? min(100, max(1, $request->integer('per_page', 50))) : 50)->withQueryString();

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'listings' => $listings->getCollection()->map(fn (AutomationMarketListing $listing): array => $this->row($listing))->all(),
                'page' => $listings->currentPage(),
                'last_page' => $listings->lastPage(),
                'total' => $listings->total(),
            ]);
        }

        $chips = $this->chips($filters);

        return ListFragment::respond($request, 'ops.automation-market.index', 'ops.automation-market._region', [
            'listings' => $listings,
            'filters' => $filters,
            'activeFilters' => $chips,
            'filtersActive' => $chips !== [],
            'total' => $listings->total() > 0 ? $listings->total() : AutomationMarketListing::query()->count(),
            'summary' => ListFragment::wanted($request) ? null : [
                'unverified' => AutomationMarketListing::query()->withStatus('published')->withBadge('community')->count(),
                'reports' => AutomationMarketListing::query()->whereHas('reports', $this->openReports(...))->count(),
                'published' => AutomationMarketListing::query()->withStatus('published')->count(),
                'hidden' => AutomationMarketListing::query()->withStatus('hidden')->count(),
            ],
        ]);
    }

    public function show(Request $request, AutomationMarketListing $listing): Response|JsonResponse
    {
        $this->authorize('view', $listing);

        $listing->load(['site', 'marketSite', 'verifier', 'hider', 'reports' => static fn ($reports) => $reports->with(['site', 'closer'])
            ->orderByRaw('closed_at is not null')->orderByDesc('id')->limit(50)]);
        $versions = AutomationMarketVersion::query()->where('listing_id', $listing->id)->orderByDesc('version')
            ->limit(50)->get(['id', 'version', 'name', 'publisher', 'cms_version', 'created_at']);
        $wanted = $request->integer('version') ?: $listing->version;
        $shown = AutomationMarketVersion::query()->where('listing_id', $listing->id)->where('version', $wanted)->firstOrFail();
        $content = $this->reader->read($shown->graphArray());

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'listing' => [
                    ...$this->row($listing),
                    'description' => $shown->description,
                    'cms_version' => $shown->cms_version,
                    'modules' => $shown->modules,
                    'shown_version' => $shown->version,
                    'hidden_reason' => $listing->hidden_reason,
                    'url' => route('ops.automation-market.show', $listing),
                ],
                ...$content,
                'versions' => $versions->map(static fn (AutomationMarketVersion $version): array => [
                    'version' => $version->version, 'name' => $version->name, 'publisher' => $version->publisher, 'created_at' => $version->created_at->toIso8601String(),
                ])->all(),
                'reports' => $listing->reports->map(static fn (AutomationMarketReport $report): array => [
                    'id' => $report->id, 'version' => $report->version, 'reason' => $report->reason, 'note' => $report->note,
                    'site' => $report->site?->slug, 'open' => $report->isOpen(), 'created_at' => $report->created_at?->toIso8601String(),
                ])->all(),
            ]);
        }

        return ListFragment::respond($request, 'ops.automation-market.show', 'ops.automation-market._detail', [
            'listing' => $listing,
            'shown' => $shown,
            'versions' => $versions,
            'content' => $content,
            'triggerLabel' => $this->reader->title($listing->trigger_key === 'schedule' || $listing->trigger_key === 'manual' ? $listing->trigger_key : 'trigger', $listing->trigger_key),
            'canReview' => $request->user()?->can('review', AutomationMarketListing::class) ?? false,
        ]);
    }

    public function verify(Request $request, AutomationMarketListing $listing): RedirectResponse
    {
        $this->authorize('review', AutomationMarketListing::class);
        $version = $this->seenVersion($request);
        $done = $this->review->verify($listing, $version, $request->user(), $request->ip());
        if (! $done && $listing->refresh()->status() !== 'published') {
            return redirect()->route('ops.automation-market.show', $listing)->with('error', __('automation_market.flash.not_published'));
        }

        return $this->back($listing, $done, __('automation_market.flash.verified', ['name' => $listing->name, 'version' => $version]));
    }

    public function unverify(Request $request, AutomationMarketListing $listing): RedirectResponse
    {
        $this->authorize('review', AutomationMarketListing::class);
        $this->review->unverify($listing, $request->user(), $request->ip());

        return $this->back($listing, true, __('automation_market.flash.unverified', ['name' => $listing->name]));
    }

    public function hide(Request $request, AutomationMarketListing $listing): RedirectResponse
    {
        $this->authorize('review', AutomationMarketListing::class);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], [], ['reason' => __('automation_market.actions.reason')]);
        $this->review->hide($listing, trim($validated['reason']), $request->user(), $request->ip());

        return $this->back($listing, true, __('automation_market.flash.hidden', ['name' => $listing->name]));
    }

    public function unhide(Request $request, AutomationMarketListing $listing): RedirectResponse
    {
        $this->authorize('review', AutomationMarketListing::class);
        $done = $this->review->unhide($listing, $this->seenVersion($request), $request->user(), $request->ip());

        return $this->back($listing, $done, __('automation_market.flash.unhidden', ['name' => $listing->name]));
    }

    public function closeReport(Request $request, AutomationMarketListing $listing, int $report): RedirectResponse
    {
        $this->authorize('review', AutomationMarketListing::class);
        $row = AutomationMarketReport::query()->where('listing_id', $listing->id)->findOrFail($report);
        $this->review->closeReport($row, $request->user(), $request->ip());

        return $this->back($listing, true, __('automation_market.flash.report_closed'));
    }

    /** The version on the operator's screen; without it nothing is decided. */
    private function seenVersion(Request $request): int
    {
        return (int) $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
    }

    private function back(AutomationMarketListing $listing, bool $done, string $message): RedirectResponse
    {
        return redirect()->route('ops.automation-market.show', $listing)
            ->with($done ? 'status' : 'error', $done ? $message : __('automation_market.flash.newer_version'));
    }

    /**
     * @param  list<string>  $allowed
     */
    private function choice(Request $request, string $key, array $allowed): string
    {
        $value = $request->query($key, '');
        if ($request->wantsJson()) {
            $request->validate([$key => ['nullable', 'string', Rule::in($allowed)]]);
        }

        return is_string($value) && in_array($value, $allowed, true) ? $value : '';
    }

    /**
     * @param  Builder<AutomationMarketReport>  $reports
     */
    private function openReports(Builder $reports): void
    {
        $reports->whereNull('closed_at');
    }

    /**
     * @param  array{q: string, badge: string, status: string, reports: string}  $filters
     * @return list<array{key: string, label: string, value: string, url: string}>
     */
    private function chips(array $filters): array
    {
        $chips = [];
        foreach (array_filter($filters, static fn (string $value): bool => $value !== '') as $key => $value) {
            $chips[] = [
                'key' => $key,
                'label' => (string) __('automation_market.filters.'.$key),
                'value' => match ($key) {
                    'badge' => (string) __('automation_market.badges.'.$value),
                    'status' => (string) __('automation_market.statuses.'.$value),
                    'reports' => (string) __('automation_market.filters.reports_open'),
                    default => $value,
                },
                'url' => route('ops.automation-market.index', array_filter([...$filters, $key => ''])),
            ];
        }

        return $chips;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AutomationMarketListing $listing): array
    {
        return [
            'id' => $listing->id,
            'name' => $listing->name,
            'summary' => $listing->summary,
            'category' => $listing->category,
            'badge' => $listing->badge(),
            'status' => $listing->status(),
            'publisher' => $listing->publisher,
            'site' => $listing->site?->slug,
            'version' => $listing->version,
            'verified_version' => $listing->verified_version,
            'installs' => $listing->installs,
            'open_reports' => (int) ($listing->open_reports_count ?? $listing->reports()->whereNull('closed_at')->count()),
            'trigger' => $listing->trigger_key,
            'actions' => $listing->actions,
            'published_at' => $listing->published_at->toIso8601String(),
            'updated_at' => $listing->version_published_at->toIso8601String(),
        ];
    }
}
