<?php

namespace App\Services\SitePackages;

use App\Models\BillingSetting;
use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use App\Models\SitePackageRequest;
use App\Models\SitePackageRequestReceipt;
use App\Models\User;
use App\Services\Mail\PackageRequestNotifier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Requests of customer sites for a package or add-ons: what may be asked, one waiting
 * request per site, its receipt, and every way it ends except approval
 * (SiteAgreementManager::applyRequest). Nothing here changes an agreement.
 */
class SitePackageRequests
{
    public const CURRENCY = 'TRY';

    /** Cancel and ask again is fine; a loop is not (each request may hold a 5 MB receipt). */
    private const PER_DAY = 20;

    /** Receipts a site may send in 24 hours, over all its requests; the same file again is free. */
    private const RECEIPTS_PER_DAY = 10;

    private const MAX_ADDONS = 50;

    private const ATTEMPTS = 3;

    public function __construct(private readonly PackageRequestNotifier $notifier) {}

    /**
     * @return Collection<int, SitePackage> what a customer may ask for
     */
    public function packages(): Collection
    {
        return SitePackage::query()->where('is_active', true)->where('is_internal', false)->orderBy('sort')->orderBy('name')->get();
    }

    /**
     * @return Collection<int, SiteAddon>
     */
    public function addons(): Collection
    {
        return SiteAddon::query()->where('is_active', true)->where('is_internal', false)->orderBy('sort')->orderBy('name')->get();
    }

    /**
     * Where to transfer the money: the EFT details of the billing settings, only while EFT
     * is on and has an IBAN.
     *
     * @return array{bank_name: string|null, account_holder: string|null, iban: string}|null
     */
    public function bank(): ?array
    {
        $bank = BillingSetting::current()->bank();

        return $bank === null ? null : [
            'bank_name' => $bank['bank_name'],
            'account_holder' => $bank['account_holder'],
            'iban' => $bank['iban'],
        ];
    }

    public function waiting(Site $site): ?SitePackageRequest
    {
        return SitePackageRequest::query()->where('site_id', $site->id)->waiting()->orderByDesc('id')->first();
    }

    /** The last one that was decided or cancelled. */
    public function last(Site $site): ?SitePackageRequest
    {
        return SitePackageRequest::query()->where('site_id', $site->id)->whereNotNull('decided_at')
            ->orderByDesc('decided_at')->orderByDesc('id')->first();
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws SitePackageRequestException
     */
    public function create(Site $site, array $input, ?string $ip): SitePackageRequest
    {
        $fields = $this->validated($input);

        try {
            $request = DB::transaction(function () use ($site, $fields, $ip): SitePackageRequest {
                Site::query()->whereKey($site->getKey())->lockForUpdate()->firstOrFail(['id']);
                $waiting = $this->waiting($site);
                if ($waiting !== null) {
                    throw SitePackageRequestException::alreadyOpen($waiting);
                }
                if (SitePackageRequest::query()->where('site_id', $site->id)->where('created_at', '>', now()->subDay())->count() >= self::PER_DAY) {
                    throw SitePackageRequestException::tooMany();
                }

                $request = SitePackageRequest::query()->create([
                    ...$this->snapshot($site, $fields),
                    'site_id' => $site->id,
                    'open_site_id' => $site->id,
                    'reference' => SitePackageRequest::newReference(),
                    'status' => SitePackageRequest::STATUS_OPEN,
                    'note' => $fields['note'],
                    'contact_name' => $fields['contact_name'],
                    'contact_phone' => $fields['contact_phone'],
                ]);
                $this->audit($request, 'created', null, $ip);

                return $request;
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            // Two requests at once and the lock did not decide it: the unique column did.
            $waiting = $this->waiting($site);
            throw $waiting === null ? $exception : SitePackageRequestException::alreadyOpen($waiting);
        }

        $this->notifier->created($site, $request);

        return $request;
    }

    /**
     * Store the receipt; a new one takes the place of the old one. The file that is already
     * there changes nothing.
     *
     * @throws SitePackageRequestException
     */
    public function attachReceipt(Site $site, string $id, mixed $filename, mixed $content, ?string $ip): SitePackageRequest
    {
        $this->own($site, $id);
        $file = ReceiptFile::fromBase64($filename, $content);

        [$request, $stored] = DB::transaction(function () use ($site, $id, $file, $ip): array {
            $request = $this->own($site, $id, lock: true);
            if (! $request->isWaiting()) {
                throw SitePackageRequestException::closed($request);
            }
            if ($request->receipt_sha256 === $file->sha256) {
                return [$request, false];
            }
            // A site has one waiting request and its row is locked, so the count cannot be raced.
            if ($site->auditLogs()->where('action', 'site.package_request.receipt')->where('created_at', '>', now()->subDay())->count() >= self::RECEIPTS_PER_DAY) {
                throw SitePackageRequestException::tooManyReceipts();
            }

            SitePackageRequestReceipt::query()->updateOrCreate(['site_package_request_id' => $request->id], ['content' => $file->base64]);
            $request->forceFill([
                'status' => SitePackageRequest::STATUS_RECEIPT_SENT,
                'receipt_name' => $file->name,
                'receipt_mime' => $file->mime,
                'receipt_size' => $file->size,
                'receipt_sha256' => $file->sha256,
                'receipt_at' => now(),
            ])->save();
            $this->audit($request, 'receipt', null, $ip, ['mime' => $file->mime, 'size' => $file->size]);

            return [$request, true];
        }, self::ATTEMPTS);

        if ($stored) {
            $this->notifier->receiptArrived($site, $request);
        }

        return $request;
    }

    /**
     * Take a waiting request back. Its receipt goes with it; the receipt of a decided
     * request stays, it may be an accounting document.
     *
     * @throws SitePackageRequestException
     */
    public function cancel(Site $site, string $id, ?string $ip): SitePackageRequest
    {
        return DB::transaction(function () use ($site, $id, $ip): SitePackageRequest {
            $request = $this->own($site, $id, lock: true);
            if ($request->status === SitePackageRequest::STATUS_CANCELLED) {
                // The CMS may repeat a call whose answer it did not get.
                return $request;
            }
            if (! $request->isWaiting()) {
                throw SitePackageRequestException::closed($request);
            }

            $hadReceipt = $request->hasReceipt();
            SitePackageRequestReceipt::query()->whereKey($request->id)->delete();
            $request->forceFill([
                'status' => SitePackageRequest::STATUS_CANCELLED,
                'open_site_id' => null,
                'decided_at' => now(),
                'receipt_name' => null,
                'receipt_mime' => null,
                'receipt_size' => null,
                'receipt_sha256' => null,
                'receipt_at' => null,
            ])->save();
            $this->audit($request, 'cancelled', null, $ip, $hadReceipt ? ['receipt_deleted' => true] : []);

            return $request;
        }, self::ATTEMPTS);
    }

    /** @throws SitePackageRequestRefused */
    public function decline(SitePackageRequest $request, string $reason, User $actor, ?string $ip): SitePackageRequest
    {
        return DB::transaction(function () use ($request, $reason, $actor, $ip): SitePackageRequest {
            $locked = SitePackageRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->isWaiting()) {
                throw SitePackageRequestRefused::because('closed');
            }

            $locked->forceFill([
                'status' => SitePackageRequest::STATUS_DECLINED,
                'open_site_id' => null,
                'decision_note' => $reason,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ])->save();
            $this->audit($locked, 'declined', $actor, $ip, ['reason' => $reason]);

            return $locked;
        }, self::ATTEMPTS);
    }

    /** The site's own request; another site's id is unknown to it. */
    private function own(Site $site, string $id, bool $lock = false): SitePackageRequest
    {
        return SitePackageRequest::query()->where('site_id', $site->id)->whereKey($id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first() ?? throw SitePackageRequestException::notFound();
    }

    /**
     * Catalog rows behind the asked slugs, frozen with their names and prices. Add-ons
     * alone join the agreement as it is, so its period counts, not the sent one.
     *
     * @param  array{package: string|null, addons: array<string, int>, period: string}  $fields
     * @return array<string, mixed>
     */
    private function snapshot(Site $site, array $fields): array
    {
        $package = null;
        $period = $fields['period'];
        $agreement = SiteAgreement::query()->with('addons.addon')->where('site_id', $site->id)->first();
        if ($fields['package'] !== null) {
            $package = $this->packages()->firstWhere('slug', $fields['package'])
                ?? throw SitePackageRequestException::unavailable('package', 'Seçilen paket şu anda sunulmuyor.');
        } else {
            if (! ($agreement?->isAssigned() ?? false)) {
                throw SitePackageRequestException::packageRequired();
            }
            $period = $agreement->period;
        }

        $offered = $this->addons()->keyBy('slug');
        $wanted = [];
        foreach ($fields['addons'] as $slug => $quantity) {
            $wanted[] = [
                'addon' => $offered->get($slug) ?? throw SitePackageRequestException::unavailable('addon', 'Seçilen eklentilerden biri şu anda sunulmuyor.'),
                'quantity' => $quantity,
            ];
        }

        $this->refuseTwoLevels($wanted, $agreement);

        $quote = SiteAgreementPricing::quote($package, $wanted, $period);

        return [
            'period' => $period,
            'site_package_id' => $package?->id,
            'package_slug' => $package?->slug,
            'package_name' => $package?->name,
            'package_price' => $quote['package_price'],
            'package_currency' => $package?->currency,
            'addons' => array_map(static fn (array $row): array => [
                'id' => $row['addon']->id,
                'slug' => $row['addon']->slug,
                'name' => $row['addon']->name,
                'quantity' => $row['quantity'],
                'unit_price' => $row['addon']->priceFor($period),
                'currency' => $row['addon']->currency,
                // One-time fee, apart from `total`; null = none, or the site has the add-on already.
                'setup' => $row['addon']->price_setup === null || $agreement?->addons->contains('site_addon_id', $row['addon']->id)
                    ? null
                    : ['price' => $row['addon']->price_setup, 'from' => $row['addon']->price_setup_from],
            ], $wanted),
            'total' => $quote['total'],
            'currency' => $quote['currency'] ?? self::CURRENCY,
        ];
    }

    /**
     * What could never be approved is not stored: two levels of one thing, two units of one,
     * or the level the site has. Asking for another level than that is fine, it is how a site
     * changes levels; the request page says that the old one has to go first.
     *
     * @param  list<array{addon: SiteAddon, quantity: int}>  $wanted
     */
    private function refuseTwoLevels(array $wanted, ?SiteAgreement $agreement): void
    {
        $names = [];
        foreach ($wanted as ['addon' => $addon, 'quantity' => $quantity]) {
            $group = $addon->exclusive_group;
            if ($group === null) {
                continue;
            }
            if ($agreement?->addons->contains('site_addon_id', $addon->id)) {
                throw SitePackageRequestException::validation($addon->name.' sitenizde zaten var.');
            }
            if ($quantity > 1) {
                throw SitePackageRequestException::validation($addon->name.' yalnız bir adet istenebilir.');
            }
            if (isset($names[$group])) {
                throw SitePackageRequestException::validation($names[$group].' ile '.$addon->name.' birlikte alınamaz. Birini seçin.');
            }
            $names[$group] = $addon->name;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{package: string|null, addons: array<string, int>, period: string, note: string|null, contact_name: string|null, contact_phone: string|null}
     */
    private function validated(array $input): array
    {
        $package = $input['package'] ?? null;
        if ($package !== null && (! is_string($package) || ! preg_match('/\A[a-z0-9_-]{1,64}\z/', $package))) {
            throw SitePackageRequestException::validation('Paket seçimi geçersiz.');
        }

        $rows = $input['addons'] ?? [];
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > self::MAX_ADDONS) {
            throw SitePackageRequestException::validation('Eklenti seçimi geçersiz.');
        }
        $addons = [];
        foreach ($rows as $row) {
            $slug = is_array($row) ? ($row['slug'] ?? null) : null;
            $quantity = is_array($row) ? ($row['quantity'] ?? null) : null;
            if (! is_string($slug) || ! preg_match('/\A[a-z0-9_-]{1,64}\z/', $slug) || isset($addons[$slug])) {
                throw SitePackageRequestException::validation('Eklenti seçimi geçersiz.');
            }
            if (! is_int($quantity) || $quantity < 1 || $quantity > SitePackageRequestPlan::MAX_QUANTITY) {
                throw SitePackageRequestException::validation('Eklenti adedi 1 ile '.SitePackageRequestPlan::MAX_QUANTITY.' arasında olmalı.');
            }
            $addons[$slug] = $quantity;
        }
        if ($package === null && $addons === []) {
            throw SitePackageRequestException::validation('Bir paket ya da en az bir eklenti seçin.');
        }

        $period = $input['period'] ?? null;
        if (! is_string($period) || ! in_array($period, SiteAgreement::PERIODS, true)) {
            throw SitePackageRequestException::validation('Dönem aylık ya da yıllık olmalı.');
        }

        return [
            'package' => $package,
            'addons' => $addons,
            'period' => $period,
            'note' => $this->text($input['note'] ?? null, 1000, 'Not'),
            'contact_name' => $this->text($input['contact_name'] ?? null, 120, 'Ad soyad'),
            'contact_phone' => $this->text($input['contact_phone'] ?? null, 40, 'Telefon'),
        ];
    }

    private function text(mixed $value, int $max, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw SitePackageRequestException::validation($label.' geçersiz.');
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw SitePackageRequestException::validation($label.' en çok '.$max.' karakter olabilir.');
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(SitePackageRequest $request, string $event, ?User $actor, ?string $ip, array $extra = []): void
    {
        $request->site?->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'site.package_request.'.$event,
            'before' => null,
            'after' => [
                'request' => $request->reference,
                'package' => $request->package_slug,
                'period' => $request->period,
                'addons' => array_map(static fn (array $row): array => ['slug' => $row['slug'], 'quantity' => $row['quantity']], $request->addons),
                ...$extra,
            ],
            'ip' => $ip,
        ]);
    }
}
