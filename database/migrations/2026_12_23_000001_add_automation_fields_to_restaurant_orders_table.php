<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('prep_time_minutes')->nullable()->after('status');
            $table->timestamp('estimated_ready_at')->nullable()->after('prep_time_minutes');
            $table->timestamp('rider_dispatch_at')->nullable()->after('estimated_ready_at');
            $table->timestamp('rider_dispatched_at')->nullable()->after('rider_dispatch_at');
            $table->timestamp('rider_arrived_restaurant_at')->nullable()->after('rider_location_updated_at');
            $table->timestamp('rider_arrived_customer_at')->nullable()->after('rider_arrived_restaurant_at');

            $table->index(['status', 'estimated_ready_at']);
            $table->index(['status', 'rider_dispatched_at', 'rider_dispatch_at'], 'ro_dispatch_schedule_idx');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'estimated_ready_at']);
            $table->dropIndex('ro_dispatch_schedule_idx');
            $table->dropColumn([
                'prep_time_minutes',
                'estimated_ready_at',
                'rider_dispatch_at',
                'rider_dispatched_at',
                'rider_arrived_restaurant_at',
                'rider_arrived_customer_at',
            ]);
        });
    }
};
