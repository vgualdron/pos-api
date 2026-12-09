<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            $table->boolean('allows_half_and_half')->default(false)->after('show_on_register');
        });

        Schema::table('table_order_lines', function (Blueprint $table) {
            $table->string('half_mode', 20)->default('whole')->after('notes');
            $table->unsignedBigInteger('half_a_product_id')->nullable()->after('half_mode');
            $table->unsignedBigInteger('half_b_product_id')->nullable()->after('half_a_product_id');
            $table->string('half_a_name', 180)->nullable()->after('half_b_product_id');
            $table->string('half_b_name', 180)->nullable()->after('half_a_name');
            $table->decimal('half_a_unit_price', 14, 2)->nullable()->after('half_b_name');
            $table->decimal('half_b_unit_price', 14, 2)->nullable()->after('half_a_unit_price');

            $table->foreign('half_a_product_id')->references('id')->on('products')->nullOnDelete();
            $table->foreign('half_b_product_id')->references('id')->on('products')->nullOnDelete();
        });

        Schema::table('sale_lines', function (Blueprint $table) {
            $table->string('half_mode', 20)->default('whole')->after('cost_total');
            $table->unsignedBigInteger('half_a_product_id')->nullable()->after('half_mode');
            $table->unsignedBigInteger('half_b_product_id')->nullable()->after('half_a_product_id');
            $table->string('half_a_name', 180)->nullable()->after('half_b_product_id');
            $table->string('half_b_name', 180)->nullable()->after('half_a_name');
            $table->decimal('half_a_unit_price', 14, 2)->nullable()->after('half_b_name');
            $table->decimal('half_b_unit_price', 14, 2)->nullable()->after('half_a_unit_price');

            $table->foreign('half_a_product_id')->references('id')->on('products')->nullOnDelete();
            $table->foreign('half_b_product_id')->references('id')->on('products')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->dropForeign(['half_a_product_id']);
            $table->dropForeign(['half_b_product_id']);
            $table->dropColumn([
                'half_mode',
                'half_a_product_id',
                'half_b_product_id',
                'half_a_name',
                'half_b_name',
                'half_a_unit_price',
                'half_b_unit_price',
            ]);
        });

        Schema::table('table_order_lines', function (Blueprint $table) {
            $table->dropForeign(['half_a_product_id']);
            $table->dropForeign(['half_b_product_id']);
            $table->dropColumn([
                'half_mode',
                'half_a_product_id',
                'half_b_product_id',
                'half_a_name',
                'half_b_name',
                'half_a_unit_price',
                'half_b_unit_price',
            ]);
        });

        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropColumn('allows_half_and_half');
        });
    }
};
