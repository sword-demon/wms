<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentLineResource;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InTransitController extends Controller
{
    use ApiHelpers;

    /**
     * 在途库存：调拨出库单已审核、调拨入库单尚未审核的部分。
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);

        $query = Document::query()
            ->ofType(DocumentType::Transfer)
            ->where('status', DocumentStatus::Approved->value)
            ->whereHas('generatedDocuments', fn ($sub) => $sub
                ->where('doc_type', DocumentType::Outbound->value)
                ->where('status', DocumentStatus::Approved->value))
            ->whereHas('generatedDocuments', fn ($sub) => $sub
                ->where('doc_type', DocumentType::Inbound->value)
                ->where('status', DocumentStatus::Draft->value))
            ->with(['warehouse', 'targetWarehouse', 'generatedDocuments'])
            ->orderByDesc('approved_at')
            ->orderByDesc('id');

        $allowed = $user->allowedWarehouseIds();

        if ($allowed !== null) {
            $query->where(fn ($sub) => $sub
                ->whereIn('warehouse_id', $allowed)
                ->orWhereIn('target_warehouse_id', $allowed));
        }

        if ($request->filled('warehouse_id')) {
            $warehouseId = $request->integer('warehouse_id');
            WarehouseAccess::assert($user, $warehouseId);
            $query->where(fn ($sub) => $sub
                ->where('warehouse_id', $warehouseId)
                ->orWhere('target_warehouse_id', $warehouseId));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated($paginator, function (Document $transfer) use ($request): array {
            $outbound = $transfer->generatedDocuments->first(fn (Document $child): bool => $child->doc_type === DocumentType::Outbound);
            $inbound = $transfer->generatedDocuments->first(fn (Document $child): bool => $child->doc_type === DocumentType::Inbound);

            $lines = $outbound === null
                ? []
                : DocumentLine::query()
                    ->with(['item', 'lot', 'location'])
                    ->where('document_id', $outbound->id)
                    ->orderBy('id')
                    ->get()
                    ->map(fn (DocumentLine $line): array => DocumentLineResource::make($line)->resolve($request))
                    ->all();

            return [
                'transfer_id' => $transfer->id,
                'transfer_no' => $transfer->doc_no,
                'source_warehouse' => ['id' => $transfer->warehouse->id, 'code' => $transfer->warehouse->code, 'name' => $transfer->warehouse->name],
                'target_warehouse' => $transfer->targetWarehouse === null ? null : [
                    'id' => $transfer->targetWarehouse->id,
                    'code' => $transfer->targetWarehouse->code,
                    'name' => $transfer->targetWarehouse->name,
                ],
                'outbound_doc_no' => $outbound?->doc_no,
                'inbound_doc_no' => $inbound?->doc_no,
                'approved_at' => $transfer->approved_at?->toIso8601String(),
                'lines' => $lines,
            ];
        });
    }
}
