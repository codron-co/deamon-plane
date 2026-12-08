<?php

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\McpException;
use App\Mcp\McpModels;
use App\Mcp\McpTool;
use App\Models\AuditLog;
use App\Models\CloudflareSetting;
use App\Models\McpToken;
use App\Services\Cloudflare\CloudflareApiException;
use App\Services\Cloudflare\CloudflareClient;
use App\Services\Cloudflare\CloudflareZoneService;

/**
 * Delete DNS records in the demo and test zones only (sitedemo.tr, testdomain.tr),
 * e.g. the mail records a demo site no longer needs. Two calls: the first returns
 * a preview and a token; the second deletes exactly that list with confirmed:true.
 * Records a site depends on (apex, wildcard, web A/AAAA, www, NS, the zone's own
 * DMARC, verification TXT) are never selected; mta-sts.<host> A records only
 * serve the mail policy file and may go.
 */
class DeleteDemoDnsRecordsTool implements McpTool
{
    private const MAX_RECORDS = 200;

    public function name(): string
    {
        return 'delete_demo_dns_records';
    }

    public function description(): string
    {
        return 'Delete DNS records in the demo/test zones only ('.implode(', ', self::zones()).'), e.g. leftover mail records of a demo site. '
            .'First call without `confirmed`: returns the records that would go (name, type, content, count), the protected ones with the reason, and a `preview_token`. '
            .'Show that list to the user; delete only after they approve, by calling again with the same selection, `confirmed: true` and the `preview_token`. '
            .'Never deleted: NS/SOA, the zone apex, the zone DMARC record, wildcard, web A/AAAA (mta-sts.<host> mail-policy hosts excepted), www and verification TXT records. Every deletion is audited.';
    }

    public function ability(): string
    {
        return McpToken::ABILITY_WRITE;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'zone' => ['type' => 'string', 'enum' => self::zones()],
                'record_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => self::MAX_RECORDS, 'description' => 'Exact records (ids from list_dns_records).'],
                'name_contains' => ['type' => 'string', 'description' => 'Records whose name contains this, e.g. "kuafor" or "_domainkey".'],
                'types' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['MX', 'TXT', 'CNAME', 'SRV', 'CAA', 'A', 'AAAA']], 'description' => 'Only these record types.'],
                'confirmed' => ['type' => 'boolean', 'description' => 'true only after the user approved the preview.'],
                'preview_token' => ['type' => 'string', 'description' => 'From the preview call; proves the list did not change.'],
            ],
            'required' => ['zone'],
            'additionalProperties' => false,
        ];
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $zoneName = strtolower(trim((string) ($arguments['zone'] ?? '')));
        if (! in_array($zoneName, self::zones(), true)) {
            throw new McpException('Only the demo/test zones may be cleaned here: '.implode(', ', self::zones()).'.', 'forbidden');
        }

        $ids = array_values(array_unique(array_filter(array_map('strval', (array) ($arguments['record_ids'] ?? [])))));
        $nameContains = strtolower(trim((string) ($arguments['name_contains'] ?? '')));
        $types = array_values(array_map('strtoupper', array_filter((array) ($arguments['types'] ?? []), 'is_string')));
        if ($ids === [] && $nameContains === '' && $types === []) {
            throw new McpException('Pass record_ids, name_contains or types: this tool never selects a whole zone.', 'validation_error');
        }

        [$account, $zoneId] = $this->locate($zoneName);

        try {
            $records = CloudflareClient::fromSettings($account)->listAllDnsRecords($zoneId);
        } catch (CloudflareApiException $exception) {
            throw new McpException('Cloudflare: '.$exception->getMessage(), 'upstream_error');
        }

        if ($ids !== []) {
            $missing = array_diff($ids, array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $records));
            if ($missing !== []) {
                throw new McpException('Not in '.$zoneName.': '.implode(', ', $missing).'. Read list_dns_records again.', 'not_found');
            }
        }

        $deletable = [];
        $protected = [];
        foreach ($records as $row) {
            $id = (string) ($row['id'] ?? '');
            $name = strtolower((string) ($row['name'] ?? ''));
            $type = strtoupper((string) ($row['type'] ?? ''));

            $selected = $ids !== []
                ? in_array($id, $ids, true)
                : (($nameContains === '' || str_contains($name, $nameContains)) && ($types === [] || in_array($type, $types, true)));
            if (! $selected) {
                continue;
            }

            $summary = ['id' => $id, 'type' => $type, 'name' => $name, 'content' => (string) ($row['content'] ?? '')];
            $reason = self::protectedReason($zoneName, $name, $type, $summary['content']);
            if ($reason !== null) {
                $protected[] = $summary + ['reason' => $reason];
            } else {
                $deletable[] = $summary;
            }
        }

        if (count($deletable) > self::MAX_RECORDS) {
            throw new McpException('More than '.self::MAX_RECORDS.' records match; narrow the selection.', 'validation_error');
        }

        usort($deletable, static fn (array $a, array $b): int => [$a['name'], $a['type'], $a['id']] <=> [$b['name'], $b['type'], $b['id']]);
        $token = substr(hash('sha256', $zoneName.'|'.implode(',', array_column($deletable, 'id'))), 0, 16);

        if (($arguments['confirmed'] ?? false) !== true) {
            return [
                'zone' => $zoneName,
                'preview' => true,
                'count' => count($deletable),
                'would_delete' => $deletable,
                'protected' => $protected,
                'preview_token' => $token,
                'next' => $deletable === []
                    ? 'Nothing to delete.'
                    : 'Show this list to the user. After their approval call again with the same selection, confirmed: true and preview_token: '.$token.'.',
            ];
        }

        if (($arguments['preview_token'] ?? null) !== $token) {
            throw new McpException('The records changed since the preview (or no preview_token). Preview again and get a fresh approval.', 'preview_mismatch');
        }

        $zones = app(CloudflareZoneService::class);
        $deleted = [];
        $failed = [];
        foreach ($deletable as $record) {
            try {
                $zones->deleteDns($account, $zoneId, $record['id']);
            } catch (CloudflareApiException $exception) {
                $failed[] = $record + ['error' => $exception->getMessage()];

                continue;
            }

            $deleted[] = $record;
            AuditLog::query()->create([
                'actor_user_id' => $context->user->id,
                'action' => 'cloudflare.dns_deleted',
                'subject_type' => $account->getMorphClass(),
                'subject_id' => (string) $account->id,
                'before' => $record,
                'after' => ['zone' => $zoneName, 'via' => 'mcp', 'token' => $context->token->name],
                'ip' => $context->ip,
            ]);
        }

        return [
            'zone' => $zoneName,
            'ok' => $failed === [],
            'deleted_count' => count($deleted),
            'deleted' => $deleted,
            'failed' => $failed,
            'protected' => $protected,
        ];
    }

    /**
     * @return list<string>
     */
    public static function zones(): array
    {
        return array_values(array_map('strtolower', (array) config('ops.mcp.demo_dns_zones', ['sitedemo.tr', 'testdomain.tr'])));
    }

    /**
     * Why a record must stay, or null when it may go.
     */
    public static function protectedReason(string $zone, string $name, string $type, string $content): ?string
    {
        return match (true) {
            in_array($type, ['NS', 'SOA'], true) => 'nameserver record',
            $name === $zone => 'zone apex',
            $name === '_dmarc.'.$zone => 'zone DMARC policy',
            str_starts_with($name, '*.') => 'wildcard',
            // mta-sts.<host> only serves the mail policy file, it is not a web host.
            in_array($type, ['A', 'AAAA'], true) && ! str_starts_with($name, 'mta-sts.') => 'web address record',
            str_starts_with($name, 'www.') => 'www host',
            $type === 'TXT' && preg_match('/verification|verify|challenge/i', $name.' '.$content) === 1 => 'verification TXT',
            default => null,
        };
    }

    /**
     * @return array{0: CloudflareSetting, 1: string}
     */
    private function locate(string $zoneName): array
    {
        $default = McpModels::cloudflareAccount('');
        $accounts = CloudflareSetting::query()->where('is_enabled', true)->get()
            ->sortByDesc(fn (CloudflareSetting $account): bool => $account->id === $default->id);

        foreach ($accounts as $account) {
            try {
                $match = CloudflareClient::fromSettings($account)->listZones($account->account_id, $zoneName)[0] ?? null;
            } catch (CloudflareApiException) {
                continue;
            }

            if (is_array($match) && filled($match['id'] ?? null)) {
                return [$account, strtolower((string) $match['id'])];
            }
        }

        throw new McpException("Zone {$zoneName} is not on any Cloudflare account Plane knows.", 'not_found');
    }
}
