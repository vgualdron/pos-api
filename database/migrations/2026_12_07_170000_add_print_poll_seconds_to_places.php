<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('places') && ! Schema::hasColumn('places', 'print_poll_seconds')) {
            Schema::table('places', function (Blueprint $table) {
                $table->unsignedSmallInteger('print_poll_seconds')->default(3)->after('print_agent_token');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('places') && Schema::hasColumn('places', 'print_poll_seconds')) {
            Schema::table('places', function (Blueprint $table) {
                $table->dropColumn('print_poll_seconds');
            });
        }
    }
};
