<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('system_settings') && !Schema::hasColumn('system_settings', 'offline_settlement_enabled')) {
            Schema::table('system_settings', function (Blueprint $table) {
                $table->boolean('offline_settlement_enabled')->default(true);
            });
        }

        if (Schema::hasTable('settlement_requests')) {
            return;
        }

        Schema::create('settlement_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 20)->default('taxi'); // taxi | delivery
            $table->decimal('amount', 12, 2);
            $table->string('method', 40); // bank_transfer | easypaisa | jazzcash | office_cash
            $table->string('reference_number', 120)->nullable();
            $table->string('receipt_image')->nullable();
            $table->text('note')->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['scope', 'status', 'created_at']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_requests');
    }
};
