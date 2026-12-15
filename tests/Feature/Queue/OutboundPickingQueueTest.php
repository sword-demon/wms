<?php

namespace Tests\Feature\Queue;

use App\Jobs\ShipOutboundTaskJob;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\OutboundTask;
use App\Models\OutboundTaskManualItem;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class OutboundPickingQueueTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_ship_job_replay_ships_once_without_duplicate_ledger(): void
    {
        $setup = $this->reviewedOutboundTask('5.000');
        $taskId = $setup['task']->id;
        $reviewerId = $setup['reviewer']->id;

        ShipOutboundTaskJob::dispatch($taskId, $reviewerId);
        ShipOutboundTaskJob::dispatch($taskId, $reviewerId);

        $this->assertSame('completed', OutboundTask::query()->findOrFail($taskId)->status->value);
        $this->assertSame('approved', Document::query()->findOrFail($setup['document']->id)->status->value);
        $this->assertSame(1, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
        $this->assertSame('consumed', $setup['reservation']->fresh()->status);
        $this->assertDatabaseCount('outbound_task_manual_items', 0);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $reviewerId,
            'action' => 'outbound.task.ship',
            'target_type' => 'outbound_task',
            'target_id' => $taskId,
        ]);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'outbound.task.ship')
            ->count());
    }

    public function test_ship_job_business_failure_marks_exception_and_manual_item(): void
    {
        $setup = $this->reviewedOutboundTask('5.000');
        StockBalance::query()
            ->where('warehouse_id', $setup['warehouse']->id)
            ->where('location_id', $setup['location']->id)
            ->where('item_id', $setup['item']->id)
            ->where('lot_id', $setup['lot']->id)
            ->update(['quantity' => '1.000']);

        ShipOutboundTaskJob::dispatch($setup['task']->id, $setup['reviewer']->id);

        $this->assertSame('exception', OutboundTask::query()->findOrFail($setup['task']->id)->status->value);
        $this->assertDatabaseCount('outbound_task_manual_items', 1);
        $manual = OutboundTaskManualItem::query()->firstOrFail();
        $this->assertSame('ship_outbound_task', $manual->command);
        $this->assertSame('open', $manual->status);
        $this->assertSame($setup['task']->id, $manual->outbound_task_id);
        $this->assertStringContainsString('库存不足', $manual->error);
        $this->assertSame(0, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
    }

    public function test_exhausted_ship_job_records_attempts_and_manual_item(): void
    {
        $setup = $this->reviewedOutboundTask('5.000');
        $job = new ShipOutboundTaskJob($setup['task']->id, $setup['reviewer']->id);
        $job->withFakeQueueInteractions();
        $job->job->attempts = 3;

        $job->failed(new \RuntimeException('队列超时'));
        $job->failed(new \RuntimeException('队列超时'));

        $this->assertSame('exception', OutboundTask::query()->findOrFail($setup['task']->id)->status->value);
        $this->assertDatabaseCount('outbound_task_manual_items', 1);
        $manual = OutboundTaskManualItem::query()->firstOrFail();
        $this->assertSame(3, $manual->attempts);
        $this->assertSame('队列超时', $manual->error);
        $this->assertSame('open', $manual->status);
    }

    public function test_ship_endpoint_with_queue_flag_dispatches_job(): void
    {
        $setup = $this->reviewedOutboundTask('5.000');
        Sanctum::actingAs($setup['reviewer']);
        Queue::fake([ShipOutboundTaskJob::class]);

        $this->postJson('/api/v1/outbound-tasks/'.$setup['task']->id.'/ship', ['queue' => true])
            ->assertStatus(202)
            ->assertJsonPath('data.queued', true);

        Queue::assertPushed(
            ShipOutboundTaskJob::class,
            fn (ShipOutboundTaskJob $job): bool => $job->taskId === $setup['task']->id
                && $job->actorId === $setup['reviewer']->id,
        );
        $this->assertSame('reviewed', OutboundTask::query()->findOrFail($setup['task']->id)->status->value);
    }
}
