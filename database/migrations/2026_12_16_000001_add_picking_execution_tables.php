<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbound_tasks', function (Blueprint $table) {
            $table->foreignId('claimed_by')->nullable()->after('current_wave_id')->constrained('users')->nullOnDelete();
            $table->dateTime('claimed_at')->nullable()->after('claimed_by');
            $table->decimal('picked_quantity', 15, 3)->default(0)->after('planned_quantity');
            $table->decimal('short_quantity', 15, 3)->default(0)->after('picked_quantity');
            $table->decimal('cancelled_quantity', 15, 3)->default(0)->after('short_quantity');
            $table->decimal('remaining_quantity', 15, 3)->default(0)->after('cancelled_quantity');
            $table->string('short_reason', 500)->nullable()->after('remaining_quantity');
            $table->foreignId('reviewed_by')->nullable()->after('short_reason')->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable()->after('reviewed_by');
            $table->foreignId('shipped_by')->nullable()->after('reviewed_at')->constrained('users')->nullOnDelete();
            $table->dateTime('shipped_at')->nullable()->after('shipped_by');
            $table->foreignId('cancelled_by')->nullable()->after('shipped_at')->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable()->after('cancelled_by');
            $table->string('cancel_reason', 500)->nullable()->after('cancelled_at');
            $table->string('exception_reason', 500)->nullable()->after('cancel_reason');
        });

        DB::statement(
            'UPDATE outbound_tasks
             SET remaining_quantity = planned_quantity
             WHERE remaining_quantity = 0 AND picked_quantity = 0 AND short_quantity = 0',
        );

        Schema::create('outbound_task_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outbound_task_id')->constrained('outbound_tasks')->cascadeOnDelete();
            $table->string('event_type', 30);
            $table->decimal('quantity', 15, 3)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_type', 20)->default('user');
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->json('payload')->nullable();
            $table->dateTime('created_at')->index();

            $table->index(['outbound_task_id', 'id']);
        });

        Schema::create('outbound_task_manual_items', function (Blueprint $table) {
            $table->id();
            $table->string('command', 60);
            $table->string('dedupe_key', 160)->unique();
            $table->foreignId('outbound_task_id')->nullable()->constrained('outbound_tasks')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->unsignedInteger('attempts')->default(1);
            $table->text('error');
            $table->json('context')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'warehouse_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_task_manual_items');
        Schema::dropIfExists('outbound_task_events');

        Schema::table('outbound_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('claimed_by');
            $table->dropColumn([
                'claimed_at',
                'picked_quantity',
                'short_quantity',
                'cancelled_quantity',
                'remaining_quantity',
                'short_reason',
            ]);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn('reviewed_at');
            $table->dropConstrainedForeignId('shipped_by');
            $table->dropColumn('shipped_at');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_reason', 'exception_reason']);
        });
    }
};
