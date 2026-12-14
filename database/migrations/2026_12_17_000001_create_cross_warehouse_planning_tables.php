<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_agent')->default(false)->after('is_active');
        });

        Schema::create('safety_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 15, 3)->default(0);
            $table->timestamps();

            $table->unique(['warehouse_id', 'item_id']);
        });

        Schema::create('transfer_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('target_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->decimal('distance_km', 12, 3)->default(0);
            $table->decimal('cost_per_unit', 15, 3)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['source_warehouse_id', 'target_warehouse_id']);
        });

        Schema::create('transfer_plan_policy_versions', function (Blueprint $table) {
            $table->id();
            $table->string('strategy', 50)->default('cross_warehouse_planning');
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

        Schema::create('transfer_plans', function (Blueprint $table) {
            $table->id();
            $table->string('plan_no', 30)->unique();
            $table->string('status', 20)->default('planned');
            $table->foreignId('policy_version_id')
                ->constrained('transfer_plan_policy_versions')
                ->restrictOnDelete();
            $table->string('idempotency_key', 100)->unique();
            $table->string('request_hash', 64);
            $table->json('result');
            $table->json('original_result');
            $table->string('remark', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_by']);
        });

        Schema::create('transfer_plan_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_plan_id')->constrained('transfer_plans')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->json('original_result');
            $table->json('adjusted_result');
            $table->string('reason', 500);
            $table->dateTime('created_at')->index();

            $table->index('transfer_plan_id');
        });

        Schema::create('transfer_plan_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_plan_id')->constrained('transfer_plans')->cascadeOnDelete();
            $table->foreignId('document_id')->constrained('documents')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['transfer_plan_id', 'document_id']);
        });

        Schema::create('agent_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('action', 50);
            $table->decimal('max_quantity', 15, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('granted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'warehouse_id', 'action']);
            $table->index(['user_id', 'action', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_authorizations');
        Schema::dropIfExists('transfer_plan_documents');
        Schema::dropIfExists('transfer_plan_adjustments');
        Schema::dropIfExists('transfer_plans');
        Schema::dropIfExists('transfer_plan_policy_versions');
        Schema::dropIfExists('transfer_routes');
        Schema::dropIfExists('safety_stocks');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_agent');
        });
    }
};
