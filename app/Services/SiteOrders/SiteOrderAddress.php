<?php

namespace App\Services\SiteOrders;

use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\SiteOrder;
use Illuminate\Support\Str;

/** `<label>.<base domain>` of an order: unique among orders and sites, archived ones included. */
final class SiteOrderAddress
{
    public const LABEL = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** Room for the `-2` suffix within the column. */
    private const LENGTH = 34;

    private const RESERVED = [
        'www', 'mail', 'webmail', 'posta', 'smtp', 'imap', 'pop', 'mx', 'ftp', 'ns1', 'ns2', 'api', 'app', 'admin', 'panel',
        'plane', 'cdn', 'static', 'assets', 'dev', 'test', 'demo', 'staging', 'beta', 'alpha', 'status', 'destek', 'support',
        'help', 'yardim', 'blog', 'shop', 'magaza', 'hesap', 'account', 'login', 'giris', 'odeme', 'pay', 'billing', 'fatura',
        'autodiscover', 'autoconfig', 'mta-sts', 'sitehemen', 'codron', 'deamon', 'coolify',
    ];

    public static function clean(string $wanted): string
    {
        // Str::slug alone would drop the dotless ı on some ICU versions.
        $slug = Str::slug(strtr($wanted, ['ı' => 'i', 'İ' => 'i']));

        return trim(substr($slug, 0, self::LENGTH), '-');
    }

    /** The wanted label, or the first free `-2`, `-3`… of it. */
    public static function allocate(string $wanted, string $fallback, string $domain, ?SiteOrder $for = null): string
    {
        $base = self::clean($wanted);
        if (strlen($base) < 2) {
            $base = self::clean($fallback);
        }
        if (strlen($base) < 2) {
            $base = 'site';
        }

        for ($number = 1; $number <= 200; $number++) {
            $label = $number === 1 ? $base : $base.'-'.$number;
            if (self::isFree($label, $domain, $for)) {
                return $label;
            }
        }

        throw SiteOrderRefused::because('address_unavailable');
    }

    public static function isFree(string $label, string $domain, ?SiteOrder $for = null): bool
    {
        if (in_array($label, self::RESERVED, true)) {
            return false;
        }

        $host = $label.'.'.$domain;
        $hosts = [$host, 'www.'.$host];

        return ! SiteOrder::query()->where('host', $host)->when($for, fn ($query) => $query->whereKeyNot($for->getKey()))->exists()
            && ! Site::withMail()->withTrashed()->where(fn ($query) => $query->where('slug', $label)->orWhereIn('primary_domain', $hosts))->exists()
            && ! SiteDomain::query()->whereIn('domain', $hosts)->exists()
            && Site::mailCustomerHolding($host) === null;
    }

    /** Whether an order gave out this host (or its www twin). */
    public static function domainOf(string $host): ?string
    {
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        if (substr_count($host, '.') < 2) {
            return null;
        }

        return SiteOrder::query()->where('host', $host)->exists() ? substr($host, strpos($host, '.') + 1) : null;
    }
}
