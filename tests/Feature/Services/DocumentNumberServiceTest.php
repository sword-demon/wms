<?php

namespace Tests\Feature\Services;

use App\Enums\DocumentType;
use App\Models\Sequence;
use App\Services\DocumentNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentNumberServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_numbers_increase_within_the_same_day_and_prefix(): void
    {
        $this->freezeTime();

        $service = app(DocumentNumberService::class);
        $date = now()->format('Ymd');

        $this->assertSame('IN'.$date.'0001', $service->next(DocumentType::Inbound));
        $this->assertSame('IN'.$date.'0002', $service->next(DocumentType::Inbound));
        $this->assertSame('OUT'.$date.'0001', $service->next(DocumentType::Outbound));
    }

    public function test_sequence_resets_on_the_next_day(): void
    {
        $service = app(DocumentNumberService::class);

        $this->travelTo('2026-12-05 10:00:00');
        $this->assertSame('MV202612050001', $service->next(DocumentType::Move));

        $this->travelTo('2026-12-06 10:00:00');
        $this->assertSame('MV202612060001', $service->next(DocumentType::Move));

        $this->assertSame(2, Sequence::query()->count());
    }

    public function test_sequence_keeps_growing_past_four_digits(): void
    {
        $this->freezeTime();

        Sequence::query()->create([
            'key' => 'TR-'.now()->format('Ymd'),
            'current_value' => 9999,
        ]);

        $this->assertSame('TR'.now()->format('Ymd').'10000', app(DocumentNumberService::class)->next(DocumentType::Transfer));
    }
}
