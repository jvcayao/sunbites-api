<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Laravel's schema builder cannot widen a MySQL enum's allowed values without
     * doctrine/dbal (not installed in this project), so this is a raw statement.
     *
     * The new config row is inserted here, not left to `SystemConfigurationSeeder`, because
     * that seeder's `upsert()` writes `value` for all six keys on every run — re-running it in
     * production (as a routine "seed the new key" step would suggest) silently resets any
     * admin-customized value (e.g. `credit_limit`) back to its hardcoded default. `insertOrIgnore`
     * against the unique `key` column is safe to run any number of times and needs no separate
     * manual deploy step.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE system_configurations MODIFY type ENUM('integer', 'decimal', 'string', 'boolean') NOT NULL");

        DB::table('system_configurations')->insertOrIgnore([
            'key' => 'auto_downgrade_subscriptions_enabled',
            'value' => '0',
            'type' => 'boolean',
            'label' => 'Auto-Downgrade Unpaid Subscriptions',
            'description' => 'When enabled, a scheduled job on the 1st of each month downgrades subscription students who have not paid for the new month to non-subscription (wallet-only).',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     *
     * Rolling back after a 'boolean' row has been seeded would fail, because that row
     * would hold a value the narrower enum rejects — the normal, well-understood risk of
     * narrowing an enum back down.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE system_configurations MODIFY type ENUM('integer', 'decimal', 'string') NOT NULL");
    }
};
