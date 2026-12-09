<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_categories') && ! Schema::hasColumn('product_categories', 'kitchen_station_id')) {
            Schema::table('product_categories', function (Blueprint $table) {
                $table->foreignId('kitchen_station_id')
                    ->nullable()
                    ->after('show_on_register')
                    ->constrained('stations')
                    ->nullOnDelete();
            });
        }

        if (
            Schema::hasColumn('product_categories', 'kitchen_station_id')
            && Schema::hasColumn('products', 'kitchen_station_id')
        ) {
            $categories = DB::table('product_categories')->select('id')->get();
            foreach ($categories as $category) {
                $stationId = DB::table('products')
                    ->select('kitchen_station_id', DB::raw('COUNT(*) as total'))
                    ->where('product_category_id', $category->id)
                    ->whereNotNull('kitchen_station_id')
                    ->groupBy('kitchen_station_id')
                    ->orderByDesc('total')
                    ->value('kitchen_station_id');

                if ($stationId) {
                    DB::table('product_categories')
                        ->where('id', $category->id)
                        ->update(['kitchen_station_id' => $stationId]);
                }
            }
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'kitchen_station_id')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropConstrainedForeignId('kitchen_station_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'kitchen_station_id')) {
            Schema::table('products', function (Blueprint $table) {
                $table->foreignId('kitchen_station_id')
                    ->nullable()
                    ->after('product_category_id')
                    ->constrained('stations')
                    ->nullOnDelete();
            });
        }

        if (
            Schema::hasColumn('products', 'kitchen_station_id')
            && Schema::hasColumn('product_categories', 'kitchen_station_id')
        ) {
            $categories = DB::table('product_categories')
                ->whereNotNull('kitchen_station_id')
                ->get(['id', 'kitchen_station_id']);

            foreach ($categories as $category) {
                DB::table('products')
                    ->where('product_category_id', $category->id)
                    ->whereNull('kitchen_station_id')
                    ->update(['kitchen_station_id' => $category->kitchen_station_id]);
            }
        }

        if (Schema::hasTable('product_categories') && Schema::hasColumn('product_categories', 'kitchen_station_id')) {
            Schema::table('product_categories', function (Blueprint $table) {
                $table->dropConstrainedForeignId('kitchen_station_id');
            });
        }
    }
};
