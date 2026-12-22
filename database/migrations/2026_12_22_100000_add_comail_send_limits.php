<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CoMail hourly send limits: package values, a per-domain override and the log
 * of refused sends. Only Plane's own rows change here; mailcow is written by
 * ops:comail-rate-limits or, with ops.comail.rate_limits_enforced on, by a
 * package / override change. See docs/modules/comail.md.
 */
return new class extends Migration
{
    /** The column default so far; any other value was chosen by an operator and stays. */
    private const OLD_DEFAULT = 300;

    private const BY_SLUG = ['free' => 10, 'starter' => 20, 'business' => 40];

    private const CORPORATE = ['kurumsal', 'corporate', 'enterprise'];

    private const CORPORATE_LIMIT = 60;

    public function up(): void
    {
        Schema::table('site_comail_domains', function (Blueprint $table) {
            // Null = the package limit.
            $table->unsignedInteger('rate_limit_override')->nullable()->after('report_auth_at');
            // The last limit Plane wrote (or confirmed) on mailcow: tells Plane's own value from a hand-set one.
            $table->unsignedInteger('rate_limit_applied')->nullable()->after('rate_limit_override');
            $table->timestamp('rate_limit_notified_at')->nullable()->after('rate_limit_applied');
        });

        // One row per refused send. No sender address, recipient, subject or content.
        Schema::create('comail_rate_limit_events', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 255);
            $table->char('fingerprint', 64)->unique();
            $table->timestamp('occurred_at')->index();
            $table->timestamp('created_at')->nullable();

            $table->index(['domain', 'occurred_at'], 'comail_rate_limit_events_domain_idx');
        });

        foreach (DB::table('mail_packages')->where('rate_limit_per_hour', self::OLD_DEFAULT)->get(['id', 'slug', 'name']) as $package) {
            $slug = mb_strtolower(trim((string) $package->slug));
            $limit = self::BY_SLUG[$slug] ?? null;
            if ($limit === null && array_intersect([$slug, mb_strtolower(trim((string) $package->name))], self::CORPORATE) !== []) {
                $limit = self::CORPORATE_LIMIT;
            }
            if ($limit !== null) {
                DB::table('mail_packages')->where('id', $package->id)->update(['rate_limit_per_hour' => $limit]);
            }
        }
    }

    public function down(): void
    {
        // Package values stay: they may have been edited since.
        Schema::dropIfExists('comail_rate_limit_events');

        Schema::table('site_comail_domains', function (Blueprint $table) {
            $table->dropColumn(['rate_limit_override', 'rate_limit_applied', 'rate_limit_notified_at']);
        });
    }
};
