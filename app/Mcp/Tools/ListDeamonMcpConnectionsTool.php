<?php

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\McpException;
use App\Mcp\McpModels;
use App\Models\DeamonMcpConnection;

class ListDeamonMcpConnectionsTool extends ReadTool
{
    public function name(): string
    {
        return 'list_deamon_mcp_connections';
    }

    public function description(): string
    {
        return 'Customer connections of the public Deamon MCP gateway (ChatGPT → site): site, app, created, last used, status. Optional `site` filter. No tokens.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'site' => self::SITE_PROPERTY,
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        if (! $context->user->can('ops.write')) {
            throw new McpException('Your Plane role cannot see gateway connections.', 'forbidden');
        }

        $query = DeamonMcpConnection::query()->with(['site:id,slug,primary_domain', 'client:id,name,redirect_uris'])->latest();
        if (filled($arguments['site'] ?? null)) {
            $query->where('site_id', McpModels::site($arguments['site'])->id);
        }

        return [
            'connections' => $query->limit(self::limit($arguments))->get()->map(fn (DeamonMcpConnection $c): array => [
                'id' => $c->id,
                'site' => $c->site?->slug,
                'domain' => $c->site?->primary_domain,
                'app' => $c->client?->name,
                'app_host' => parse_url((string) ($c->client?->redirect_uris[0] ?? ''), PHP_URL_HOST),
                'status' => $c->status,
                'status_reason' => $c->status_reason,
                'created_at' => $c->created_at?->toIso8601String(),
                'last_used_at' => $c->last_used_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
