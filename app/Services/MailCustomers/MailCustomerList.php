<?php

namespace App\Services\MailCustomers;

use App\Models\Site;
use App\Models\SiteComailDomain;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds and describes mail-only customers from what Plane has stored; never calls mailcow.
 */
final class MailCustomerList
{
    public const VIEW_DNS = 'dns';

    public const VIEW_FULL = 'full';

    public const VIEW_CLOSED = 'closed';

    public const VIEWS = [self::VIEW_DNS, self::VIEW_FULL, self::VIEW_CLOSED];

    /**
     * By name or domain. Mailbox addresses are not stored: one of them is looked up by its domain.
     *
     * @return Builder<Site>
     */
    public static function search(string $q): Builder
    {
        $q = mb_strtolower(trim($q));
        if (str_contains($q, '@')) {
            $q = substr((string) strrchr($q, '@'), 1);
        }
        $term = '%'.addcslashes($q, '%_\\').'%';

        return Site::mailOnly()
            ->when($q !== '', static fn (Builder $query): Builder => $query->where(static fn (Builder $inner): Builder => $inner
                ->where('name', 'like', $term)
                ->orWhere('primary_domain', 'like', $term)
                ->orWhereHas('comailDomains', static fn (Builder $domains): Builder => $domains->where('domain', 'like', $term))))
            ->orderBy('name')
            ->orderBy('id');
    }

    public static function inView(Site $site, string $view): bool
    {
        $closed = MailCustomerState::of($site) !== MailCustomerState::OPEN;

        return match ($view) {
            self::VIEW_DNS => ! $site->trashed() && self::dnsMissing($site) > 0,
            self::VIEW_FULL => ! $site->trashed() && (self::usedPercent($site) ?? 0) >= MailCustomerUsage::FULL_PERCENT,
            self::VIEW_CLOSED => $closed,
            default => ! $site->trashed(),
        };
    }

    /**
     * Records of the last DNS check that are missing or different, over all domains; null when
     * no domain was ever checked.
     */
    public static function dnsMissing(Site $site): ?int
    {
        $checked = $site->comailDomains->filter(static fn (SiteComailDomain $row): bool => $row->dns_checked_at !== null);

        return $checked->isEmpty() ? null : $checked->sum(static function (SiteComailDomain $row): int {
            $summary = $row->dnsSummary();

            return $summary['total'] - $summary['ok'];
        });
    }

    /**
     * Used share of the package storage, in percent; null when never measured.
     */
    public static function usedPercent(Site $site): ?int
    {
        $limit = (int) ($site->mailPackage?->storage_mb ?? 0) * 1048576;

        return $site->comail_usage_at === null || $limit < 1 ? null : (int) round(100 * (int) $site->comail_used_bytes / $limit);
    }

    /**
     * Bytes as gigabytes in the reader's notation, without a unit: 2,1.
     */
    public static function gigabytes(int $bytes): string
    {
        $value = $bytes / 1073741824;
        $text = number_format($value, $value < 0.1 && $bytes > 0 ? 2 : 1, app()->getLocale() === 'tr' ? ',' : '.', '');

        return (string) preg_replace('/[.,]0+\z/', '', $text);
    }

    /**
     * One customer for the JSON answers (MCP).
     *
     * @return array<string, mixed>
     */
    public static function row(Site $site): array
    {
        $site->loadMissing(['comailDomains', 'mailPackage']);
        $package = $site->mailPackage;

        return [
            'id' => (string) $site->id,
            'slug' => (string) $site->slug,
            'name' => (string) $site->name,
            'domain' => (string) $site->primary_domain,
            'state' => MailCustomerState::of($site),
            'package' => $package === null ? null : ['id' => (string) $package->id, 'slug' => (string) $package->slug, 'name' => (string) $package->name]
                + $package->only(['mailbox_limit', 'storage_mb', 'alias_limit', 'domain_limit']),
            // Null until measured, never a made-up zero.
            'usage' => $site->comail_usage_at === null ? null : [
                'mailboxes' => (int) $site->comail_mailbox_count,
                'storage_used_bytes' => (int) $site->comail_used_bytes,
                'storage_allocated_mb' => (int) $site->comail_allocated_mb,
                'measured_at' => $site->comail_usage_at->toIso8601String(),
            ],
            'domains' => $site->comailDomains->sortByDesc('is_primary')->values()->map(static fn (SiteComailDomain $row): array => [
                'domain' => (string) $row->domain,
                'is_primary' => (bool) $row->is_primary,
                'mail_active' => $row->isMailcowActive(),
                'mx_active' => $row->mxActive(),
                'dns' => $row->dns_checked_at === null ? null : $row->dnsSummary(),
                'last_error' => $row->last_error,
            ])->all(),
            // Not from the request: an agent tool runs the route on an internal one (localhost).
            'url' => rtrim((string) config('app.url'), '/').route('ops.mail-customers.show', $site, false),
        ];
    }
}
