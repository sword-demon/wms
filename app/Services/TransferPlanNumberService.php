<?php

namespace App\Services;

use App\Models\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * 跨仓调度计划编号：TP + 日期 + 4 位流水，按天重置。
 */
class TransferPlanNumberService
{
    public function next(): string
    {
        $prefix = 'TP';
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

        return sprintf('%s%s%04d', $prefix, $date, $value);
    }
}
