<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\AutomationMarketListing;
use App\Models\AutomationMarketReport;
use App\Models\Site;
use App\Services\AutomationMarket\AutomationMarket;
use App\Services\AutomationMarket\MarketException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * Automation market for customer sites (`/internal/site/v1/automation-market/*`),
 * docs/modules/automation-market.md. Same signature as CoMail. No answer carries the
 * publishing site's domain, e-mail or id: only the publisher name it chose.
 */
class SiteAutomationMarketController extends Controller
{
    public function __construct(private readonly AutomationMarket $market) {}

    public function index(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): JsonResponse {
            $page = $this->market->published($this->filters($request));

            return $this->ok([
                'items' => array_map(fn (AutomationMarketListing $listing): array => $this->listing($listing, $site), $page->items()),
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ]);
        });
    }

    public function show(Request $request, string $listing): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($listing): JsonResponse {
            $row = $this->market->visible($site, $listing);
            $mine = $row->site_id === $site->id;

            return $this->ok([
                ...($mine ? $this->own($row, $site) : $this->listing($row, $site)),
                'graph' => $row->currentVersion()?->graphObject() ?? new stdClass,
            ]);
        });
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->run($request, fn (Site $site): JsonResponse => $this->ok([
            'items' => $this->market->ownedBy($site)->map(fn (AutomationMarketListing $listing): array => $this->own($listing, $site))->values()->all(),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request): JsonResponse {
            $result = $this->market->publish($site, $request->getContent());
            $listing = $result['listing'];
            if ($result['created']) {
                $this->audit($request, $site, 'automation_market.published', $listing);
            }

            return $this->ok($this->own($listing, $site), $result['created'] ? 201 : 200);
        });
    }

    public function update(Request $request, string $listing): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request, $listing): JsonResponse {
            $result = $this->market->update($site, $listing, $request->getContent());
            if ($result['changed']) {
                $this->audit($request, $site, 'automation_market.updated', $result['listing']);
            }

            return $this->ok($this->own($result['listing'], $site));
        });
    }

    public function withdraw(Request $request, string $listing): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request, $listing): JsonResponse {
            $result = $this->market->withdraw($site, $listing);
            if ($result['changed']) {
                $this->audit($request, $site, 'automation_market.withdrawn', $result['listing']);
            }

            return $this->ok($this->own($result['listing'], $site));
        });
    }

    public function installed(Request $request, string $listing): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request, $listing): JsonResponse {
            $version = $this->body($request)['version'] ?? null;
            if (! is_int($version)) {
                throw MarketException::validation(['Sürüm geçersiz.']);
            }

            return $this->ok(['installs' => $this->market->installed($site, $listing, $version)->installs]);
        });
    }

    public function report(Request $request, string $listing): JsonResponse
    {
        return $this->run($request, function (Site $site) use ($request, $listing): JsonResponse {
            $body = $this->body($request);
            $reason = $body['reason'] ?? null;
            $note = $body['note'] ?? '';
            if (! is_string($reason) || ! in_array($reason, AutomationMarketReport::REASONS, true)) {
                throw MarketException::validation(['Bildirim nedeni geçersiz.']);
            }
            if (! is_string($note) || mb_strlen(trim($note)) > 500) {
                throw MarketException::validation(['Not en çok 500 karakter olabilir.']);
            }

            $this->market->report($site, $listing, $reason, trim($note));

            return $this->ok(['reported' => true]);
        });
    }

    /**
     * @param  Closure(Site): JsonResponse  $handler
     */
    private function run(Request $request, Closure $handler): JsonResponse
    {
        $site = $request->attributes->get('mailSite');
        if (! $site instanceof Site) {
            abort(401);
        }

        try {
            return $handler($site);
        } catch (MarketException $exception) {
            return self::error($exception->error, $exception->getMessage(), $exception->status, $exception->errors);
        }
    }

    /**
     * @return array{q: string, category: string, badge: string, sort: string, page: int, per_page: int}
     */
    private function filters(Request $request): array
    {
        $text = static function (string $key) use ($request): string {
            $value = $request->query->all()[$key] ?? '';
            if (! is_string($value)) {
                throw MarketException::validation(['Liste süzgeci geçersiz.']);
            }

            return trim($value);
        };
        $choice = static function (string $key, array $allowed) use ($text): string {
            $value = $text($key);
            if ($value !== '' && ! in_array($value, $allowed, true)) {
                throw MarketException::validation(['Liste süzgeci geçersiz.']);
            }

            return $value;
        };
        $number = static function (string $key, int $default, int $max) use ($text): int {
            $value = $text($key);

            return $value === '' ? $default : min($max, max(1, (int) filter_var($value, FILTER_VALIDATE_INT)));
        };

        return [
            'q' => mb_substr($text('q'), 0, 100),
            'category' => $choice('category', AutomationMarketListing::CATEGORIES),
            'badge' => $choice('badge', AutomationMarketListing::BADGES),
            'sort' => $choice('sort', ['popular', 'new']) ?: 'popular',
            'page' => $number('page', 1, 10000),
            'per_page' => $number('per_page', 24, AutomationMarket::MAX_PER_PAGE),
        ];
    }

    /**
     * @return array<mixed>
     */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true, 8);

        return is_array($body) ? $body : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function listing(AutomationMarketListing $listing, Site $site): array
    {
        return [
            'id' => $listing->id,
            'name' => $listing->name,
            'summary' => $listing->summary,
            'description' => $listing->description,
            'category' => $listing->category,
            'badge' => $listing->badge(),
            'publisher' => $listing->publisher,
            'mine' => $listing->site_id === $site->id,
            'version' => $listing->version,
            'verified_version' => $listing->verified_version,
            'installs' => $listing->installs,
            'trigger' => $listing->trigger_key,
            'actions' => $listing->actions,
            'modules' => $listing->modules,
            'published_at' => $listing->published_at->toIso8601String(),
            'updated_at' => $listing->version_published_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function own(AutomationMarketListing $listing, Site $site): array
    {
        return [
            ...$this->listing($listing, $site),
            'status' => $listing->status(),
            'hidden_reason' => $listing->status() === 'hidden' ? $listing->hidden_reason : null,
        ];
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  list<string>  $errors
     */
    public static function error(string $error, string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => $error,
            'message' => $message,
            'errors' => $errors !== [] ? $errors : [$message],
        ], $status, [], JSON_UNESCAPED_UNICODE);
    }

    private function audit(Request $request, Site $site, string $action, AutomationMarketListing $listing): void
    {
        AuditLog::query()->create([
            'actor_user_id' => null,
            'action' => $action,
            'subject_type' => Site::class,
            'subject_id' => $site->id,
            'before' => null,
            'after' => ['listing_id' => $listing->id, 'name' => $listing->name, 'version' => $listing->version],
            'ip' => $request->ip(),
        ]);
    }
}
