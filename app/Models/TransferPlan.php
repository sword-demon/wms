<?php

namespace App\Models;

use App\Enums\TransferPlanStatus;
use Database\Factories\TransferPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 跨仓调度建议计划；确认后关联由 DocumentService 创建的调拨单。
 *
 * @property int $id
 * @property string $plan_no
 * @property TransferPlanStatus $status
 * @property int $policy_version_id
 * @property int|null $strategy_version_id
 * @property string $idempotency_key
 * @property string $request_hash
 * @property array<string, mixed> $result
 * @property array<string, mixed> $original_result
 * @property string|null $remark
 * @property int $created_by
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 */
#[Fillable([
    'plan_no',
    'status',
    'policy_version_id',
    'strategy_version_id',
    'idempotency_key',
    'request_hash',
    'result',
    'original_result',
    'remark',
    'created_by',
    'confirmed_by',
    'confirmed_at',
])]
class TransferPlan extends Model
{
    /** @use HasFactory<TransferPlanFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => TransferPlanStatus::class,
            'result' => 'array',
            'original_result' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TransferPlanPolicyVersion, $this> */
    public function policyVersion(): BelongsTo
    {
        return $this->belongsTo(TransferPlanPolicyVersion::class, 'policy_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** @return HasMany<TransferPlanAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(TransferPlanAdjustment::class)->orderBy('id');
    }

    /** @return HasMany<TransferPlanDocument, $this> */
    public function planDocuments(): HasMany
    {
        return $this->hasMany(TransferPlanDocument::class)->orderBy('id');
    }

    /** @return BelongsToMany<Document, $this> */
    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'transfer_plan_documents', 'transfer_plan_id', 'document_id')
            ->withTimestamps()
            ->orderBy('transfer_plan_documents.id');
    }
}
