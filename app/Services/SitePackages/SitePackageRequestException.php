<?php

namespace App\Services\SitePackages;

use App\Models\SitePackageRequest;
use RuntimeException;

/** An answer of the package request API that is not a success; the message is Turkish and safe to show. */
final class SitePackageRequestException extends RuntimeException
{
    private function __construct(
        public readonly string $error,
        string $message,
        public readonly int $status = 422,
        public readonly ?SitePackageRequest $request = null,
    ) {
        parent::__construct($message);
    }

    public static function validation(string $message): self
    {
        return new self('validation_failed', $message);
    }

    public static function unavailable(string $what, string $message): self
    {
        return new self($what.'_unavailable', $message);
    }

    public static function packageRequired(): self
    {
        return new self('package_required', 'Bu sitenin henüz paketi yok. Eklenti istemek için önce bir paket seçin.');
    }

    public static function receipt(string $error, string $message): self
    {
        return new self($error, $message);
    }

    public static function notFound(): self
    {
        return new self('not_found', 'Talep bulunamadı.', 404);
    }

    public static function alreadyOpen(SitePackageRequest $request): self
    {
        return new self('open_request_exists', 'Bekleyen bir talebiniz var. Yenisi için önce onu iptal edin ya da sonuçlanmasını bekleyin.', 409, $request);
    }

    public static function closed(SitePackageRequest $request): self
    {
        return new self('request_closed', 'Bu talep sonuçlandı; artık değiştirilemez.', 409, $request);
    }

    public static function tooMany(): self
    {
        return new self('rate_limited', 'Bugün çok fazla talep gönderildi. Yarın yeniden deneyin.', 429);
    }

    public static function tooManyReceipts(): self
    {
        return new self('rate_limited', 'Bugün çok fazla dekont yüklendi. Yarın yeniden deneyin.', 429);
    }
}
