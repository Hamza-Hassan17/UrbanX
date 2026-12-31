<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'payment_hold_extended_until')) {
                $table->timestamp('payment_hold_extended_until')->nullable()->after('last_location_at');
            }
            if (!Schema::hasColumn('users', 'payment_hold_waived_cutoff_at')) {
                $table->timestamp('payment_hold_waived_cutoff_at')->nullable()->after('payment_hold_extended_until');
            }
            if (!Schema::hasColumn('users', 'payment_hold_note')) {
                $table->string('payment_hold_note', 500)->nullable()->after('payment_hold_waived_cutoff_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['payment_hold_note', 'payment_hold_waived_cutoff_at', 'payment_hold_extended_until'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
