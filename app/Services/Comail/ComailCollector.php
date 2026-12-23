<?php

namespace App\Services\Comail;

/**
 * CoMail "Toplayıcı" (docs/modules/comail.md): per domain an incoming catch-all
 * (`@domain` alias) and per mailbox an outgoing copy (mailcow BCC map, type
 * `sender`). Both deliver only into the site's own mailboxes: the mailboxes the
 * directory reaches (the site's domains plus, in a share group, the group's).
 * The catch-all is a domain policy, so only the site that owns the domain sets
 * it. An older catch-all to an outside address is kept and can still be
 * switched on and off; its target only changes to an own mailbox.
 *
 * Outgoing copies are opt-in per mailbox (the customer turns them on in the
 * CMS); nothing here creates one on its own and MCP has no tool for them.
 */
class ComailCollector
{
    public const COPY_TYPE = 'sender';

    public function __construct(
        private readonly ComailLimits $limits,
        private readonly ComailPackageLock $lock,
    ) {}

    /**
     * GET /collector body: reachable domains with their catch-all, the outgoing
     * copies of the site's mailboxes, and the mailboxes a target may be.
     *
     * @return array{domains: list<array<string, mixed>>, copies: list<array<string, mixed>>, mailboxes: list<string>}
     */
    public function state(ComailDirectory $directory): array
    {
        $own = $directory->ownDomains();
        $mailboxes = $this->mailboxAddresses($directory);

        $domains = [];
        foreach ($directory->domains() as $domain) {
            $domains[] = [
                'domain' => $domain,
                'owned' => in_array($domain, $own, true),
                'catch_all' => $this->catchAllRow($this->catchAlias($directory, $domain), $mailboxes),
            ];
        }

        return [
            'domains' => $domains,
            'copies' => array_map(fn (array $row): array => $this->copyRow($row), $this->copies($directory)),
            'mailboxes' => $mailboxes,
        ];
    }

    // ── Incoming: catch-all ─────────────────────────────────────────────

    /**
     * The `@domain` alias on a reachable domain, else null.
     *
     * @return array<string, mixed>|null
     */
    public function catchAlias(ComailDirectory $directory, string $domain): ?array
    {
        $address = '@'.strtolower(trim($domain));
        foreach ($directory->aliases() as $row) {
            if (strtolower(trim((string) ($row['address'] ?? ''))) === $address) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $alias
     * @param  list<string>  $mailboxes  the site's own mailbox addresses
     * @return array{id: string|null, target: string|null, active: bool, external: bool}
     */
    public function catchAllRow(?array $alias, array $mailboxes): array
    {
        if ($alias === null) {
            return ['id' => null, 'target' => null, 'active' => false, 'external' => false];
        }

        $goto = ComailDirectory::gotoList($alias['goto'] ?? '');

        return [
            'id' => (string) (int) ($alias['id'] ?? 0),
            'target' => $goto === [] ? null : implode(',', $goto),
            'active' => self::active($alias),
            'external' => array_diff($goto, $mailboxes) !== [],
        ];
    }

    /**
     * Creates, retargets, switches on or off the catch-all of one of the site's
     * own domains. `enabled: false` without a catch-all changes nothing.
     * `action` is created, updated or unchanged.
     *
     * @return array{catch_all: array{id: string|null, target: string|null, active: bool, external: bool}, action: string, before: array<string, mixed>|null}
     */
    public function setCatchAll(ComailDirectory $directory, string $domain, ?string $target, bool $enabled): array
    {
        $domain = strtolower(trim($domain));
        if (! in_array($domain, $directory->ownDomains(), true)) {
            throw ComailException::domainNotOwned();
        }

        $target = $target === null || trim($target) === '' ? null : strtolower(trim($target));
        $existing = $this->catchAlias($directory, $domain);

        if ($existing === null) {
            if (! $enabled) {
                return ['catch_all' => $this->catchAllRow(null, []), 'action' => 'unchanged', 'before' => null];
            }
            if ($target === null) {
                throw ComailException::validation('Tümünü yakala için hedef posta kutusu seçin.');
            }
            $this->assertOwnTargets($directory, [$target]);

            $this->lock->run((string) $directory->forDomain($domain)->site->id, function () use ($directory, $domain, $target): void {
                $directory->forget();
                try {
                    $this->limits->assertCanAddAlias($directory->forDomain($domain));
                } catch (ComailException $exception) {
                    throw $exception->error === 'limit_aliases'
                        ? new ComailException('limit_alias', $exception->getMessage(), $exception->status)
                        : $exception;
                }

                $directory->client->addAlias('@'.$domain, $target);
            });
            $directory->forget();

            return [
                'catch_all' => $this->catchAllRow(
                    $this->catchAlias($directory, $domain) ?? ['id' => 0, 'goto' => $target, 'active' => 1],
                    $this->mailboxAddresses($directory),
                ),
                'action' => 'created',
                'before' => null,
            ];
        }

        $before = $this->catchAllRow($existing, $this->mailboxAddresses($directory));
        $attributes = [];
        if ($target !== null && ComailDirectory::gotoList($existing['goto'] ?? '') !== [$target]) {
            $this->assertOwnTargets($directory, [$target]);
            $attributes['goto'] = $target;
        }
        if (self::active($existing) !== $enabled) {
            $attributes['active'] = $enabled ? 1 : 0;
        }

        if ($attributes === []) {
            return ['catch_all' => $before, 'action' => 'unchanged', 'before' => $before];
        }

        $directory->client->editAlias((int) $existing['id'], $attributes);
        $directory->forget();

        return [
            'catch_all' => $this->catchAllRow(
                $this->catchAlias($directory, $domain) ?? ($attributes + $existing),
                $this->mailboxAddresses($directory),
            ),
            'action' => 'updated',
            'before' => $before,
        ];
    }

    /**
     * Every target must be one of the site's own mailboxes.
     *
     * @param  list<string>  $targets
     */
    public function assertOwnTargets(ComailDirectory $directory, array $targets): void
    {
        foreach ($targets as $target) {
            if ($directory->mailbox((string) $target) === null) {
                throw self::targetNotOwned();
            }
        }
    }

    // ── Outgoing: copies (BCC map, type sender) ─────────────────────────

    /**
     * Sender BCC maps whose local_dest is one of the site's own mailboxes.
     *
     * @return list<array<string, mixed>>
     */
    public function copies(ComailDirectory $directory): array
    {
        $mailboxes = $this->mailboxAddresses($directory);
        if ($mailboxes === []) {
            return [];
        }

        return array_values(array_filter(
            $directory->client->bccMaps(),
            static fn (array $row): bool => (string) ($row['type'] ?? '') === self::COPY_TYPE
                && in_array(strtolower(trim((string) ($row['local_dest'] ?? ''))), $mailboxes, true),
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function copy(ComailDirectory $directory, string $id): ?array
    {
        if (! ctype_digit($id)) {
            return null;
        }

        foreach ($this->copies($directory) as $row) {
            if ((int) ($row['id'] ?? 0) === (int) $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: string, mailbox: string, target: string, active: bool}
     */
    public function copyRow(array $row): array
    {
        return [
            'id' => (string) (int) ($row['id'] ?? 0),
            'mailbox' => strtolower(trim((string) ($row['local_dest'] ?? ''))),
            'target' => strtolower(trim((string) ($row['bcc_dest'] ?? ''))),
            'active' => self::active($row),
        ];
    }

    /**
     * @return array{id: string, mailbox: string, target: string, active: bool}
     */
    public function addCopy(ComailDirectory $directory, string $mailbox, string $target): array
    {
        $mailbox = strtolower(trim($mailbox));
        $target = strtolower(trim($target));
        if ($directory->mailbox($mailbox) === null) {
            throw new ComailException('mailbox_not_owned', 'Kopyası alınacak posta kutusu bu sitenin kutusu değil.');
        }
        $this->assertOwnTargets($directory, [$target]);
        if ($mailbox === $target) {
            throw ComailException::validation('Kopya aynı posta kutusuna gönderilemez.');
        }

        foreach ($directory->client->bccMaps() as $row) {
            if ((string) ($row['type'] ?? '') === self::COPY_TYPE
                && strtolower(trim((string) ($row['local_dest'] ?? ''))) === $mailbox) {
                throw new ComailException('copy_exists', 'Bu posta kutusunun zaten bir giden kopyası var.', 409);
            }
        }

        $directory->client->addBcc($mailbox, $target, self::COPY_TYPE, 1);

        foreach ($this->copies($directory) as $row) {
            if (strtolower(trim((string) ($row['local_dest'] ?? ''))) === $mailbox) {
                return $this->copyRow($row);
            }
        }

        return $this->copyRow(['id' => 0, 'local_dest' => $mailbox, 'bcc_dest' => $target, 'active' => 1]);
    }

    /**
     * @param  array<string, mixed>  $copy  a row from copy()
     * @return array{copy: array{id: string, mailbox: string, target: string, active: bool}, changed: list<string>}
     */
    public function updateCopy(ComailDirectory $directory, array $copy, ?bool $active, ?string $target): array
    {
        $current = $this->copyRow($copy);
        $attributes = [];
        $changed = [];

        if ($target !== null) {
            $target = strtolower(trim($target));
            if ($target !== $current['target']) {
                $this->assertOwnTargets($directory, [$target]);
                if ($target === $current['mailbox']) {
                    throw ComailException::validation('Kopya aynı posta kutusuna gönderilemez.');
                }
                $attributes['bcc_dest'] = $target;
                $changed[] = 'target';
            }
        }
        if ($active !== null && $active !== $current['active']) {
            $attributes['active'] = $active ? 1 : 0;
            $changed[] = 'active';
        }

        if ($attributes === []) {
            return ['copy' => $current, 'changed' => []];
        }

        $directory->client->editBcc((int) $current['id'], $attributes);

        $fresh = $this->copy($directory, $current['id']);

        return [
            'copy' => $fresh !== null ? $this->copyRow($fresh) : $this->copyRow(array_merge($copy, $attributes)),
            'changed' => $changed,
        ];
    }

    /**
     * @param  array<string, mixed>  $copy  a row from copy()
     */
    public function deleteCopy(ComailDirectory $directory, array $copy): void
    {
        $directory->client->deleteBcc([(int) ($copy['id'] ?? 0)]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * The site's own mailbox addresses (shared view: the share group's too), sorted.
     *
     * @return list<string>
     */
    public function mailboxAddresses(ComailDirectory $directory): array
    {
        $out = [];
        foreach ($directory->mailboxes() as $row) {
            $address = strtolower(trim((string) ($row['username'] ?? '')));
            if ($address !== '' && ! in_array($address, $out, true)) {
                $out[] = $address;
            }
        }
        sort($out);

        return $out;
    }

    public static function targetNotOwned(): ComailException
    {
        return new ComailException('target_not_owned', 'Hedef, bu sitenin posta kutularından biri olmalı.');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function active(array $row): bool
    {
        return (int) ($row['active_int'] ?? $row['active'] ?? 0) === 1;
    }
}
