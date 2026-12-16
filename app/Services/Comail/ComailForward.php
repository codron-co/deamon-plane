<?php

namespace App\Services\Comail;

/**
 * A mailbox forward ("kutu → başka adres") as a mailcow sieve postfilter
 * (`script_desc` = comail-forward).
 *
 * It cannot be a mailcow alias: every mailbox already owns the alias row
 * `address = goto`, so a second one is refused, and with the mailbox itself
 * among the targets mailcow skips the row and still answers "Task completed".
 * A postfilter, not a prefilter: mailcow keeps one active filter per type and
 * the auto-reply is the prefilter.
 *
 * Mail flagged as spam is not forwarded; it stays in the mailbox's Junk folder.
 */
final class ComailForward
{
    public const DESCRIPTION = 'comail-forward';

    public const FILTER_TYPE = 'postfilter';

    /** Forward ids are `f<filter id>`, so they never collide with alias ids. */
    private const ID_PREFIX = 'f';

    private const META_PREFIX = '# comail-meta: ';

    /**
     * @param  list<string>  $goto  targets; the mailbox's own address among them means "keep a copy"
     */
    public static function script(string $mailbox, array $goto): string
    {
        $keepCopy = in_array($mailbox, $goto, true);
        $targets = self::targets($mailbox, $goto);
        $meta = base64_encode((string) json_encode(
            ['targets' => $targets, 'keep_copy' => $keepCopy],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));

        $lines = [self::META_PREFIX.$meta];
        if ($keepCopy) {
            $lines[] = 'require ["copy"];';
        }
        $lines[] = 'if not header :contains "X-Spam-Flag" "YES" {';
        foreach ($targets as $target) {
            $lines[] = '  redirect '.($keepCopy ? ':copy ' : '').'"'.ComailAutoreply::quote($target).'";';
        }
        $lines[] = '}';

        return implode("\n", $lines)."\n";
    }

    /**
     * The forward as an alias-shaped row, or null when the filter is not one of ours.
     *
     * @param  array<string, mixed>  $filter
     * @return array{id: string, address: string, goto: string, domain: string, active: int, filter_id: int}|null
     */
    public static function row(array $filter): ?array
    {
        if ((string) ($filter['script_desc'] ?? '') !== self::DESCRIPTION) {
            return null;
        }

        $mailbox = strtolower(trim((string) ($filter['username'] ?? '')));
        $meta = self::meta((string) ($filter['script_data'] ?? ''));
        if ($mailbox === '' || $meta === null) {
            return null;
        }

        return [
            'id' => self::ID_PREFIX.(int) $filter['id'],
            'address' => $mailbox,
            'goto' => implode(',', $meta['keep_copy'] ? [$mailbox, ...$meta['targets']] : $meta['targets']),
            'domain' => ComailDirectory::domainOf($mailbox),
            'active' => (int) ($filter['active'] ?? 0) === 1 ? 1 : 0,
            'filter_id' => (int) $filter['id'],
        ];
    }

    /**
     * @param  list<string>  $goto
     * @return list<string>
     */
    public static function targets(string $mailbox, array $goto): array
    {
        return array_values(array_filter($goto, static fn (string $target): bool => $target !== $mailbox));
    }

    /**
     * @return array{targets: list<string>, keep_copy: bool}|null
     */
    private static function meta(string $script): ?array
    {
        $first = strtok($script, "\n");
        if (! is_string($first) || ! str_starts_with($first, self::META_PREFIX)) {
            return null;
        }

        $decoded = base64_decode(trim(substr($first, strlen(self::META_PREFIX))), true);
        $meta = is_string($decoded) ? json_decode($decoded, true) : null;
        if (! is_array($meta) || ! is_array($meta['targets'] ?? null)) {
            return null;
        }

        $targets = ComailDirectory::gotoList($meta['targets']);

        return $targets === [] ? null : ['targets' => $targets, 'keep_copy' => ($meta['keep_copy'] ?? false) === true];
    }
}
