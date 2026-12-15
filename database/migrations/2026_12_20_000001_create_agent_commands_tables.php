<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 50)->index();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->json('payload');
            $table->decimal('quantity', 15, 3)->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->string('request_hash', 64);
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(1);
            $table->json('authorization_snapshot')->nullable();
            $table->json('result')->nullable();
            $table->string('error_code', 50)->nullable();
            $table->string('error_message', 1000)->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['agent_id', 'action', 'status']);
            $table->index(['warehouse_id', 'status', 'created_at']);
        });

        Schema::create('agent_manual_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_command_id')->nullable()->constrained('agent_commands')->cascadeOnDelete();
            $table->foreignId('agent_decision_id')->nullable()->constrained('agent_decisions')->restrictOnDelete();
            $table->string('dedupe_key', 120)->unique();
            $table->foreignId('agent_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 50);
            $table->string('status', 20)->default('open')->index();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->string('error_code', 50)->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->json('context')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'warehouse_id', 'action']);
            $table->index(['agent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_manual_items');
        Schema::dropIfExists('agent_commands');
    }
};
