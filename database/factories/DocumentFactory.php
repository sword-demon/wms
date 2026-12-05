<?php

namespace Database\Factories;

use App\Enums\BusinessType;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'doc_no' => 'IN'.now()->format('Ymd').fake()->unique()->numerify('####'),
            'doc_type' => DocumentType::Inbound,
            'biz_type' => BusinessType::PurchaseInbound,
            'warehouse_id' => Warehouse::factory(),
            'target_warehouse_id' => null,
            'partner_id' => null,
            'status' => DocumentStatus::Draft,
            'source_document_id' => null,
            'is_opening' => false,
            'remark' => null,
            'created_by' => User::factory(),
        ];
    }

    public function inbound(BusinessType $bizType = BusinessType::PurchaseInbound): static
    {
        return $this->state(fn (array $attributes): array => [
            'doc_type' => DocumentType::Inbound,
            'biz_type' => $bizType,
        ]);
    }

    public function outbound(BusinessType $bizType = BusinessType::SalesOutbound): static
    {
        return $this->state(fn (array $attributes): array => [
            'doc_type' => DocumentType::Outbound,
            'biz_type' => $bizType,
            'doc_no' => 'OUT'.now()->format('Ymd').fake()->unique()->numerify('####'),
        ]);
    }

    public function move(): static
    {
        return $this->state(fn (array $attributes): array => [
            'doc_type' => DocumentType::Move,
            'biz_type' => null,
            'doc_no' => 'MV'.now()->format('Ymd').fake()->unique()->numerify('####'),
        ]);
    }

    public function transfer(): static
    {
        return $this->state(fn (array $attributes): array => [
            'doc_type' => DocumentType::Transfer,
            'biz_type' => null,
            'target_warehouse_id' => Warehouse::factory(),
            'doc_no' => 'TR'.now()->format('Ymd').fake()->unique()->numerify('####'),
        ]);
    }

    public function stocktake(): static
    {
        return $this->state(fn (array $attributes): array => [
            'doc_type' => DocumentType::Stocktake,
            'biz_type' => null,
            'doc_no' => 'PD'.now()->format('Ymd').fake()->unique()->numerify('####'),
        ]);
    }

    public function approved(?User $approver = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DocumentStatus::Approved,
            'approved_by' => $approver?->getKey() ?? User::factory(),
            'approved_at' => now(),
        ]);
    }

    public function opening(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_opening' => true,
            'biz_type' => BusinessType::OtherInbound,
        ]);
    }
}
