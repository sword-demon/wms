<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\CsvExport;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    use ApiHelpers;

    private const EXPORT_LIMIT = 20000;

    /**
     * 库存余额报表：按仓库 + 商品 + 批次汇总。
     */
    public function balance(Request $request): JsonResponse|StreamedResponse
    {
        $user = $this->user($request);
        $query = $this->balanceQuery($request, $user);

        if ($request->query('export') === 'csv') {
            $rows = $query->limit(self::EXPORT_LIMIT)->get();

            return CsvExport::download(
                'stock-balance-'.now()->format('Ymd').'.csv',
                ['仓库编码', '仓库名称', '商品编码', '商品名称', '单位', '批号', '有效期', '库位数', '数量'],
                $rows->map(fn (StockBalance $row): array => [
                    $row->getAttribute('warehouse_code'),
                    $row->getAttribute('warehouse_name'),
                    $row->getAttribute('item_sku'),
                    $row->getAttribute('item_name'),
                    $row->getAttribute('unit'),
                    $row->getAttribute('lot_no'),
                    $row->getAttribute('expiry_date'),
                    $row->getAttribute('location_count'),
                    Quantity::normalize((string) $row->getAttribute('quantity')),
                ])->all(),
            );
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated($paginator, fn (StockBalance $row): array => [
            'warehouse_id' => $row->warehouse_id,
            'warehouse_code' => $row->getAttribute('warehouse_code'),
            'warehouse_name' => $row->getAttribute('warehouse_name'),
            'item_id' => $row->item_id,
            'item_sku' => $row->getAttribute('item_sku'),
            'item_name' => $row->getAttribute('item_name'),
            'unit' => $row->getAttribute('unit'),
            'lot_id' => $row->lot_id,
            'lot_no' => $row->getAttribute('lot_no'),
            'expiry_date' => $row->getAttribute('expiry_date'),
            'location_count' => (int) $row->getAttribute('location_count'),
            'quantity' => Quantity::normalize((string) $row->getAttribute('quantity')),
        ]);
    }

    /**
     * 入库报表：已审核入库单产生的入库流水。
     */
    public function inbound(Request $request): JsonResponse|StreamedResponse
    {
        return $this->movement($request, DocumentType::Inbound, 'inbound');
    }

    /**
     * 出库报表：已审核出库单产生的出库流水。
     */
    public function outbound(Request $request): JsonResponse|StreamedResponse
    {
        return $this->movement($request, DocumentType::Outbound, 'outbound');
    }

    /**
     * 盘点报表：盘点单在第二阶段提供，当前返回空结果。
     */
    public function stocktake(Request $request): JsonResponse
    {
        return ApiResponse::paginated(
            new LengthAwarePaginator([], 0, $this->perPage($request), 1),
            fn (): array => [],
            '盘点报表将在第二阶段随盘点管理一起提供',
        );
    }

    private function movement(Request $request, DocumentType $type, string $name): JsonResponse|StreamedResponse
    {
        $user = $this->user($request);
        $query = $this->movementQuery($request, $user, $type);

        $map = fn (StockTransaction $row): array => [
            'occurred_at' => $row->created_at->toIso8601String(),
            'doc_no' => $row->getAttribute('doc_no'),
            'biz_type' => $row->getAttribute('biz_type'),
            'is_opening' => (bool) $row->getAttribute('is_opening'),
            'warehouse_id' => $row->warehouse_id,
            'warehouse_code' => $row->getAttribute('warehouse_code'),
            'warehouse_name' => $row->getAttribute('warehouse_name'),
            'location_code' => $row->getAttribute('location_code'),
            'item_id' => $row->item_id,
            'item_sku' => $row->getAttribute('item_sku'),
            'item_name' => $row->getAttribute('item_name'),
            'lot_no' => $row->getAttribute('lot_no'),
            'quantity' => Quantity::normalize((string) $row->getAttribute('quantity')),
        ];

        if ($request->query('export') === 'csv') {
            $rows = $query->limit(self::EXPORT_LIMIT)->get();
            $showOpening = $type === DocumentType::Inbound;

            $headers = ['时间', '单号', '业务类型'];

            if ($showOpening) {
                $headers[] = '期初';
            }

            $headers = [...$headers, '仓库编码', '仓库名称', '库位', '商品编码', '商品名称', '批号', '数量'];

            return CsvExport::download(
                $name.'-'.now()->format('Ymd').'.csv',
                $headers,
                $rows->map(function (StockTransaction $row) use ($showOpening): array {
                    $cells = [
                        $row->created_at->toDateTimeString(),
                        $row->getAttribute('doc_no'),
                        $row->getAttribute('biz_type'),
                    ];

                    if ($showOpening) {
                        $cells[] = $row->getAttribute('is_opening') ? '是' : '否';
                    }

                    return [...$cells,
                        $row->getAttribute('warehouse_code'),
                        $row->getAttribute('warehouse_name'),
                        $row->getAttribute('location_code'),
                        $row->getAttribute('item_sku'),
                        $row->getAttribute('item_name'),
                        $row->getAttribute('lot_no'),
                        Quantity::normalize((string) $row->getAttribute('quantity')),
                    ];
                })->all(),
            );
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated($paginator, $map);
    }

    /**
     * @return Builder<StockBalance>
     */
    private function balanceQuery(Request $request, User $user): Builder
    {
        $query = StockBalance::query()
            ->join('warehouses', 'warehouses.id', '=', 'stock_balances.warehouse_id')
            ->join('items', 'items.id', '=', 'stock_balances.item_id')
            ->join('lots', 'lots.id', '=', 'stock_balances.lot_id')
            ->select([
                'stock_balances.warehouse_id',
                'warehouses.code as warehouse_code',
                'warehouses.name as warehouse_name',
                'stock_balances.item_id',
                'items.sku as item_sku',
                'items.name as item_name',
                'items.unit as unit',
                'stock_balances.lot_id',
                'lots.lot_no as lot_no',
                'lots.expiry_date as expiry_date',
                DB::raw('SUM(stock_balances.quantity) as quantity'),
                DB::raw('COUNT(DISTINCT stock_balances.location_id) as location_count'),
            ])
            ->groupBy([
                'stock_balances.warehouse_id',
                'warehouses.code',
                'warehouses.name',
                'stock_balances.item_id',
                'items.sku',
                'items.name',
                'items.unit',
                'stock_balances.lot_id',
                'lots.lot_no',
                'lots.expiry_date',
            ])
            ->orderBy('warehouses.code')
            ->orderBy('items.sku')
            ->orderBy('lots.lot_no');

        $this->scopeWarehouse($query, $user, 'stock_balances.warehouse_id');

        if ($request->filled('warehouse_id')) {
            $query->where('stock_balances.warehouse_id', $request->integer('warehouse_id'));
        }

        if ($request->filled('item_id')) {
            $query->where('stock_balances.item_id', $request->integer('item_id'));
        }

        if ($request->filled('category_id')) {
            $query->where('items.category_id', $request->integer('category_id'));
        }

        if ($request->filled('expiry_before')) {
            $query->where('lots.expiry_date', '<=', $request->date('expiry_before')->toDateString());
        }

        if ($request->filled('q')) {
            $keyword = '%'.$request->string('q')->toString().'%';
            $query->where(fn ($sub) => $sub
                ->where('items.sku', 'like', $keyword)
                ->orWhere('items.name', 'like', $keyword));
        }

        if ($request->boolean('hide_zero', true)) {
            $query->havingRaw('SUM(stock_balances.quantity) > 0');
        }

        return $query;
    }

    /**
     * @return Builder<StockTransaction>
     */
    private function movementQuery(Request $request, User $user, DocumentType $type): Builder
    {
        $query = StockTransaction::query()
            ->join('documents', 'documents.id', '=', 'stock_transactions.document_id')
            ->join('warehouses', 'warehouses.id', '=', 'stock_transactions.warehouse_id')
            ->join('items', 'items.id', '=', 'stock_transactions.item_id')
            ->join('lots', 'lots.id', '=', 'stock_transactions.lot_id')
            ->join('locations', 'locations.id', '=', 'stock_transactions.location_id')
            ->where('documents.doc_type', $type->value)
            ->where('documents.status', DocumentStatus::Approved->value)
            ->where('stock_transactions.quantity_change', $type === DocumentType::Inbound ? '>' : '<', 0)
            ->select([
                'stock_transactions.id',
                'stock_transactions.created_at',
                'stock_transactions.warehouse_id',
                'stock_transactions.item_id',
                'stock_transactions.lot_id',
                'documents.doc_no as doc_no',
                'documents.biz_type as biz_type',
                'documents.is_opening as is_opening',
                'warehouses.code as warehouse_code',
                'warehouses.name as warehouse_name',
                'locations.code as location_code',
                'items.sku as item_sku',
                'items.name as item_name',
                'lots.lot_no as lot_no',
                DB::raw('ABS(stock_transactions.quantity_change) as quantity'),
            ])
            ->orderByDesc('stock_transactions.created_at')
            ->orderByDesc('stock_transactions.id');

        $this->scopeWarehouse($query, $user, 'stock_transactions.warehouse_id');

        if ($request->filled('warehouse_id')) {
            $query->where('stock_transactions.warehouse_id', $request->integer('warehouse_id'));
        }

        if ($request->filled('item_id')) {
            $query->where('stock_transactions.item_id', $request->integer('item_id'));
        }

        if ($request->filled('biz_type')) {
            $query->where('documents.biz_type', $request->string('biz_type')->toString());
        }

        if ($request->has('is_opening')) {
            $query->where('documents.is_opening', $request->boolean('is_opening'));
        }

        if ($request->filled('date_from')) {
            $query->where('stock_transactions.created_at', '>=', $request->date('date_from')->startOfDay());
        }

        if ($request->filled('date_to')) {
            $query->where('stock_transactions.created_at', '<=', $request->date('date_to')->endOfDay());
        }

        return $query;
    }

    /**
     * @param  Builder<StockBalance>|Builder<StockTransaction>  $query
     */
    private function scopeWarehouse(Builder $query, User $user, string $column): void
    {
        $allowed = $user->allowedWarehouseIds();

        if ($allowed !== null) {
            $query->whereIn($column, $allowed);
        }
    }
}
