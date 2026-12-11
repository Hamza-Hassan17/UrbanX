<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('security_deposit_amount', 12, 2)->default(0)->after('total_amount');
            $table->enum('security_deposit_status', ['not_required', 'cash_due', 'cash_collected', 'refunded', 'withheld'])
                ->default('not_required')->after('security_deposit_amount');
            $table->timestamp('security_deposit_collected_at')->nullable()->after('security_deposit_status');
            $table->timestamp('security_deposit_resolved_at')->nullable()->after('security_deposit_collected_at');
            $table->string('security_deposit_note', 500)->nullable()->after('security_deposit_resolved_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn([
                'security_deposit_amount', 'security_deposit_status', 'security_deposit_collected_at',
                'security_deposit_resolved_at', 'security_deposit_note',
            ]);
        });
    }
};
