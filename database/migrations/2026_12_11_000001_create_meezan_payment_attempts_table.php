<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meezan_payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 40);
            $table->string('payable_type', 80);
            $table->unsignedBigInteger('payable_id');
            $table->string('merchant_order_number', 32)->unique();
            $table->string('gateway_order_id', 80)->nullable()->unique();
            $table->text('form_url')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('status', 24)->default('pending');
            $table->string('gateway_error_code', 32)->nullable();
            $table->text('gateway_error_message')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->json('gateway_response')->nullable();
            $table->timestamps();

            $table->index(['payable_type', 'payable_id', 'status']);
            $table->index(['user_id', 'purpose', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meezan_payment_attempts');
    }
};
