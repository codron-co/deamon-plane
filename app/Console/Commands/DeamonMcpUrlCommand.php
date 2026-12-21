<?php

namespace App\Console\Commands;

use App\Models\DeamonMcpSetting;
use App\Services\DeamonMcp\DeamonMcpUrls;
use Illuminate\Console\Command;

/**
 * Public base URL of the Deamon MCP gateway (issuer, resource, OAuth endpoints, site callback).
 * Stored in Plane's DB; empty = Plane's own URL + /deamon.
 */
class DeamonMcpUrlCommand extends Command
{
    protected $signature = 'plane:deamon-mcp-url
        {url? : e.g. https://mcp.codron.co/deamon (a bare origin gets /deamon)}
        {--clear : Back to Plane\'s own URL + /deamon}';

    protected $description = 'Show or set the public base URL of the Deamon MCP gateway';

    public function handle(): int
    {
        $url = trim((string) $this->argument('url'));

        if ($this->option('clear')) {
            DeamonMcpSetting::put(['public_base_url' => null]);
        } elseif ($url !== '') {
            $normalized = DeamonMcpSetting::normalizeBaseUrl($url);
            if ($normalized === null) {
                $this->error('Give an https URL whose path is empty or /deamon.');

                return self::INVALID;
            }
            DeamonMcpSetting::put(['public_base_url' => $normalized]);
        }

        $this->line('Issuer:   '.DeamonMcpUrls::issuer());
        $this->line('MCP:      '.DeamonMcpUrls::resource());
        $this->line('Metadata: '.DeamonMcpUrls::resourceMetadata());
        $this->line('Callback: '.DeamonMcpUrls::siteCallback());

        return self::SUCCESS;
    }
}
