<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_task_rule_versions', function (Blueprint $table) {
            $table->id();
            $table->string('strategy', 50)->default('inbound_aggregation');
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

        Schema::create('inbound_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('task_no', 30)->unique();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->foreignId('rule_version_id')->constrained('inbound_task_rule_versions')->restrictOnDelete();
            $table->string('origin', 20)->default('aggregation');
            $table->string('group_key', 64);
            $table->json('grouping');
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->decimal('planned_quantity', 15, 3);
            $table->decimal('completed_quantity', 15, 3)->default(0);
            $table->decimal('cancelled_quantity', 15, 3)->default(0);
            $table->decimal('remaining_quantity', 15, 3);
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('assigned_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->string('remark', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
            $table->index(['assigned_to', 'status']);
            $table->index('group_key');
        });

        Schema::create('inbound_task_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbound_task_id')->constrained('inbound_tasks')->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->restrictOnDelete();
            $table->foreignId('document_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('lot_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->decimal('planned_quantity', 15, 3);
            $table->decimal('completed_quantity', 15, 3)->default(0);
            $table->decimal('cancelled_quantity', 15, 3)->default(0);
            $table->decimal('remaining_quantity', 15, 3);
            $table->timestamps();

            $table->unique(['inbound_task_id', 'document_line_id']);
            $table->index(['document_id', 'document_line_id']);
            $table->index('document_line_id');
        });

        Schema::create('inbound_task_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbound_task_id')->constrained('inbound_tasks')->cascadeOnDelete();
            $table->string('event_type', 30);
            $table->decimal('quantity', 15, 3)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_type', 20)->default('user');
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->json('payload')->nullable();
            $table->dateTime('created_at')->index();

            $table->index(['inbound_task_id', 'id']);
        });

        Schema::create('inbound_task_manual_items', function (Blueprint $table) {
            $table->id();
            $table->string('command', 60);
            $table->string('dedupe_key', 160)->unique();
            $table->foreignId('inbound_task_id')->nullable()->constrained('inbound_tasks')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->unsignedInteger('attempts')->default(1);
            $table->text('error');
            $table->json('context')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'warehouse_id']);
        });

        Schema::create('inbound_task_commands', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 100)->unique();
            $table->string('command', 30)->default('aggregate');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_rule_version_id')
                ->nullable()
                ->constrained('inbound_task_rule_versions')
                ->nullOnDelete();
            $table->foreignId('resolved_rule_version_id')
                ->constrained('inbound_task_rule_versions')
                ->restrictOnDelete();
            $table->json('result');
            $table->timestamps();

            $table->index('actor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_task_commands');
        Schema::dropIfExists('inbound_task_manual_items');
        Schema::dropIfExists('inbound_task_events');
        Schema::dropIfExists('inbound_task_sources');
        Schema::dropIfExists('inbound_tasks');
        Schema::dropIfExists('inbound_task_rule_versions');
    }
};
