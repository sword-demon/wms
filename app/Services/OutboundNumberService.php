<?php

namespace App\Services;

use App\Models\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * 出库任务与波次编号：前缀 + 日期 + 4 位流水，按天重置。
 */
class OutboundNumberService
{
    public function nextTask(): string
    {
        return $this->next('OT');
    }

    public function nextWave(): string
    {
        return $this->next('WV');
    }

    private function next(string $prefix): string
    {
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
