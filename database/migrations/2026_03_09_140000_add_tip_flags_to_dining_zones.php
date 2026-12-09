<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dining_zones')) {
            return;
        }

        Schema::table('dining_zones', function (Blueprint $table) {
            if (! Schema::hasColumn('dining_zones', 'prebill_include_tip')) {
                $table->boolean('prebill_include_tip')->default(true)->after('invoice_printer_ip');
            }
            if (! Schema::hasColumn('dining_zones', 'invoice_include_tip')) {
                $table->boolean('invoice_include_tip')->default(true)->after('prebill_include_tip');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('dining_zones')) {
            return;
        }

        Schema::table('dining_zones', function (Blueprint $table) {
            if (Schema::hasColumn('dining_zones', 'invoice_include_tip')) {
                $table->dropColumn('invoice_include_tip');
            }
            if (Schema::hasColumn('dining_zones', 'prebill_include_tip')) {
                $table->dropColumn('prebill_include_tip');
            }
        });
    }
};
