<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_strategy_versions', function (Blueprint $table) {
            $table->id();
            $table->string('strategy_type', 50);
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft');
            $table->json('rules');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('published_at')->nullable();
            $table->foreignId('disabled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('disabled_at')->nullable();
            $table->foreignId('previous_version_id')
                ->nullable()
                ->constrained('custom_strategy_versions')
                ->restrictOnDelete();
            $table->foreignId('rollback_of_id')
                ->nullable()
                ->constrained('custom_strategy_versions')
                ->restrictOnDelete();
            $table->json('diff')->nullable();
            $table->timestamps();

            $table->unique(['strategy_type', 'version']);
            $table->index(['strategy_type', 'status', 'version']);
        });

        Schema::table('recommendation_decisions', function (Blueprint $table) {
            $table->foreignId('strategy_version_id')
                ->nullable()
                ->after('recommendation_type')
                ->constrained('custom_strategy_versions')
                ->restrictOnDelete();
        });

        Schema::table('inbound_tasks', function (Blueprint $table) {
            $table->foreignId('strategy_version_id')
                ->nullable()
                ->after('rule_version_id')
                ->constrained('custom_strategy_versions')
                ->restrictOnDelete();
        });

        Schema::table('outbound_waves', function (Blueprint $table) {
            $table->foreignId('strategy_version_id')
                ->nullable()
                ->after('rule_version_id')
                ->constrained('custom_strategy_versions')
                ->restrictOnDelete();
        });

        Schema::table('transfer_plans', function (Blueprint $table) {
            $table->foreignId('strategy_version_id')
                ->nullable()
                ->after('policy_version_id')
                ->constrained('custom_strategy_versions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transfer_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('strategy_version_id');
        });

        Schema::table('outbound_waves', function (Blueprint $table) {
            $table->dropConstrainedForeignId('strategy_version_id');
        });

        Schema::table('inbound_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('strategy_version_id');
        });

        Schema::table('recommendation_decisions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('strategy_version_id');
        });

        Schema::dropIfExists('custom_strategy_versions');
    }
};
