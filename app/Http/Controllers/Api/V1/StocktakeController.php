<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreStocktakeRequest;
use App\Http\Requests\Api\V1\UpdateStocktakeCountsRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Services\StocktakeService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StocktakeController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'warehouse',
        'creator',
        'approver',
        'voider',
        'sourceDocument',
        'generatedDocuments',
        'lines.item',
        'lines.lot',
        'lines.location',
    ];

    /**
     * 新建盘点单：按范围抓取库存快照。
     */
    public function store(StoreStocktakeRequest $request, StocktakeService $service): JsonResponse
    {
        $document = $service->create($this->user($request), $request->validated());

        $this->audit($request, 'document.stocktake.create', $document, [
            'doc_no' => $document->doc_no,
            'scope_type' => $document->scope_type?->value,
            'lines' => $document->lines->count(),
            'is_blind' => $document->is_blind,
        ]);

        return ApiResponse::success(
            ['document' => $this->resource($document, $request)],
            '盘点单已创建，快照已生成',
            201,
        );
    }

    /**
     * 录入实盘数量：可分多次保存，保存后进入录入中状态。
     */
    public function counts(UpdateStocktakeCountsRequest $request, Document $document, StocktakeService $service): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $document->warehouse_id);

        $counts = $request->validated('counts');
        $updated = $service->saveCounts($this->user($request), $document, $counts);

        $this->audit($request, 'document.stocktake.count', $document, [
            'doc_no' => $document->doc_no,
            'lines' => count($counts),
        ]);

        return ApiResponse::success(
            ['document' => $this->resource($updated, $request)],
            '实盘数量已保存',
        );
    }

    /**
     * 审核盘点单：按差异生成并生效盘盈入库单与盘亏出库单。
     */
    public function approve(Request $request, Document $document, StocktakeService $service): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $document->warehouse_id);

        $approved = $service->approve($this->user($request), $document);

        $this->audit($request, 'document.stocktake.approve', $document, [
            'doc_no' => $document->doc_no,
            'generated_documents' => $approved->generatedDocuments()->pluck('doc_no')->all(),
        ]);

        return ApiResponse::success(
            ['document' => $this->resource($approved, $request)],
            '盘点单已审核',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resource(Document $document, Request $request): array
    {
        return DocumentResource::make($document->load(self::RELATIONS))->resolve($request);
    }
}
