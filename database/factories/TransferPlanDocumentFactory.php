<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\TransferPlan;
use App\Models\TransferPlanDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransferPlanDocument>
 */
class TransferPlanDocumentFactory extends Factory
{
    protected $model = TransferPlanDocument::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'transfer_plan_id' => TransferPlan::factory(),
            'document_id' => Document::factory(),
        ];
    }
}
