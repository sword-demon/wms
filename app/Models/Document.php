<?php

namespace App\Models;

use App\Enums\BusinessType;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\StocktakeScope;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $doc_no
 * @property DocumentType $doc_type
 * @property BusinessType|null $biz_type
 * @property int $warehouse_id
 * @property int|null $target_warehouse_id
 * @property int|null $partner_id
 * @property DocumentStatus $status
 * @property int|null $source_document_id
 * @property bool $is_opening
 * @property bool $is_blind
 * @property StocktakeScope|null $scope_type
 * @property array<string, mixed>|null $scope_payload
 * @property Carbon|null $moved_from
 * @property Carbon|null $moved_to
 * @property string|null $remark
 * @property int $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $voided_by
 * @property Carbon|null $voided_at
 */
#[Fillable([
    'doc_no',
    'doc_type',
    'biz_type',
    'warehouse_id',
    'target_warehouse_id',
    'partner_id',
    'status',
    'source_document_id',
    'is_opening',
    'is_blind',
    'scope_type',
    'scope_payload',
    'moved_from',
    'moved_to',
    'remark',
    'created_by',
    'approved_by',
    'approved_at',
    'voided_by',
    'voided_at',
])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'doc_type' => DocumentType::class,
            'biz_type' => BusinessType::class,
            'status' => DocumentStatus::class,
            'is_opening' => 'boolean',
            'is_blind' => 'boolean',
            'scope_type' => StocktakeScope::class,
            'scope_payload' => 'array',
            'moved_from' => 'datetime',
            'moved_to' => 'datetime',
            'approved_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<DocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class);
    }

    /** @return HasMany<RecommendationDecision, $this> */
    public function recommendationDecisions(): HasMany
    {
        return $this->hasMany(RecommendationDecision::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function targetWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'target_warehouse_id');
    }

    /**
     * @return BelongsTo<Partner, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_document_id');
    }

    /**
     * 由本单据生成的单据（例如调拨单生成的调拨出库单与调拨入库单）。
     *
     * @return HasMany<Document, $this>
     */
    public function generatedDocuments(): HasMany
    {
        return $this->hasMany(self::class, 'source_document_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /**
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function scopeOfType(Builder $query, DocumentType $type): Builder
    {
        return $query->where('doc_type', $type->value);
    }

    public function isApproved(): bool
    {
        return $this->status === DocumentStatus::Approved;
    }

    public function isVoided(): bool
    {
        return $this->status === DocumentStatus::Voided;
    }

    public function isEditable(): bool
    {
        return $this->status->isEditable();
    }
}
