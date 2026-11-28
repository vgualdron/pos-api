<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('waiters')) {
            Schema::create('waiters', function (Blueprint $table) {
                $table->id();
                $table->foreignId('place_id')->constrained('places')->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('status', 20)->default('activo');
                $table->timestamps();

                $table->index(['place_id', 'status']);
            });
        }

        if (! Schema::hasTable('waiter_pairing_challenges')) {
            Schema::create('waiter_pairing_challenges', function (Blueprint $table) {
                $table->id();
                $table->foreignId('place_id')->constrained('places')->cascadeOnDelete();
                $table->string('code', 8);
                $table->string('token', 64)->unique();
                $table->dateTime('expires_at');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['place_id', 'code']);
            });
        }

        if (! Schema::hasTable('waiter_sessions')) {
            Schema::create('waiter_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('place_id')->constrained('places')->cascadeOnDelete();
                $table->foreignId('waiter_id')->constrained('waiters')->cascadeOnDelete();
                $table->string('token_hash', 64)->unique();
                $table->string('device_label', 120)->nullable();
                $table->dateTime('paired_at');
                $table->dateTime('expires_at');
                $table->dateTime('revoked_at')->nullable();
                $table->timestamps();

                $table->index(['place_id', 'expires_at']);
                $table->index(['waiter_id', 'revoked_at']);
            });
        }

        if (Schema::hasTable('table_orders') && ! Schema::hasColumn('table_orders', 'waiter_id')) {
            Schema::table('table_orders', function (Blueprint $table) {
                $table->foreignId('waiter_id')->nullable()->after('user_id')->constrained('waiters')->nullOnDelete();
            });
        }

        if (Schema::hasTable('sales') && ! Schema::hasColumn('sales', 'waiter_id')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->foreignId('waiter_id')->nullable()->after('user_id')->constrained('waiters')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'waiter_id')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropConstrainedForeignId('waiter_id');
            });
        }

        if (Schema::hasTable('table_orders') && Schema::hasColumn('table_orders', 'waiter_id')) {
            Schema::table('table_orders', function (Blueprint $table) {
                $table->dropConstrainedForeignId('waiter_id');
            });
        }

        Schema::dropIfExists('waiter_sessions');
        Schema::dropIfExists('waiter_pairing_challenges');
        Schema::dropIfExists('waiters');
    }
};
