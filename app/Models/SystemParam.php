<?php

namespace App\Models;

use Database\Factories\SystemParamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * 系统参数：只存 key/value，类型与取值范围由 App\Support\SystemParams 约束。
 *
 * @property int $id
 * @property string $key
 * @property string|null $value
 */
#[Fillable(['key', 'value'])]
class SystemParam extends Model
{
    /** @use HasFactory<SystemParamFactory> */
    use HasFactory;
}
