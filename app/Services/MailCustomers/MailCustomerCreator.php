<?php

namespace App\Services\MailCustomers;

use App\Enums\Channel;
use App\Enums\SiteStatus;
use App\Models\MailPackage;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Models\SiteDomain;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Comail\ComailException;
use App\Services\Comail\MailcowException;
use Illuminate\Support\Facades\DB;

/**
 * Creates a customer who only buys corporate mail: the Plane row, its CoMail domain and
 * nothing else (no Coolify app, agent secret, DNS write or `site_domains` row).
 *
 * A domain mailcow does not know is added with the package limits; one that is already
 * there is adopted as it is (ComailDomainProvisioner::ensure()).
 */
final class MailCustomerCreator
{
    private const SLUG_MAX = 64;

    public function __construct(private readonly ComailDomainProvisioner $provisioner) {}

    /**
     * All or nothing in Plane: a mailcow failure leaves no customer behind. The caller audits.
     *
     * @throws ComailException|MailcowException
     */
    public function create(string $name, string $domain, MailPackage $package): Site
    {
        $name = trim($name);
        $domain = strtolower(rtrim(trim($domain), '.'));
        if ($name === '') {
            throw ComailException::validation('Müşteri adı gerekli.');
        }
        self::assertFree($domain);

        return DB::transaction(function () use ($name, $domain, $package): Site {
            $site = Site::query()->create([
                'kind' => Site::KIND_MAIL,
                'name' => mb_substr($name, 0, 255),
                'slug' => self::freeSlug($domain),
                'primary_domain' => $domain,
                'channel' => Channel::Main,
                'status' => SiteStatus::Active,
                'mail_package_id' => $package->id,
            ]);

            // Same rule as for CMS sites: no www, preview, demo or test hosts.
            if (ComailDomainProvisioner::primaryHost($site) !== $domain) {
                throw ComailException::validation('Bu alan adı E-posta için kullanılamaz.');
            }

            $this->provisioner->ensure($site, $domain, primary: true, adopt: true);

            return $site;
        });
    }

    /**
     * Refuses a domain that any site or customer holds, archived ones included.
     *
     * @throws ComailException `domain_taken`
     */
    public static function assertFree(string $domain): void
    {
        $hosts = [$domain, 'www.'.$domain];
        $held = Site::withMail()->withTrashed()
            ->where(static fn ($query) => $query->whereIn('primary_domain', $hosts)->orWhereIn('temporary_domain', $hosts))
            ->exists()
            || SiteDomain::query()->whereIn('domain', $hosts)->exists()
            || SiteComailDomain::query()->where('domain', $domain)->exists();

        if ($held) {
            throw new ComailException('domain_taken', 'Bu alan adı Plane’de başka bir siteye ya da müşteriye ait.');
        }
    }

    /**
     * example.com → example-com, so the short name stays free for a later Deamon site.
     */
    private static function freeSlug(string $domain): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', $domain), '-');
        $slug = rtrim(substr($base, 0, self::SLUG_MAX), '-');
        for ($i = 2; Site::withMail()->withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = rtrim(substr($base, 0, self::SLUG_MAX - strlen('-'.$i)), '-').'-'.$i;
        }

        return $slug;
    }
}
