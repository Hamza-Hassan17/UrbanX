<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('settlement_requests');
    }

    public function down(): void
    {
        // Intentionally left empty; offline settlement requests feature was removed.
    }
};
