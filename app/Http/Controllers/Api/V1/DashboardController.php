<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Document;
use App\Models\Item;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\Warehouse;
use App\Support\ApiResponse;
use App\Support\DocumentPermissions;
use App\Support\SystemParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ApiHelpers;

    /**
     * 仪表盘概览：全部指标按当前用户的仓库授权与可查看单据类型收窄。
     */
    public function summary(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $allowed = $user->allowedWarehouseIds();
        $viewableTypes = array_map(
            static fn (DocumentType $type): string => $type->value,
            DocumentPermissions::viewableTypes($user),
        );

        $warehouses = Warehouse::query()
            ->when($allowed !== null, fn ($query) => $query->whereIn('id', $allowed))
            ->where('is_active', true)
            ->count();

        $stockRows = StockBalance::query()
            ->when($allowed !== null, fn ($query) => $query->whereIn('warehouse_id', $allowed))
            ->where('quantity', '>', 0)
            ->count();

        $draftDocuments = Document::query()
            ->whereIn('doc_type', $viewableTypes)
            ->where('status', DocumentStatus::Draft->value)
            ->when($allowed !== null, fn ($query) => $query->where(fn ($sub) => $sub
                ->whereIn('warehouse_id', $allowed)
                ->orWhereIn('target_warehouse_id', $allowed)))
            ->count();

        $todayMovements = StockTransaction::query()
            ->when($allowed !== null, fn ($query) => $query->whereIn('warehouse_id', $allowed))
            ->whereDate('created_at', today())
            ->count();

        // 临期批次：到期日在"今天 + 效期预警提前天数"之内且仍有库存。
        $warningDays = (int) SystemParams::get(SystemParams::EXPIRY_WARNING_DAYS);

        $expiringLots = StockBalance::query()
            ->when($allowed !== null, fn ($query) => $query->whereIn('warehouse_id', $allowed))
            ->where('quantity', '>', 0)
            ->whereHas('lot', fn ($query) => $query
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', today()->addDays($warningDays)))
            ->count();

        return ApiResponse::success([
            'user' => UserResource::make($user->load(['role.permissions', 'warehouses']))->resolve($request),
            'stats' => [
                ['key' => 'warehouses', 'label' => '可操作仓库', 'value' => $warehouses],
                ['key' => 'items', 'label' => '商品数', 'value' => Item::query()->where('is_active', true)->count()],
                ['key' => 'stock_rows', 'label' => '有库存批次行', 'value' => $stockRows],
                ['key' => 'draft_documents', 'label' => '待审核单据', 'value' => $draftDocuments],
                ['key' => 'today_movements', 'label' => '今日库存变动', 'value' => $todayMovements],
                ['key' => 'expiring_lots', 'label' => "{$warningDays} 天内临期批次", 'value' => $expiringLots],
            ],
            'expiry_warning_days' => $warningDays,
        ]);
    }
}
