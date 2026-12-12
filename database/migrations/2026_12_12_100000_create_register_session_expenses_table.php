<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('register_session_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('register_session_id')->constrained('register_sessions')->cascadeOnDelete();
            $table->foreignId('place_id')->constrained('places')->restrictOnDelete();
            $table->foreignId('station_id')->constrained('stations')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('concept', 255);
            $table->timestamp('spent_at');
            $table->timestamps();

            $table->index(['register_session_id', 'spent_at']);
        });

        Schema::table('register_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('register_sessions', 'expenses_total')) {
                $table->decimal('expenses_total', 14, 2)->default(0)->after('tips_total');
            }
        });
    }

    public function down(): void
    {
        Schema::table('register_sessions', function (Blueprint $table) {
            if (Schema::hasColumn('register_sessions', 'expenses_total')) {
                $table->dropColumn('expenses_total');
            }
        });

        Schema::dropIfExists('register_session_expenses');
    }
};
