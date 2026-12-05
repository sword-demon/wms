<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OpeningImportRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Services\OpeningStockService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class OpeningImportController extends Controller
{
    use ApiHelpers;

    /**
     * 导入期初库存：按仓库生成期初入库单并立即审核生效。
     */
    public function store(OpeningImportRequest $request, OpeningStockService $service): JsonResponse
    {
        $documents = $service->import($this->user($request), $request->validated('rows'));

        $this->audit($request, 'opening.import', null, [
            'rows' => count($request->validated('rows')),
            'documents' => array_map(fn (Document $document): string => $document->doc_no, $documents),
        ]);

        return ApiResponse::success([
            'documents' => array_map(
                fn (Document $document): array => DocumentResource::make(
                    $document->load(['warehouse', 'lines.item', 'lines.lot', 'lines.location']),
                )->resolve($request),
                $documents,
            ),
        ], '期初库存已导入并生效', 201);
    }
}
