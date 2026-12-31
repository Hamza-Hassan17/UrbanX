<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_settings') || !Schema::hasColumn('system_settings', 'food_max_delivery_km')) {
            return;
        }

        DB::table('system_settings')->update(['food_max_delivery_km' => 4]);

        try {
            DB::statement('ALTER TABLE `system_settings` ALTER COLUMN `food_max_delivery_km` SET DEFAULT 4');
        } catch (\Throwable $e) {
            // SQLite / driver fallback ignored
        }
    }

    public function down(): void
    {
        // Intentionally left non-destructive so manual admin adjustments are preserved on rollback.
    }
};
