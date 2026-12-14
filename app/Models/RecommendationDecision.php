<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'document_id',
    'document_line_id',
    'actor_id',
    'recommendation_type',
    'strategy_version_id',
    'recommended',
    'selected',
    'override_reason',
    'created_at',
])]
class RecommendationDecision extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'recommended' => 'array',
            'selected' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DocumentLine, $this> */
}
