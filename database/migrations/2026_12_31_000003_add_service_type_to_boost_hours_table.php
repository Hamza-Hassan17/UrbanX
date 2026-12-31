<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boost_hours', function (Blueprint $table) {
            if (!Schema::hasColumn('boost_hours', 'service_type')) {
                $table->string('service_type', 20)->default('ride')->after('id');
                $table->index('service_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('boost_hours', function (Blueprint $table) {
            if (Schema::hasColumn('boost_hours', 'service_type')) {
                $table->dropIndex(['service_type']);
                $table->dropColumn('service_type');
            }
        });
    }
};
