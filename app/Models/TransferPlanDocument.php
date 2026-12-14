<?php

namespace App\Models;

use Database\Factories\TransferPlanDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 跨仓计划确认后生成的调拨单关联。
 *
 * @property int $id
 * @property int $transfer_plan_id
 * @property int $document_id
 */
#[Fillable(['transfer_plan_id', 'document_id'])]
class TransferPlanDocument extends Model
{
    /** @use HasFactory<TransferPlanDocumentFactory> */
    use HasFactory;

    /** @return BelongsTo<TransferPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TransferPlan::class, 'transfer_plan_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
