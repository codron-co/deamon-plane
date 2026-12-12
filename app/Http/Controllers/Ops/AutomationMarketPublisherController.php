<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AutomationMarketListing;
use App\Models\AutomationMarketSite;
use App\Models\Site;
use App\Services\AutomationMarket\MarketReview;
use App\Support\Lists\ListFragment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Sites as market publishers: the official flag and the right to publish. */
class AutomationMarketPublisherController extends Controller
{
    private const SHOW = ['publishing', 'official', 'blocked'];

    public function __construct(private readonly MarketReview $review) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', AutomationMarketListing::class);

        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $show = $request->string('show')->toString();
        $show = in_array($show, self::SHOW, true) ? $show : '';
        $term = '%'.addcslashes($search, '%_\\').'%';

        $sites = Site::query()
            ->select('sites.*')
            ->addSelect([
                'market_listings' => AutomationMarketListing::query()->selectRaw('count(*)')->whereColumn('site_id', 'sites.id')->whereNull('withdrawn_at')->whereNull('hidden_at'),
                'market_listings_all' => AutomationMarketListing::query()->selectRaw('count(*)')->whereColumn('site_id', 'sites.id'),
            ])
            ->when($search !== '', static fn (Builder $query): Builder => $query->where(static fn (Builder $inner): Builder => $inner
                ->where('name', 'like', $term)->orWhere('slug', 'like', $term)->orWhere('primary_domain', 'like', $term)))
            ->when($show === 'publishing', static fn (Builder $query): Builder => $query->whereIn('id', AutomationMarketListing::query()->whereNotNull('site_id')->select('site_id')))
            ->when($show === 'official', static fn (Builder $query): Builder => $query->whereIn('id', AutomationMarketSite::query()->where('is_official', true)->select('site_id')))
            ->when($show === 'blocked', static fn (Builder $query): Builder => $query->whereIn('id', AutomationMarketSite::query()->whereNotNull('publish_blocked_at')->select('site_id')))
            ->orderByDesc('market_listings_all')
            ->orderBy('name')
            ->paginate(50)
            ->withQueryString();

        return ListFragment::respond($request, 'ops.automation-market.publishers', 'ops.automation-market._publishers', [
            'sites' => $sites,
            'states' => AutomationMarketSite::query()->whereIn('site_id', $sites->getCollection()->modelKeys())->get()->keyBy('site_id'),
            'search' => $search,
            'show' => $show,
            'filtersActive' => $search !== '' || $show !== '',
            'canReview' => $request->user()?->can('review', AutomationMarketListing::class) ?? false,
            'canSetOfficial' => $request->user()?->can('setOfficial', AutomationMarketListing::class) ?? false,
        ]);
    }

    public function official(Request $request, Site $site): RedirectResponse
    {
        $this->authorize('setOfficial', AutomationMarketListing::class);
        $official = (bool) $request->validate(['official' => ['required', 'boolean']])['official'];
        $hidden = $this->review->setOfficial($site, $official, $request->user(), $request->ip());

        $message = __('automation_market.flash.'.($official ? 'official_on' : 'official_off'), ['site' => $site->name]);

        return $this->back($hidden > 0 ? $message.' '.__('automation_market.flash.listings_hidden', ['count' => $hidden]) : $message);
    }

    public function block(Request $request, Site $site): RedirectResponse
    {
        $this->authorize('review', AutomationMarketListing::class);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:300'],
            'hide_listings' => ['nullable', 'boolean'],
        ], [], ['reason' => __('automation_market.actions.reason')]);
        $hidden = $this->review->block($site, trim($validated['reason']), (bool) ($validated['hide_listings'] ?? false), $request->user(), $request->ip());

        $message = __('automation_market.flash.blocked', ['site' => $site->name]);

        return $this->back($hidden > 0 ? $message.' '.__('automation_market.flash.listings_hidden', ['count' => $hidden]) : $message);
    }

    public function unblock(Request $request, Site $site): RedirectResponse
    {
        $this->authorize('review', AutomationMarketListing::class);
        $this->review->unblock($site, $request->user(), $request->ip());

        return $this->back(__('automation_market.flash.unblocked', ['site' => $site->name]));
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->back(fallback: route('ops.automation-market.publishers'))->with('status', $message);
    }
}
