<?php

namespace App\Services\AutomationMarket;

use App\Models\AuditLog;
use App\Models\AutomationMarketListing;
use App\Models\AutomationMarketReport;
use App\Models\AutomationMarketSite;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What an operator does with market listings and publishers; every change is audited.
 * Verify and unhide name the version the operator read: when the publisher sent a newer
 * one in the meantime they change nothing and return false. So does verifying a listing
 * that is hidden or withdrawn.
 */
final class MarketReview
{
    public function verify(AutomationMarketListing $listing, int $seenVersion, User $actor, ?string $ip): bool
    {
        return $this->change($listing, $actor, $ip, 'automation_market.verified', function (AutomationMarketListing $row) use ($seenVersion, $actor): bool {
            if ($row->version !== $seenVersion || $row->status() !== 'published') {
                return false;
            }
            $row->forceFill(['verified_version' => $seenVersion, 'verified_at' => now(), 'verified_by' => $actor->id]);

            return true;
        });
    }

    public function unverify(AutomationMarketListing $listing, User $actor, ?string $ip): bool
    {
        return $this->change($listing, $actor, $ip, 'automation_market.unverified', function (AutomationMarketListing $row): bool {
            $row->forceFill(['verified_version' => null, 'verified_at' => null, 'verified_by' => null]);

            return true;
        });
    }

    public function hide(AutomationMarketListing $listing, string $reason, User $actor, ?string $ip): bool
    {
        return $this->change($listing, $actor, $ip, 'automation_market.hidden', function (AutomationMarketListing $row) use ($reason, $actor): bool {
            $row->forceFill(['hidden_at' => $row->hidden_at ?? now(), 'hidden_reason' => $reason, 'hidden_by' => $actor->id]);

            return true;
        });
    }

    public function unhide(AutomationMarketListing $listing, int $seenVersion, User $actor, ?string $ip): bool
    {
        return $this->change($listing, $actor, $ip, 'automation_market.unhidden', function (AutomationMarketListing $row) use ($seenVersion): bool {
            if ($row->version !== $seenVersion) {
                return false;
            }
            $row->forceFill(['hidden_at' => null, 'hidden_reason' => null, 'hidden_by' => null]);

            return true;
        });
    }

    public function closeReport(AutomationMarketReport $report, User $actor, ?string $ip): void
    {
        DB::transaction(function () use ($report, $actor, $ip): void {
            $closed = AutomationMarketReport::query()->whereKey($report->id)->whereNull('closed_at')
                ->update(['closed_at' => now(), 'closed_by' => $actor->id, 'open_key' => null]);
            if ($closed === 1) {
                $this->audit('automation_market.report_closed', AutomationMarketListing::class, $report->listing_id, null, ['report_id' => $report->id, 'reason' => $report->reason], $actor, $ip);
            }
        });
    }

    /**
     * Official publisher on or off. The badge follows the flag, so turning it off takes the
     * Deamon badge from every listing of the site at once. Their old checks are dropped with
     * it (nobody read those versions as a customer's), and a listing that carries our name or
     * claims our approval is hidden until the publisher changes it and an operator shows it again.
     *
     * @return int listings hidden because of their publisher name or texts
     */
    public function setOfficial(Site $site, bool $official, User $actor, ?string $ip): int
    {
        return DB::transaction(function () use ($site, $official, $actor, $ip): int {
            $state = AutomationMarketSite::lockFor((string) $site->id);
            if ($state->is_official === $official) {
                return 0;
            }
            $state->forceFill(['is_official' => $official])->save();

            $hidden = 0;
            if (! $official) {
                $listings = AutomationMarketListing::query()->where('site_id', $site->id)->lockForUpdate()->get();
                foreach ($listings as $listing) {
                    $listing->forceFill(['verified_version' => null, 'verified_at' => null, 'verified_by' => null]);
                    $reason = match (true) {
                        MarketClaims::isForbiddenPublisher($listing->publisher) => 'Yayıncı adı artık kullanılamaz. Yeni bir yayıncı adıyla güncelleyin.',
                        MarketClaims::problem($listing->name) !== null, MarketClaims::problem($listing->summary) !== null,
                        MarketClaims::claimsOurApproval($listing->description) => 'Ad ya da açıklama resmî yayıncıya özel ifadeler içeriyor. Metni değiştirip güncelleyin.',
                        default => null,
                    };
                    if ($listing->hidden_at === null && $reason !== null) {
                        $listing->forceFill(['hidden_at' => now(), 'hidden_by' => $actor->id, 'hidden_reason' => $reason]);
                        $hidden++;
                    }
                    $listing->save();
                }
            }
            $this->audit('automation_market.official_changed', Site::class, $site->id, ['official' => ! $official], ['official' => $official, 'listings_hidden' => $hidden], $actor, $ip);

            return $hidden;
        });
    }

    /**
     * @return int listings hidden together with the block
     */
    public function block(Site $site, string $reason, bool $hideListings, User $actor, ?string $ip): int
    {
        return DB::transaction(function () use ($site, $reason, $hideListings, $actor, $ip): int {
            $state = AutomationMarketSite::lockFor((string) $site->id);
            $state->forceFill(['publish_blocked_at' => $state->publish_blocked_at ?? now(), 'publish_block_reason' => $reason])->save();
            $hidden = $hideListings
                ? AutomationMarketListing::query()->where('site_id', $site->id)->whereNull('hidden_at')
                    ->update(['hidden_at' => now(), 'hidden_by' => $actor->id, 'hidden_reason' => $reason])
                : 0;
            $this->audit('automation_market.publisher_blocked', Site::class, $site->id, null, ['reason' => $reason, 'listings_hidden' => $hidden], $actor, $ip);

            return $hidden;
        });
    }

    public function unblock(Site $site, User $actor, ?string $ip): void
    {
        DB::transaction(function () use ($site, $actor, $ip): void {
            $state = AutomationMarketSite::lockFor((string) $site->id);
            if (! $state->isBlocked()) {
                return;
            }
            $before = ['reason' => $state->publish_block_reason];
            $state->forceFill(['publish_blocked_at' => null, 'publish_block_reason' => null])->save();
            $this->audit('automation_market.publisher_unblocked', Site::class, $site->id, $before, null, $actor, $ip);
        });
    }

    /**
     * @param  callable(AutomationMarketListing): bool  $apply
     */
    private function change(AutomationMarketListing $listing, User $actor, ?string $ip, string $action, callable $apply): bool
    {
        return DB::transaction(function () use ($listing, $actor, $ip, $action, $apply): bool {
            $row = AutomationMarketListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($row);
            if (! $apply($row)) {
                return false;
            }
            $after = $this->snapshot($row);
            if ($after !== $before) {
                $row->save();
                $this->audit($action, AutomationMarketListing::class, $row->id, $before, $after, $actor, $ip);
            }

            return true;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(AutomationMarketListing $listing): array
    {
        return [
            'name' => $listing->name,
            'version' => $listing->version,
            'verified_version' => $listing->verified_version,
            'status' => $listing->status(),
            'hidden_reason' => $listing->hidden_reason,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(string $action, string $type, string $id, ?array $before, ?array $after, User $actor, ?string $ip): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => $type,
            'subject_id' => $id,
            'before' => $before,
            'after' => $after,
            'ip' => $ip,
        ]);
    }
}
