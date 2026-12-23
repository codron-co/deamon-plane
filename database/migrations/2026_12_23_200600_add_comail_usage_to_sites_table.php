<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Last measured mailbox use of a mail-only customer (MailCustomerUsage). The customer list
 * reads only these columns; null means never measured, not zero.
 */
return new class extends Migration
{
    private const COLUMNS = ['comail_mailbox_count', 'comail_used_bytes', 'comail_allocated_mb', 'comail_usage_at'];

    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->unsignedInteger('comail_mailbox_count')->nullable();
            $table->unsignedBigInteger('comail_used_bytes')->nullable();
            $table->unsignedBigInteger('comail_allocated_mb')->nullable();
            $table->timestamp('comail_usage_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
