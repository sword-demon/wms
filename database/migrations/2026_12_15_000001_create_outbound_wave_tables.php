<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbound_wave_rule_versions', function (Blueprint $table) {
            $table->id();
            $table->string('strategy', 50)->default('outbound_wave');
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('published');
            $table->json('rules');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['strategy', 'version']);
            $table->index(['strategy', 'status', 'version']);
        });

        Schema::create('outbound_waves', function (Blueprint $table) {
            $table->id();
            $table->string('wave_no', 30)->unique();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('planned');
            $table->foreignId('rule_version_id')->constrained('outbound_wave_rule_versions')->restrictOnDelete();
            $table->foreignId('requested_rule_version_id')
                ->nullable()
                ->constrained('outbound_wave_rule_versions')
                ->nullOnDelete();
            $table->string('picking_strategy', 20);
            $table->string('request_hash', 64);
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->unsignedInteger('task_count')->default(0);
            $table->decimal('planned_quantity', 15, 3)->default(0);
            $table->string('remark', 500)->nullable();
            $table->json('release_snapshot')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('released_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
        });

        Schema::create('outbound_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('task_no', 30)->unique();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('document_id')->constrained()->restrictOnDelete();
            $table->foreignId('document_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('stock_reservation_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('lot_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('priority')->default(0);
            $table->decimal('planned_quantity', 15, 3);
            $table->string('status', 20)->default('pending');
            $table->foreignId('current_wave_id')->nullable()->constrained('outbound_waves')->nullOnDelete();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
            $table->index(['document_id', 'document_line_id']);
            $table->index('stock_reservation_id');
            $table->index('current_wave_id');
        });

        Schema::create('outbound_wave_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outbound_wave_id')->constrained('outbound_waves')->cascadeOnDelete();
            $table->foreignId('outbound_task_id')->constrained('outbound_tasks')->restrictOnDelete();
            $table->decimal('planned_quantity', 15, 3);
            $table->unsignedSmallInteger('priority')->default(0);
            $table->timestamps();

            $table->unique(['outbound_wave_id', 'outbound_task_id']);
            $table->index('outbound_task_id');
        });

        Schema::create('outbound_wave_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outbound_wave_id')->constrained('outbound_waves')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('decision_type', 30);
            $table->json('recommended');
            $table->json('selected');
            $table->string('override_reason', 500);
            $table->dateTime('created_at')->index();

            $table->index(['outbound_wave_id', 'decision_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_wave_decisions');
        Schema::dropIfExists('outbound_wave_tasks');
        Schema::dropIfExists('outbound_tasks');
        Schema::dropIfExists('outbound_waves');
        Schema::dropIfExists('outbound_wave_rule_versions');
    }
};
