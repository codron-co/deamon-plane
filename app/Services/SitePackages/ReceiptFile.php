<?php

namespace App\Services\SitePackages;

use finfo;

/**
 * A bank receipt as it arrived: base64, with a name and a type nobody has checked. The
 * type comes from the content, whatever the sender calls it; only PDF, JPEG and PNG pass.
 */
final class ReceiptFile
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Detected type => extension of the download. */
    public const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    private function __construct(
        public readonly string $name,
        public readonly string $mime,
        public readonly int $size,
        public readonly string $sha256,
        public readonly string $base64,
    ) {}

    /** @throws SitePackageRequestException */
    public static function fromBase64(mixed $filename, mixed $content): self
    {
        if (! is_string($content) || $content === '') {
            throw SitePackageRequestException::receipt('receipt_invalid', 'Dekont dosyası boş ya da okunamadı.');
        }
        if (strlen($content) > (int) ceil(self::MAX_BYTES / 3) * 4) {
            throw self::tooLarge();
        }

        $bytes = base64_decode($content, true);
        if ($bytes === false || $bytes === '') {
            throw SitePackageRequestException::receipt('receipt_invalid', 'Dekont dosyası boş ya da okunamadı.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw self::tooLarge();
        }

        $mime = self::detect($bytes)
            ?? throw SitePackageRequestException::receipt('receipt_type', 'Dekont yalnız PDF, JPG ya da PNG olabilir.');

        return new self(
            self::displayName($filename, self::EXTENSIONS[$mime]),
            $mime,
            strlen($bytes),
            hash('sha256', $bytes),
            base64_encode($bytes),
        );
    }

    private static function detect(string $bytes): ?string
    {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return match ($mime) {
            'application/pdf' => str_starts_with($bytes, '%PDF-') ? $mime : null,
            'image/jpeg', 'image/png' => (@getimagesizefromstring($bytes)['mime'] ?? null) === $mime ? $mime : null,
            default => null,
        };
    }

    /** Shown to the operator only; the download has a name of its own. */
    private static function displayName(mixed $filename, string $extension): string
    {
        $name = is_string($filename) ? basename(str_replace('\\', '/', mb_scrub($filename))) : '';
        // Control and direction characters could make the name read as another one.
        $name = trim((string) preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', '', $name));
        $stem = trim(mb_substr((string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $name), 0, 120));

        return ($stem === '' ? 'dekont' : $stem).'.'.$extension;
    }

    private static function tooLarge(): SitePackageRequestException
    {
        return SitePackageRequestException::receipt('receipt_too_large', 'Dekont en çok 5 MB olabilir.');
    }
}
