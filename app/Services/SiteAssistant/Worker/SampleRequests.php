<?php

namespace App\Services\SiteAssistant\Worker;

/** The 20 sample requests used to compare models and instructions (resources/site-assistant/samples.json). */
final class SampleRequests
{
    /** @return array<int, array{no: int, text: string, images: int, expect: list<string>, check: string}> by number */
    public static function all(): array
    {
        /** @var list<array{no: int, text: string, images: int, expect: list<string>, check: string}> $rows */
        $rows = json_decode((string) file_get_contents(resource_path('site-assistant/samples.json')), true, flags: JSON_THROW_ON_ERROR);

        return array_column($rows, null, 'no');
    }

    /** Number of the sample a request was copied from; spaces and letter case do not matter. */
    public static function match(?string $text): ?int
    {
        foreach ($text === null ? [] : self::all() as $no => $sample) {
            if (self::plain($sample['text']) === self::plain($text)) {
                return $no;
            }
        }

        return null;
    }

    private static function plain(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
