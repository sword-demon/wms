<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * 单据编号：类型前缀 + 日期 + 4 位流水，流水按"前缀 + 日期"每天重置。
 */
class DocumentNumberService
{
    public function next(DocumentType $type): string
    {
        $prefix = $type->numberPrefix();
        $date = now()->format('Ymd');
        $key = $prefix.'-'.$date;

        $value = DB::transaction(function () use ($key): int {
            $sequence = Sequence::query()->where('key', $key)->lockForUpdate()->first();

            if ($sequence === null) {
                DB::table('sequences')->insertOrIgnore([
                    'key' => $key,
                    'current_value' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $sequence = Sequence::query()->where('key', $key)->lockForUpdate()->firstOrFail();
            }

            $next = $sequence->current_value + 1;
            $sequence->update(['current_value' => $next]);

            return $next;
        });

        // 流水超过 4 位时位数自然增长（例如 10000），不会因为当天单量过大而失败。
        return sprintf('%s%s%04d', $prefix, $date, $value);
    }
}
