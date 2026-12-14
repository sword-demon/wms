<?php

namespace App\Services;

use App\Models\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * 入库任务编号：IT + 日期 + 4 位流水，流水按天重置。
 */
class InboundTaskNumberService
{
    public function next(): string
    {
        $prefix = 'IT';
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
