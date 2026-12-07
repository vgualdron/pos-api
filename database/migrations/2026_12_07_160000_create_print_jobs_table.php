<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('places') && ! Schema::hasColumn('places', 'print_agent_token')) {
            Schema::table('places', function (Blueprint $table) {
                $table->string('print_agent_token', 80)->nullable()->after('email');
            });
        }

        if (! Schema::hasTable('print_jobs')) {
            Schema::create('print_jobs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('place_id')->constrained('places')->cascadeOnDelete();
                $table->string('type', 40);
                $table->string('printer_ip', 45);
                $table->unsignedSmallInteger('printer_port')->default(9100);
                $table->json('payload');
                $table->string('status', 20)->default('pending');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('printed_at')->nullable();
                $table->timestamps();

                $table->index(['place_id', 'status', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');

        if (Schema::hasTable('places') && Schema::hasColumn('places', 'print_agent_token')) {
            Schema::table('places', function (Blueprint $table) {
                $table->dropColumn('print_agent_token');
            });
        }
    }
};
