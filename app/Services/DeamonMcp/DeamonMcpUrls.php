<?php

namespace App\Services\DeamonMcp;

use App\Models\DeamonMcpSetting;

/**
 * Every URL the gateway advertises is built from the configured public base URL
 * (Deamon MCP page, `plane:deamon-mcp-url`), default Plane's own URL + `/deamon`. Routes are
 * fixed under `/deamon` and answer on any host that reaches the Plane app.
 */
final class DeamonMcpUrls
{
    /** MCP endpoint, relative to the base (https://mcp.codron.co/deamon/mcp). */
    public const MCP_PATH = '/mcp';

    public static function base(): string
    {
        return DeamonMcpSetting::baseUrl();
    }

    public static function issuer(): string
    {
        return self::base();
    }

    public static function resource(): string
    {
        return self::base().self::MCP_PATH;
    }

    /** RFC 9728 §3.1: well-known segment inserted between host and resource path. */
    public static function resourceMetadata(): string
    {
        return DeamonMcpSetting::origin().'/.well-known/oauth-protected-resource'.DeamonMcpSetting::basePath().self::MCP_PATH;
    }

    public static function authorize(): string
    {
        return self::base().'/oauth/authorize';
    }

    public static function token(): string
    {
        return self::base().'/oauth/token';
    }

    public static function register(): string
    {
        return self::base().'/oauth/register';
    }

    public static function revoke(): string
    {
        return self::base().'/oauth/revoke';
    }

    /** Plane's redirect URI at every site's OAuth server. */
    public static function siteCallback(): string
    {
        return self::base().'/oauth/site-callback';
    }

    public static function wwwAuthenticate(?string $error = null): string
    {
        $value = 'Bearer resource_metadata="'.self::resourceMetadata().'"';
        if ($error !== null) {
            $value .= ', error="'.$error.'"';
        }

        return $value;
    }
}
