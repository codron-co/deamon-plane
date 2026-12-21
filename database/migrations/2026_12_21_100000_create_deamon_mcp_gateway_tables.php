<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deamon MCP gateway (docs/modules/deamon-mcp-gateway.md): one public MCP server for every
 * customer CMS. Plane is an OAuth authorization server for ChatGPT and an OAuth client of each
 * site. Every token and code is stored hashed (Plane-issued) or encrypted (site-issued).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Singleton: public base URL of the gateway and the OpenAI domain verification token.
        Schema::create('deamon_mcp_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('singleton')->default(1)->unique();
            $table->string('public_base_url', 255)->nullable();
            // {"<plugin key>": "<token>"}; `/.well-known/openai-apps-challenge` serves the `deamon` one.
            $table->json('openai_challenge_tokens')->nullable();
            // Exact https redirect URIs accepted at DCR besides the built-in ChatGPT / Claude / loopback ones.
            $table->json('extra_redirect_uris')->nullable();
            $table->timestamps();
        });

        // ChatGPT (or any MCP client) registered over DCR at Plane. Public clients only.
        Schema::create('deamon_mcp_clients', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('name', 120);
            $table->json('redirect_uris');
            $table->string('registered_ip', 45)->nullable();
            // IPv4 /24 or IPv6 /64 of the registering address: the per-network DCR cap.
            $table->string('registered_net', 64)->nullable();
            // chatgpt | claude | loopback | extra: the per-target DCR cap.
            $table->string('redirect_kind', 16);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['last_used_at', 'created_at']);
            $table->index(['registered_net', 'created_at']);
            $table->index(['redirect_kind', 'last_used_at']);
        });

        // Plane's own client registration at each site (site DCR), plus the verified MCP origin.
        Schema::create('deamon_mcp_site_clients', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->unique()->constrained('sites')->cascadeOnDelete();
            $table->string('base_url', 255);
            $table->string('resource', 255);
            $table->string('client_id', 128)->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('last_token_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        // One linked site per row: the site's tokens (encrypted) and Plane's access token (hashed).
        Schema::create('deamon_mcp_connections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_id')->constrained('sites')->cascadeOnDelete();
            $table->foreignId('deamon_mcp_client_id')->constrained('deamon_mcp_clients')->cascadeOnDelete();
            $table->string('status', 16)->default('active');
            // The site origin verified when the connection was made; a different origin later breaks it.
            $table->string('site_origin', 255);
            $table->text('site_access_token')->nullable();
            $table->text('site_refresh_token')->nullable();
            $table->timestamp('site_token_expires_at')->nullable();
            $table->string('site_scope', 120)->nullable();
            $table->string('access_token_hash', 64)->nullable()->unique();
            $table->timestamp('access_expires_at')->nullable();
            $table->string('scope', 120);
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('status_reason', 120)->nullable();
            $table->timestamps();
            $table->index(['site_id', 'status']);
        });

        // A ChatGPT authorization request while the customer picks and approves their site, then
        // the Plane authorization code it turns into (60 s, single use).
        Schema::create('deamon_mcp_authorizations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('deamon_mcp_client_id')->constrained('deamon_mcp_clients')->cascadeOnDelete();
            $table->string('redirect_uri', 512);
            $table->string('client_state', 1000)->nullable();
            $table->string('code_challenge', 128);
            $table->string('scope', 120);
            $table->string('resource', 255)->nullable();
            $table->string('session_hash', 64);
            $table->foreignUlid('site_id')->nullable()->constrained('sites')->cascadeOnDelete();
            $table->string('site_state_hash', 64)->nullable()->unique();
            $table->text('site_code_verifier')->nullable();
            $table->string('code_hash', 64)->nullable()->unique();
            $table->timestamp('code_expires_at')->nullable();
            $table->timestamp('code_used_at')->nullable();
            $table->foreignUlid('deamon_mcp_connection_id')->nullable()->constrained('deamon_mcp_connections')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index('expires_at');
        });

        Schema::create('deamon_mcp_refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignUlid('deamon_mcp_connection_id')->constrained('deamon_mcp_connections')->cascadeOnDelete();
            $table->foreignId('deamon_mcp_client_id')->constrained('deamon_mcp_clients')->cascadeOnDelete();
            $table->string('scope', 120);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('rotated_to_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deamon_mcp_refresh_tokens');
        Schema::dropIfExists('deamon_mcp_authorizations');
        Schema::dropIfExists('deamon_mcp_connections');
        Schema::dropIfExists('deamon_mcp_site_clients');
        Schema::dropIfExists('deamon_mcp_clients');
        Schema::dropIfExists('deamon_mcp_settings');
    }
};
