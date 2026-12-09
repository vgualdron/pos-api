<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dining_zones') && ! Schema::hasColumn('dining_zones', 'prebill_printer_ip')) {
            Schema::table('dining_zones', function (Blueprint $table) {
                $table->string('prebill_printer_ip', 45)->nullable()->after('sort_order');
            });
        }

        if (
            Schema::hasColumn('dining_zones', 'prebill_printer_ip')
            && Schema::hasColumn('dining_zones', 'invoice_printer_ip')
        ) {
            // La IP actual se usaba para precuenta; se copia a ambas para no romper impresión.
            DB::table('dining_zones')
                ->whereNotNull('invoice_printer_ip')
                ->where('invoice_printer_ip', '!=', '')
                ->where(function ($query) {
                    $query->whereNull('prebill_printer_ip')->orWhere('prebill_printer_ip', '');
                })
                ->update([
                    'prebill_printer_ip' => DB::raw('invoice_printer_ip'),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dining_zones') && Schema::hasColumn('dining_zones', 'prebill_printer_ip')) {
            Schema::table('dining_zones', function (Blueprint $table) {
                $table->dropColumn('prebill_printer_ip');
            });
        }
    }
};
