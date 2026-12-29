<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Deamon release channels (git branches)
    |--------------------------------------------------------------------------
    |
    | Allowlist only. UI cannot pick another branch except Super Admin override
    | (later tasks + audit).
    |
    */

    'channels' => ['main', 'beta', 'alpha'],

    'locales' => ['en', 'tr'],

    /*
    | Shared pool (docs/modules/app-instances.md): php-fpm children and PHP memory limit
    | of one site, written into its tenant record.
    */
    'pool' => [
        'limits' => [
            'web_children' => (int) env('DEAMON_POOL_WEB_CHILDREN', 4),
            'ops_children' => (int) env('DEAMON_POOL_OPS_CHILDREN', 2),
            'memory_mb' => (int) env('DEAMON_POOL_MEMORY_MB', 256),
        ],
    ],

    'channel_switch' => [
        'main_minimum_version' => env('DEAMON_MAIN_MINIMUM_VERSION'),
        'downgrade_requires_confirm' => [
            'main' => ['beta', 'alpha'],
        ],
        'upgrade_requires_version_gate' => [
            'alpha' => ['main'],
            'beta' => ['main'],
        ],
    ],

    'deamon' => [
        'repository' => env('DEAMON_GIT_REPOSITORY', 'https://github.com/codron-co/deamon.git'),
        'compose_file' => env('DEAMON_COMPOSE_FILE', '/docker-compose.coolify.yml'),

        /*
        | Kill switch for "extra domain → primary (301)" (docs/modules/domain-redirects.md).
        | `off`: Site::primaryRedirectHosts() is empty, so the next label write (any domain
        | change, bulk_sites apply_domain_redirects) drops every redirect router.
        */
        'domain_redirects' => env('DEAMON_DOMAIN_REDIRECTS', 'on'),

        /*
        | Build once, run many (CMS 1.2.85, docs/modules/ops-sites.md). These Coolify
        | apps build `deamon-cms:<sha>` once per commit of their branch; a site never
        | builds. Every Plane deploy of a site pins it to a commit its channel's builder
        | finished (auto-deploy off, include_source_commit_in_build on) or is refused.
        | `main` uses the beta builder unless a `main` key is added. An empty uuid turns
        | this off for the channel (the site builds its branch, as before).
        */
        'image_builders' => [
            'alpha' => env('DEAMON_IMAGE_BUILDER_ALPHA', 'uaqsfytiydzar9avwditfvj5'),
            'beta' => env('DEAMON_IMAGE_BUILDER_BETA', '0kcnqeunu6eov0elu3zx385n'),
        ],
        // The host cron retags a finished build every minute; a younger build is not used yet.
        'image_tag_grace_seconds' => (int) env('DEAMON_IMAGE_TAG_GRACE_SECONDS', 90),
        // A bulk sweep reads the builder's deployments once inside this window.
        'image_builds_cache_seconds' => (int) env('DEAMON_IMAGE_BUILDS_CACHE_SECONDS', 20),
        // Docker Image apps (deamon-test) run `<registry>/deamon-cms:<commit>`; a tag
        // already in this registry counts as built. Empty url = builder check only.
        'image_registry' => [
            'url' => env('DEAMON_IMAGE_REGISTRY_URL', 'http://127.0.0.1:5000'),
            'repository' => env('DEAMON_IMAGE_REGISTRY_REPOSITORY', 'deamon-cms'),
            'timeout' => (int) env('DEAMON_IMAGE_REGISTRY_TIMEOUT', 3),
        ],

        /*
        | How a new site's Coolify app is created (SiteProvisioner). `dockerimage`: a Coolify
        | "Docker Image" app running `docker_image.name:<built commit>` with rolling
        | (zero-downtime) deploys, set up like tools/ops/deamon-image/to-dockerimage.sh does.
        | `dockercompose`: the git + compose app of before. A channel without an image
        | builder always gets a compose app (there is no image to run).
        */
        'provision_pack' => env('DEAMON_PROVISION_PACK', 'dockerimage'),

        'docker_image' => [
            'name' => env('DEAMON_DOCKER_IMAGE_NAME', '127.0.0.1:5000/deamon-cms'),
            'port' => 8080,
            // The destination's network; the shared MySQL / Redis are on it too.
            'ingress_network' => env('DEAMON_DOCKER_IMAGE_NETWORK', 'deamon-db'),
            // The CMS compose app's limits (cpus 1.5, mem_limit 768m); the migrated apps kept them.
            'limits_cpus' => env('DEAMON_DOCKER_IMAGE_CPUS', '1.5'),
            'limits_memory' => env('DEAMON_DOCKER_IMAGE_MEMORY', '768m'),
            'run_options' => '--pids-limit 256',
            'health_check' => [
                'path' => '/up',
                'interval' => 5,
                'timeout' => 5,
                // 5 + 180 × (5 + 5) ≈ 900 sn: a first boot with many pending migrations must not be rolled back.
                'retries' => 180,
                'start_period' => 5,
            ],
            // Persistent volumes: name => mount path in the container.
            'storages' => [
                'deamon-storage' => '/var/www/html/storage/app/public',
                'deamon-private' => '/var/www/html/storage/app/private',
                'deamon-themes' => '/var/www/html/themes',
            ],
            // The fourth volume (ThemeDataVolume). An image without the entrypoint's chown
            // leaves it root-owned and theme installs fail half way, so a new site gets it at
            // provision only with this on: turn it on once every channel's newest built image
            // reports `theme_data` in health. Until then `ops:theme-data-volume attach` adds it.
            'theme_data_volume' => [
                'provision' => filter_var(env('DEAMON_THEME_DATA_VOLUME', false), FILTER_VALIDATE_BOOLEAN),
                'mount_path' => '/var/www/html/storage/app/theme-data',
            ],
            // What the CMS compose file sets as constants. A Docker Image app has no
            // compose file, so these are Coolify env rows (APP_URL / DEAMON_SITE_HOST
            // follow the bound domains, see CoolifyApplicationService::setDomains).
            'env' => [
                'APP_NAME' => 'Deamon',
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_TIMEZONE' => 'Europe/Istanbul',
                'LOG_CHANNEL' => 'stderr',
                'DB_CONNECTION' => 'mysql',
                'REDIS_CLIENT' => 'phpredis',
                'QUEUE_CONNECTION' => 'redis',
                'CACHE_STORE' => 'redis',
                'SESSION_DRIVER' => 'redis',
                'SESSION_SECURE_COOKIE' => 'true',
                'TRUSTED_PROXIES' => '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16',
                'FILESYSTEM_DISK' => 'public',
                'MAIL_MAILER' => 'log',
                'WAIT_FOR_DB' => 'true',
                'WAIT_FOR_REDIS' => 'true',
                'RUN_DEPLOY_TASKS' => 'true',
                'CREATIVE_RENDER_URL' => '',
                'HOST' => '0.0.0.0',
                'NGINX_PORT' => '8080',
            ],
        ],
    ],

    'themes' => [
        // Legacy defaults for the Settings-paste backfill only — not a live catalog lock.
        'org' => env('GITHUB_ORG', 'deamon-themes'),
        'repo_prefix' => env('GITHUB_THEME_REPO_PREFIX', 'deamon-theme-'),
        'auto_update_default' => false,
        // test_only: a theme's content is imported once per site; re-sync only on
        // test sites until the CMS importer stops duplicating rows. on: no hold.
        'content_resync' => env('OPS_THEME_CONTENT_RESYNC', 'test_only'),
        'fanout_concurrency' => (int) env('GITHUB_THEME_FANOUT_CONCURRENCY', 3),
        'manifest_paths' => ['theme.json', 'theme/theme.json'],
        // After install / update / sync Plane GETs "/" + theme.json `smoke_paths`; a 5xx
        // (not 503 maintenance) rolls the change back (ThemeSmokeCheck).
        'smoke' => [
            'enabled' => filter_var(env('OPS_THEME_SMOKE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'timeout' => (int) env('OPS_THEME_SMOKE_TIMEOUT', 15),
        ],
    ],

    'github' => [
        'api_base' => env('GITHUB_API_BASE', 'https://api.github.com'),
        'web_base' => env('GITHUB_WEB_BASE', 'https://github.com'),
        'app_name' => env('GITHUB_APP_NAME', 'Deamon Plane Themes'),
        'timeout' => (int) env('GITHUB_HTTP_TIMEOUT', 20),
        'token' => env('GITHUB_TOKEN'),
        'app_id' => env('GITHUB_APP_ID'),
        'installation_id' => env('GITHUB_APP_INSTALLATION_ID'),
        'private_key' => env('GITHUB_APP_PRIVATE_KEY'),
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
    ],

    'access' => [
        'ip_allowlist' => env('OPS_IP_ALLOWLIST'),
    ],

    /*
    | MCP endpoint (/mcp, docs/modules/mcp.md). Bearer tokens from `ops:mcp-token`;
    | OPS_IP_ALLOWLIST does not apply (agents run from cloud IPs), use
    | OPS_MCP_IP_ALLOWLIST to pin tokens to fixed addresses.
    */
    'mcp' => [
        'enabled' => (bool) env('OPS_MCP_ENABLED', true),
        'ip_allowlist' => env('OPS_MCP_IP_ALLOWLIST'),
        'rate_limit_per_minute' => 240,
        // delete_demo_dns_records works only in these zones (demo and test sites).
        'demo_dns_zones' => ['sitedemo.tr', 'testdomain.tr'],
    ],

    /*
    | CI-gated rollout (docs/modules/ci-gated-rollout.md). A GitHub `workflow_run`
    | named `workflow_name` that completes green for a `push` promotes that commit:
    | CMS channel → fleet rollout of `ci`-gated sites (canary first), theme with
    | `ci_gate` → catalog sha + fan-out. No env keys: change here and deploy Plane.
    */
    'ci' => [
        'workflow_name' => 'CI',
        // Canary sites must build and pass health inside this window, or the rollout halts.
        'canary_timeout_minutes' => 30,
        // Consecutive failed health checks of a finished canary before the rollout halts.
        'canary_health_attempts' => 3,
        // Seconds between two AdvanceFleetRolloutJob ticks while a stage waits.
        'poll_seconds' => 30,
        // Sites asked to deploy per fan-out tick; the next tick continues the list.
        'fanout_batch' => 20,
        // Watchdog: an open rollout nobody advanced for this long is kicked again.
        'stall_minutes' => 5,
    ],

    /*
    | Fleet-wide app-health fix counts walk every site, so the Sites header menu
    | reads them from a short-lived cache and shows how old the number is. Applying
    | a fix clears the entry. Set to 0 to scan on every page render.
    */
    'app_health' => [
        'counts_ttl' => (int) env('OPS_APP_HEALTH_COUNTS_TTL', 60),
    ],

    /*
    | Fleet dashboard. `failed_deploy_window_hours` keeps the failed-deploy KPI a
    | statement about now instead of a total that only grows; `attention_limit` caps
    | how many rows an attention card renders before it summarises the rest.
    */
    'fleet' => [
        'failed_deploy_window_hours' => (int) env('OPS_FLEET_FAILED_DEPLOY_WINDOW_HOURS', 24),
        'attention_limit' => (int) env('OPS_FLEET_ATTENTION_LIMIT', 8),
    ],

    /*
    | Jobs widget poll pacing. The widget reads the fast tier while rows move and
    | steps down to `slow_ms` then `max_ms` after `slow_after` polls that changed
    | nothing; a hidden tab polls not at all. Long waits must cost less, because a
    | poll is a Coolify read (docs/superpowers/specs/2026-09-11-coolify-throttle-cure-design.md).
    */
    'jobs' => [
        'poll' => [
            'fast_ms' => (int) env('OPS_JOBS_POLL_FAST_MS', 1500),
            'slow_ms' => (int) env('OPS_JOBS_POLL_SLOW_MS', 5000),
            'max_ms' => (int) env('OPS_JOBS_POLL_MAX_MS', 10000),
            'slow_after' => (int) env('OPS_JOBS_POLL_SLOW_AFTER', 8),
        ],
    ],

    /*
    | Activity CSV is the same filtered UNION as the page, capped so a download
    | cannot walk the whole audit table. Raise only if an operator needs more
    | than a morning's worth of rows.
    */
    'activity' => [
        'export_limit' => (int) env('OPS_ACTIVITY_EXPORT_LIMIT', 1000),
    ],

    'agent' => [
        'skew_seconds' => (int) env('CONTROL_PLANE_AGENT_SKEW_SECONDS', 60),
        'timeout_seconds' => (int) env('CONTROL_PLANE_AGENT_TIMEOUT', 10),
        // Turning a module on may install it with its dependencies (migrations) on the CMS.
        'module_toggle_timeout_seconds' => (int) env('CONTROL_PLANE_AGENT_MODULE_TIMEOUT', 45),
        'poll_minutes' => (int) env('CONTROL_PLANE_AGENT_POLL_MINUTES', 10),
        'stale_after_minutes' => (int) env('CONTROL_PLANE_AGENT_STALE_MINUTES', 30),
        // Down alert only after this many unhealthy answers in a row (one poll
        // can fail on a deploy or a network blip). Not an env setting.
        'alert_after_failures' => 2,
        // Health reports core_theme.in_sync=false (CMS 1.2.30+): restart the app so the
        // entrypoint refreshes themes/default from the image; once per window per site.
        'core_theme_auto_restart' => filter_var(env('OPS_CORE_THEME_AUTO_RESTART', true), FILTER_VALIDATE_BOOLEAN),
        'core_theme_restart_window_hours' => (int) env('OPS_CORE_THEME_RESTART_HOURS', 6),
        // CMS routes are Laravel-throttled; a rollout hitting one CMS repeatedly gets 429.
        'retry' => [
            'max_attempts' => (int) env('CONTROL_PLANE_AGENT_RETRY_ATTEMPTS', 2),
            'base_delay_ms' => (int) env('CONTROL_PLANE_AGENT_RETRY_BASE_MS', 400),
            'max_delay_ms' => (int) env('CONTROL_PLANE_AGENT_RETRY_MAX_MS', 5000),
        ],
        'health_path' => '/internal/control/v1/health',
        'theme_list_path' => '/internal/control/v1/themes',
        'theme_install_path' => '/internal/control/v1/themes/install',
        'theme_update_path' => '/internal/control/v1/themes/update',
        'theme_activate_path' => '/internal/control/v1/themes/activate',
        'theme_data_install_path' => '/internal/control/v1/themes/data-install',
        'theme_sync_path' => '/internal/control/v1/themes/sync',
        'theme_sync_rollback_path' => '/internal/control/v1/themes/sync-rollback',
        'mail_configure_path' => '/internal/control/v1/mail/configure',
        'deskron_configure_path' => '/internal/control/v1/deskron/configure',
        'nonce_ttl_seconds' => (int) env('CONTROL_PLANE_AGENT_NONCE_TTL', 120),
    ],

    'hostinger' => [
        'api_base' => env('HOSTINGER_API_BASE', 'https://developers.hostinger.com'),
        'timeout' => (int) env('HOSTINGER_HTTP_TIMEOUT', 15),
        'webmail_url' => env('HOSTINGER_WEBMAIL_URL', 'https://mail.hostinger.com'),
    ],

    // Customer host: password links and the screen of mail-only customers (docs/modules/mail-customers.md).
    'mail_portal' => [
        'host' => env('OPS_MAIL_PORTAL_HOST', 'posta.codron.co'),
    ],

    // CoMail (shared mailcow). Server URL + API key live on the mail_servers row.
    'comail' => [
        'timeout_seconds' => (int) env('COMAIL_HTTP_TIMEOUT', 15),
        // How long a change waits for another one of the same site (ComailPackageLock). Not an env setting.
        'lock_wait_seconds' => 5,
        'dkim_selector' => 'dkim',
        'dkim_key_size' => 2048,
        // v3 mail security: the CoMail server's address for mta-sts.<domain>,
        // the report mailboxes (aliases on codron.co) and mailcow's spam default.
        'mail_ipv4' => env('COMAIL_MAIL_IPV4', '31.97.79.49'),
        'dmarc_rua' => env('COMAIL_DMARC_RUA', 'dmarc@codron.co'),
        'tlsrpt_rua' => env('COMAIL_TLSRPT_RUA', 'tlsrpt@codron.co'),
        'mta_sts_max_age' => 86400,
        'spam_default_score' => '8,15',
        'security_cache_seconds' => 60,
        // Off: Plane never changes the hourly send limit of an existing mailcow domain
        // (a new domain still gets its package value). On: package and override changes
        // are written, and `ops:comail-rate-limits --apply` works.
        'rate_limits_enforced' => filter_var(env('COMAIL_RATE_LIMITS_ENFORCED', false), FILTER_VALIDATE_BOOL),
    ],

    'cloudflare' => [
        'api_base' => env('CLOUDFLARE_API_BASE', 'https://api.cloudflare.com/client/v4'),
        'timeout' => (int) env('CLOUDFLARE_HTTP_TIMEOUT', 20),
        'default_origin_ipv4' => env('CLOUDFLARE_ORIGIN_IPV4', '72.62.117.147'),
        'wildcard_domain' => env('CLOUDFLARE_WILDCARD_DOMAIN', 'codron.co'),
        // Shared demo / test zones (comma separated): sites under them get no CoMail
        // mail records and no own A record while the zone's `*` record answers
        // (Free zone limit: 200 records). Existing records are never deleted.
        // `?:` so an empty line in .env keeps the default.
        'shared_zones' => env('CLOUDFLARE_SHARED_ZONES') ?: 'sitedemo.tr,testdomain.tr',
    ],

    // Cloudflare Turnstile bot koruması: yeni site provision edilince kendiliğinden kaydolur.
    'turnstile' => [
        'auto_enroll' => (bool) env('OPS_TURNSTILE_AUTO_ENROLL', true),
    ],

    // Trusted agent IPs: seconds between per-site pushes when the list is saved
    // (sites share one CPU-capped host).
    'trusted_ips' => [
        'push_spacing_seconds' => (int) env('OPS_TRUSTED_IPS_PUSH_SPACING', 2),
    ],

    // Bot shield fleet switch: sites per group and the pause between groups
    // (queue and `bot-shield:mode --all` alike).
    'bot_shield' => [
        'batch_size' => (int) env('OPS_BOT_SHIELD_BATCH_SIZE', 5),
        'batch_pause_seconds' => (int) env('OPS_BOT_SHIELD_BATCH_PAUSE', 5),
    ],

    // Site package pushes after a package / add-on edit (docs/modules/site-packages.md). Not an env setting.
    'entitlements' => [
        'push_spacing_seconds' => 2,
        // Package request API of the sites, before the signature check.
        'site_api_ip_per_minute' => 1200,
    ],

    // Search data API of the sites (docs/modules/search-console.md), before the signature check. Not an env setting.
    'search_console' => [
        'site_api_ip_per_minute' => 1200,
    ],

    // Instagram live state of the sites (docs/modules/instagram-live.md). A site asks every two minutes. Not an env setting.
    'instagram_live' => [
        'site_per_minute' => 30,
        'ip_per_minute' => 1200,
    ],

    // Push gateway (docs/modules/push-gateway.md). A send call carries up to 100 devices.
    'push' => [
        'site_per_minute' => 120,
        // Requests with a wrong signature, per IP. Correctly signed ones are never counted here.
        'forged_per_minute' => 60,
        // Of the 10 PHP processes; a send call can wait some 20 seconds for Apple or Google.
        'concurrent_sends' => 4,
        'concurrent_sends_per_site' => 2,
    ],

    // Days a bank receipt is kept after the decision on its package request; the request itself
    // stays. The owner's decision, not an env setting. 0 = never deleted.
    'package_requests' => [
        'receipt_days_approved' => 365,
        'receipt_days_declined' => 30,
    ],

    // Automation market (docs/modules/automation-market.md). `enabled` is what the CMS is told:
    // false closes the market on every site with the next configure push.
    'automation_market' => [
        'enabled' => (bool) env('OPS_AUTOMATION_MARKET_ENABLED', true),
        'site_api_ip_per_minute' => 1200,
        // Sites the hourly net may call for a missing or changed market address.
        'configure_per_hour' => 10,
    ],

    'coolify' => [
        'base_url' => env('COOLIFY_BASE_URL'),
        'api_token' => env('COOLIFY_API_TOKEN'),
        'default_project_uuid' => env('COOLIFY_DEFAULT_PROJECT_UUID'),
        'default_server_uuid' => env('COOLIFY_DEFAULT_SERVER_UUID'),
        // Destination (Docker network) for new apps; the connection's setting wins.
        // Coolify refuses a create without one once the server has several destinations.
        // Default: srv2's standalone docker destination on the `coolify` network.
        // An empty line in .env (as in .env.example) must not drop the default: `?:`, not env()'s default.
        'default_destination_uuid' => env('COOLIFY_DEFAULT_DESTINATION_UUID') ?: 'gokgcs84s8s88gggwoows4ks',
        // Destination for new Docker Image site apps: srv2's "deamon" standalone docker
        // (network deamon-db, where the shared MySQL / Redis run).
        'image_destination_uuid' => env('COOLIFY_IMAGE_DESTINATION_UUID') ?: '31gww8sy8nazbukhozgzlbzw',
        'webhook_secret' => env('COOLIFY_WEBHOOK_SECRET'),
        'timeout' => (int) env('COOLIFY_HTTP_TIMEOUT', 30),
        'auto_rebind_domains' => filter_var(env('COOLIFY_AUTO_REBIND_DOMAINS', true), FILTER_VALIDATE_BOOLEAN),

        /*
        | Cap concurrent Coolify builds per connection (or server uuid). Plane
        | counts unfinished Deployment rows for peer sites before starting another
        | deploy. Default 2: two compose builds fit a shared VPS; a third waits.
        |
        | A single-site deploy (Tekrar deploy, HEAD'de deploy, commit pin, channel
        | switch, provision, domain-bind redeploy) that finds the cap full is not
        | refused: it is recorded as a `waiting` deployment and
        | `WaitingDeployDispatcher` starts it FIFO per host once a slot frees.
        | `waiting_max_minutes` / `waiting_max_attempts` bound how long a row
        | may wait and how many transient start failures it may absorb.
        */
        'deploy' => [
            'max_concurrent_per_server' => (int) env('COOLIFY_MAX_CONCURRENT_PER_SERVER', 2),
            'waiting_max_minutes' => (int) env('COOLIFY_DEPLOY_WAITING_MAX_MINUTES', 120),
            // Host load gate: a new build waits while the host's 5 min load per CPU
            // (reported by the CMS agent health poll, CMS 1.2.63+) is at or above
            // this. ~30 sites keep an 8-CPU host near 3.5 per CPU; the 2026-09-30
            // build storm plus a crawler reached ~30. 0 disables the check.
            'max_load_per_cpu' => (float) env('COOLIFY_DEPLOY_MAX_LOAD_PER_CPU', 6),
            // A load reading older than this says nothing about the host right now.
            'load_reading_max_age_minutes' => (int) env('COOLIFY_DEPLOY_LOAD_READING_MAX_AGE_MINUTES', 20),
            'waiting_max_attempts' => (int) env('COOLIFY_DEPLOY_WAITING_MAX_ATTEMPTS', 5),
            // How long an operator click waits for the host lock before it
            // simply joins the line (the dispatcher holds it while starting).
            'request_lock_wait_seconds' => (int) env('COOLIFY_DEPLOY_REQUEST_LOCK_WAIT_SECONDS', 5),

            /*
            | Every open ops tab polls `/jobs`, and each poll reads the Coolify queue
            | once per connection. Inside this window all pollers share one read, so
            | N tabs cost what one tab costs. 0 disables the cache.
            */
            'queue_cache_seconds' => (int) env('COOLIFY_DEPLOY_QUEUE_CACHE_SECONDS', 5),
        ],

        /*
        | Coolify runs Laravel `throttle` middleware, so fleet-wide bulk ops trip
        | 429 Too Many Attempts. `rate` paces outgoing calls per Coolify host and
        | holds a shared cooldown once one call is throttled; `retry` absorbs the
        | 429 itself. See docs/modules/coolify-client.md.
        */
        'rate' => [
            'min_interval_ms' => (int) env('COOLIFY_MIN_INTERVAL_MS', 120),
            'max_cooldown_ms' => (int) env('COOLIFY_MAX_COOLDOWN_MS', 30000),
        ],
        'retry' => [
            'max_attempts' => (int) env('COOLIFY_RETRY_ATTEMPTS', 3),
            'base_delay_ms' => (int) env('COOLIFY_RETRY_BASE_MS', 500),
            'max_delay_ms' => (int) env('COOLIFY_RETRY_MAX_MS', 8000),
        ],
        'bulk' => [
            // How many times one site may be pushed to the back of a bulk sweep
            // because Coolify was throttling, before it counts as a real failure.
            'max_site_attempts' => (int) env('COOLIFY_BULK_SITE_ATTEMPTS', 6),
            'lock_seconds' => (int) env('COOLIFY_BULK_LOCK_SECONDS', 900),
            'requeue_seconds' => (int) env('COOLIFY_BULK_REQUEUE_SECONDS', 20),
        ],
    ],

    'provision' => [
        'environment_name' => env('COOLIFY_ENVIRONMENT_NAME', 'main'),
        'poll_seconds' => (int) env('COOLIFY_DEPLOY_POLL_SECONDS', 15),
        'poll_max_seconds' => (int) env('COOLIFY_DEPLOY_POLL_MAX_SECONDS', 60),
        'poll_max_attempts' => (int) env('COOLIFY_DEPLOY_POLL_MAX_ATTEMPTS', 40),
        // Throttle / gateway errors while reading status are retried this many
        // times before the deployment row is allowed to record a failure.
        'poll_transient_max_attempts' => (int) env('COOLIFY_DEPLOY_POLL_TRANSIENT_ATTEMPTS', 8),
        'log_excerpt_bytes' => (int) env('COOLIFY_DEPLOY_LOG_EXCERPT_BYTES', 16000),
        // After a successful provision deploy: wait this long before pushing the
        // platform / site SMTP, so the new container is serving (SiteSettingsAfterDeploy).
        'settings_push_delay_seconds' => (int) env('OPS_PROVISION_SETTINGS_PUSH_DELAY', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Coolify fleet import (ops:import-coolify-apps)
    |--------------------------------------------------------------------------
    |
    | Customer sites are Deamon CMS apps only. Plane, Entron, transfer tools,
    | and theme repos are never upserted. dockerfile is importable (warning);
    | other build packs are skipped.
    |
    */

    /*
    | Deploy preflight. Before every Coolify deploy Plane inspects the app live and
    | fixes what is safe to fix before a build: hosts not bound on the compose
    | service and a missing or drifted CONTROL_PLANE_AGENT_SECRET
    | (Plane's value is written; it is never rotated). Catalog env is synced by the
    | deploy call itself. It never blocks the deploy;
    | the outcome is audited as site.deploy_preflight (DeployPreflight).
    */
    'deploy_preflight' => [
        'enabled' => filter_var(env('OPS_DEPLOY_PREFLIGHT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | Failed-deploy diagnosis. Every Failed deployment row is classified
    | (DeploymentFailureClassifier); codes whose evidence lives in the container log
    | pull `GET /applications/{uuid}/logs`. `auto_fix` lets Plane run the single safe
    | fix a code allows (env sync, restart, resync, redeploy) at most once per failure
    | streak inside `repeat_window_hours`; nothing in that set deletes data.
    */
    'diagnosis' => [
        'enabled' => filter_var(env('OPS_DIAGNOSIS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'auto_fix' => filter_var(env('OPS_DIAGNOSIS_AUTO_FIX', true), FILTER_VALIDATE_BOOLEAN),
        'log_lines' => (int) env('OPS_DIAGNOSIS_LOG_LINES', 200),
        'container_logs_bytes' => (int) env('OPS_DIAGNOSIS_LOG_BYTES', 8000),
        'repeat_window_hours' => (int) env('OPS_DIAGNOSIS_REPEAT_HOURS', 24),
    ],

    'import' => [
        'customer_repo_needle' => 'codron-co/deamon',
        'exclude_repo_needles' => [
            'deamon-plane',
            'entron',
            'webapp-transfer',
        ],
        'preferred_build_pack' => 'dockercompose',
        'allowed_build_packs' => ['dockercompose', 'dockerfile'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Off-host uptime watch
    |--------------------------------------------------------------------------
    |
    | tools/ops/deamon-watch.sh on main.codron reads the active site domains from
    | GET /internal/ops/v1/watch-list with this bearer token. Empty = endpoint off.
    |
    */

    'watch' => [
        'token' => (string) env('PLANE_WATCH_TOKEN', ''),
    ],

];
