<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\ScraperCreditPack;
use App\Models\ScraperLedgerEntry;
use App\Models\Site;
use App\Services\Scraper\ScraperException;
use App\Services\Scraper\ScraperLedger;
use App\Services\Scraper\ScraperPackages;
use App\Services\Scraper\ScraperSettingsAgent;
use App\Services\Scraper\ScraperSiteToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Site detail → Infrastructure → Scraping card (and MCP get_scraper_wallet,
 * set_scraper_package, grant_scraper_credits, push_scraper_settings).
 * Package and credit changes need Super Admin (SitePolicy::manageScraperCredits);
 * the settings push needs ops write (super_admin / operator). Writes land in the audit log.
 * The site token is never rendered, returned or audited.
 */
class SiteScraperController extends Controller
{
    public function __construct(
        private readonly ScraperLedger $ledger,
        private readonly ScraperSettingsAgent $agent,
    ) {}

    /** JSON wallet: balance, packs, recent movements (MCP `get_scraper_wallet`). */
    public function show(Site $site): JsonResponse
    {
        $this->authorize('view', $site);

        return response()->json(['ok' => true, 'type' => 'status', 'message' => ''] + $this->walletPayload($site));
    }

    public function package(Request $request, Site $site): JsonResponse|RedirectResponse
    {
        $this->authorize('manageScraperCredits', $site);

        $validated = $request->validate([
            'package' => ['required', 'string', Rule::in(ScraperPackages::slugs())],
            'restart_period' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $before = $this->ledger->wallet($site)->package;
        $wallet = $this->ledger->setPackage(
            $site,
            (string) $validated['package'],
            ScraperLedger::userActor($request->user()?->id),
            filled($validated['reason'] ?? null) ? (string) $validated['reason'] : null,
            (bool) ($validated['restart_period'] ?? false),
        );

        $this->audit($request, $site, 'scraper.package_changed', ['package' => $before], [
            'package' => $wallet->package,
            'restart_period' => (bool) ($validated['restart_period'] ?? false),
            'period_end' => $wallet->period_end?->toIso8601String(),
            'reason' => $validated['reason'] ?? null,
        ]);

        return $this->done($request, $site, (string) __('scraper.flash.package_saved', ['package' => __('scraper.packages.'.$wallet->package)]));
    }

    public function grant(Request $request, Site $site): JsonResponse|RedirectResponse
    {
        $this->authorize('manageScraperCredits', $site);

        $validated = $request->validate([
            'kind' => ['required', 'string', Rule::in(['pack', 'grant', 'deduct'])],
            'credits' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $kind = (string) $validated['kind'];
        $reason = trim((string) $validated['reason']);
        $userId = $request->user()?->id;

        try {
            if ($kind === 'deduct') {
                $credits = (int) ($validated['credits'] ?? 0);
                if ($credits < 1) {
                    return $this->fail($request, $site, (string) __('scraper.errors.credits_required'));
                }
                $removed = $this->ledger->deduct($site, $credits, $userId, $reason);
                $this->audit($request, $site, 'scraper.credits_deducted', null, ['requested' => $credits, 'removed' => $removed, 'reason' => $reason]);

                return $this->done($request, $site, (string) __('scraper.flash.deducted', ['credits' => number_format($removed, 0, ',', '.')]));
            }

            $credits = (int) ($validated['credits'] ?? ($kind === 'pack' ? ScraperPackages::packCredits() : 0));
            if ($credits < 1) {
                return $this->fail($request, $site, (string) __('scraper.errors.credits_required'));
            }
            $days = (int) ($validated['days'] ?? ScraperPackages::packDays());
            $pack = $this->ledger->grantPack(
                $site,
                $credits,
                $days,
                $kind === 'pack' ? ScraperCreditPack::SOURCE_PURCHASE : ScraperCreditPack::SOURCE_GRANT,
                $userId,
                $reason,
            );
        } catch (ScraperException $exception) {
            return $this->fail($request, $site, $exception->getMessage());
        }

        $this->audit($request, $site, $kind === 'pack' ? 'scraper.pack_added' : 'scraper.credits_granted', null, [
            'pack_id' => $pack->id,
            'credits' => $credits,
            'expires_at' => $pack->expires_at->toIso8601String(),
            'reason' => $reason,
        ]);

        return $this->done($request, $site, (string) __('scraper.flash.granted', [
            'credits' => number_format($credits, 0, ',', '.'),
            'date' => $pack->expires_at->format('Y-m-d'),
        ]));
    }

    public function push(Request $request, Site $site): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $site);

        $error = $this->agent->push($site);
        $this->audit($request, $site, $error === null ? 'scraper.settings_pushed' : 'scraper.settings_push_failed', null, [
            'enabled' => true,
            'worker_url' => (string) config('scraper.worker_url'),
            'error' => $error,
        ]);

        if ($error !== null) {
            return $this->fail($request, $site, (string) __('scraper.flash.push_failed', ['reason' => $this->errorLabel($error)]));
        }

        return $this->done($request, $site, (string) __('scraper.flash.pushed'));
    }

    /**
     * @return array<string, mixed>
     */
    private function walletPayload(Site $site): array
    {
        $balance = $this->ledger->balance($site);
        $wallet = $this->ledger->wallet($site);

        return [
            'wallet' => $balance + [
                'period_start' => $wallet->period_start?->toIso8601String(),
                'packs' => $wallet->activePacksQuery()->get()->map(fn (ScraperCreditPack $pack): array => [
                    'id' => $pack->id,
                    'source' => $pack->source,
                    'credits_total' => $pack->credits_total,
                    'credits_left' => $pack->credits_left,
                    'expires_at' => $pack->expires_at->toIso8601String(),
                ])->all(),
                'settings_push' => [
                    'state' => $wallet->pushState(),
                    'pushed_at' => $wallet->settings_pushed_at?->toIso8601String(),
                    'error' => $wallet->settings_push_error,
                    'configured' => ScraperSiteToken::configured() && trim((string) config('scraper.worker_url')) !== '',
                ],
            ],
            'entries' => $wallet->entries()->orderByDesc('id')->limit(20)->get()->map(fn (ScraperLedgerEntry $entry): array => [
                'type' => $entry->type,
                'credits' => $entry->credits,
                'places' => $entry->places,
                'run_ref' => $entry->run_ref,
                'actor' => $entry->actor,
                'reason' => is_array($entry->meta) ? ($entry->meta['reason'] ?? null) : null,
                'at' => $entry->created_at?->toIso8601String(),
            ])->all(),
            'catalog' => [
                'currency' => (string) config('scraper.currency', 'TRY'),
                'vat_included' => (bool) config('scraper.vat_included', false),
                'free' => ['credits' => ScraperPackages::freeCredits(), 'places' => ScraperPackages::freePlaces()],
                'packages' => collect(ScraperPackages::slugs())->map(fn (string $slug): array => [
                    'slug' => $slug,
                    'credits' => ScraperPackages::credits($slug),
                    'price' => ScraperPackages::price($slug),
                ])->all(),
                'pack' => ['credits' => ScraperPackages::packCredits(), 'price' => ScraperPackages::packPrice(), 'days' => ScraperPackages::packDays()],
            ],
        ];
    }

    private function errorLabel(string $error): string
    {
        $key = str_starts_with($error, 'http_') ? 'http_error' : $error;
        $label = __('scraper.push_errors.'.$key);

        return is_string($label) && $label !== 'scraper.push_errors.'.$key
            ? $label.(str_starts_with($error, 'http_') ? ' '.substr($error, 5) : '')
            : $error;
    }

    private function done(Request $request, Site $site, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'type' => 'status', 'message' => $message] + $this->walletPayload($site));
        }

        return redirect()->to(route('ops.sites.show', $site).'#site-scraper')->with('status', $message);
    }

    private function fail(Request $request, Site $site, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => false, 'type' => 'error', 'message' => $message], 422);
        }

        return redirect()->to(route('ops.sites.show', $site).'#site-scraper')->with('error', $message);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, Site $site, string $action, ?array $before, array $after): void
    {
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }
}
