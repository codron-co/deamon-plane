<?php

namespace App\Services\AutomationMarket;

use App\Models\AutomationMarketListing;
use stdClass;

/**
 * The publish body of a site, read from the raw request and checked. Only a body that
 * passed every check becomes a MarketSubmission.
 */
final class MarketSubmission
{
    public const MAX_BODY_BYTES = 65536;

    /** Names that would look like ours; only official publishers may use them. */
    private const RESERVED_PUBLISHERS = ['deamon', 'codron'];

    /**
     * @param  list<string>  $modules
     * @param  list<string>  $actions
     */
    private function __construct(
        public readonly string $name,
        public readonly string $summary,
        public readonly string $description,
        public readonly string $category,
        public readonly string $publisher,
        public readonly string $cmsVersion,
        public readonly array $modules,
        public readonly string $graph,
        public readonly string $trigger,
        public readonly array $actions,
    ) {}

    /**
     * @throws MarketException validation_failed or unsafe_content
     */
    public static function fromJson(string $body, bool $official, MarketGraphChecker $checker): self
    {
        // Objects first: the stored graph must keep {} apart from [].
        $raw = strlen($body) <= self::MAX_BODY_BYTES ? json_decode($body, false, 64) : null;
        if (! $raw instanceof stdClass) {
            throw MarketException::validation(['Gönderilen bilgiler okunamadı.']);
        }

        $errors = [];
        $name = self::line($raw->name ?? null, 3, 80, 'Ad', $errors);
        $summary = self::line($raw->summary ?? null, 10, 160, 'Kısa açıklama', $errors);
        $publisher = self::line($raw->publisher ?? null, 2, 60, 'Yayıncı adı', $errors);
        $description = self::text($raw->description ?? '', 0, 2000, 'Açıklama', $errors);

        $category = $raw->category ?? null;
        if (! is_string($category) || ! in_array($category, AutomationMarketListing::CATEGORIES, true)) {
            $errors[] = 'Kategori geçersiz.';
            $category = 'other';
        }
        $cmsVersion = $raw->cms_version ?? null;
        if (! is_string($cmsVersion) || preg_match('/\A\d{1,4}(?:\.\d{1,4}){1,3}(?:[-+][0-9A-Za-z.-]{1,16})?\z/', $cmsVersion) !== 1) {
            $errors[] = 'CMS sürümü geçersiz.';
            $cmsVersion = '';
        }
        $modules = $raw->modules ?? [];
        if (! is_array($modules) || count($modules) > 20
            || array_filter($modules, static fn (mixed $slug): bool => ! is_string($slug) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $slug) !== 1) !== []) {
            $errors[] = 'Modül listesi geçersiz.';
            $modules = [];
        }
        if ($publisher !== '' && ! $official && self::isReservedPublisher($publisher)) {
            $errors[] = 'Bu yayıncı adı kullanılamaz. Kendi işletme adınızı yazın.';
        }
        if (! ($raw->graph ?? null) instanceof stdClass) {
            $errors[] = 'Akış geçersiz.';
        }
        if ($errors !== []) {
            throw MarketException::validation($errors);
        }

        $graphJson = (string) json_encode($raw->graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $graph = json_decode($graphJson, true);
        $unsafe = [
            ...$checker->text('Ad', $name),
            ...$checker->text('Kısa açıklama', $summary),
            ...$checker->text('Açıklama', $description),
            ...$checker->text('Yayıncı adı', $publisher),
            ...$checker->check(is_array($graph) ? $graph : []),
        ];
        foreach ($modules as $module) {
            if ((new MarketTextScanner)->scanIdentifier($module) !== []) {
                $unsafe[] = 'Modül listesinde izin verilmeyen bir metin var.';
            }
        }
        if ($unsafe !== []) {
            throw MarketException::unsafe(array_values(array_unique($unsafe)));
        }

        $keys = MarketGraphChecker::keys((array) $graph);

        return new self(
            $name, $summary, $description, $category, $publisher, $cmsVersion,
            array_values(array_unique($modules)), $graphJson, $keys['trigger'], $keys['actions'],
        );
    }

    /** "Deamon", "CodRon" and look-alikes: other alphabets, digits for letters, one letter off. */
    public static function isReservedPublisher(string $publisher): bool
    {
        $words = array_map(MarketTextScanner::skeleton(...), preg_split('/[\s\-_.,&\/|]+/u', $publisher) ?: []);
        $words[] = MarketTextScanner::skeleton($publisher);
        foreach ($words as $word) {
            foreach ([$word, strtr($word, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b'])] as $form) {
                foreach (self::RESERVED_PUBLISHERS as $reserved) {
                    if (str_contains($form, $reserved) || (strlen($form) >= 5 && strlen($form) <= 7 && levenshtein($form, $reserved) <= 1)) {
                        return true;
                    }
                }
                if (str_contains($form, 'daemon')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Same content, same hash: a repeated send is not a new version. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            $this->name, $this->summary, $this->description, $this->category, $this->publisher, $this->modules, $this->graph,
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Columns shared by the listing and its version row.
     *
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        return [
            'name' => $this->name,
            'summary' => $this->summary,
            'description' => $this->description,
            'category' => $this->category,
            'publisher' => $this->publisher,
            'cms_version' => $this->cmsVersion,
            'modules' => $this->modules,
        ];
    }

    /**
     * @param  list<string>  $errors
     */
    private static function line(mixed $value, int $min, int $max, string $label, array &$errors): string
    {
        $value = self::text($value, $min, $max, $label, $errors);
        if (preg_match('/[\r\n\t]/', $value) === 1) {
            $errors[] = $label.' tek satır olmalı.';
        }

        return $value;
    }

    /**
     * @param  list<string>  $errors
     */
    private static function text(mixed $value, int $min, int $max, string $label, array &$errors): string
    {
        if (! is_string($value)) {
            $errors[] = $label.' geçersiz.';

            return '';
        }
        $value = trim(str_replace("\r\n", "\n", $value));
        $length = mb_strlen($value);
        if ($length < $min || $length > $max) {
            $errors[] = $min > 0 ? "{$label} {$min} ile {$max} karakter arasında olmalı." : "{$label} en çok {$max} karakter olabilir.";
        }

        return $value;
    }
}
