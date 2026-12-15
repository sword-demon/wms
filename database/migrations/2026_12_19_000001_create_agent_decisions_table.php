<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_decisions', function (Blueprint $table) {
            $table->id();
            $table->string('scenario', 50)->index();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('triggered_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->string('request_hash', 64)->nullable();
            $table->json('parameters')->nullable();
            $table->json('context_summary');
            $table->string('context_hash', 64);
            $table->foreignId('strategy_version_id')
                ->nullable()
                ->constrained('custom_strategy_versions')
                ->restrictOnDelete();
            $table->string('prompt_version', 50);
            $table->string('provider', 50)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('status', 20)->default('processing')->index();
            $table->json('baseline')->nullable();
            $table->json('suggestion')->nullable();
            $table->json('override')->nullable();
            $table->json('validation_errors')->nullable();
            $table->json('tool_calls')->nullable();
            $table->json('usage')->nullable();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_code', 50)->nullable();
            $table->string('error_message', 1000)->nullable();
            $table->foreignId('overridden_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('overridden_at')->nullable();
            $table->timestamps();

            $table->index(['warehouse_id', 'scenario', 'status']);
            $table->index(['agent_id', 'model', 'strategy_version_id']);
            $table->index(['triggered_by', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_decisions');
    }
};
