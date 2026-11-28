<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('table_order_lines') && ! Schema::hasColumn('table_order_lines', 'prepared_at')) {
            Schema::table('table_order_lines', function (Blueprint $table) {
                $table->dateTime('prepared_at')->nullable()->after('sent_at');
                $table->index(['kitchen_station_id', 'prepared_at']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('table_order_lines') && Schema::hasColumn('table_order_lines', 'prepared_at')) {
            Schema::table('table_order_lines', function (Blueprint $table) {
                $table->dropIndex(['kitchen_station_id', 'prepared_at']);
                $table->dropColumn('prepared_at');
            });
        }
    }
};
