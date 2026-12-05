<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentType;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTransferRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentService;
use App\Support\ApiResponse;
use App\Support\DocumentPermissions;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransferController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'warehouse',
        'targetWarehouse',
        'creator',
        'approver',
        'voider',
        'generatedDocuments',
        'lines.item',
        'lines.lot',
        'lines.location',
        'lines.toLocation',
    ];

    public function store(StoreTransferRequest $request, DocumentService $service): JsonResponse
    {
        $user = $this->user($request);

        DocumentPermissions::assert($user, DocumentType::Transfer, 'create');

        $document = $service->create($user, [
            ...$request->validated(),
            'doc_type' => DocumentType::Transfer->value,
        ]);

        $this->audit($request, 'document.transfer.create', $document, [
            'doc_no' => $document->doc_no,
            'lines' => $document->lines->count(),
        ]);

        return ApiResponse::success(
            ['document' => DocumentResource::make($document->load(self::RELATIONS))->resolve($request)],
            '调拨单已创建',
            201,
        );
    }

    public function approve(Request $request, Document $document, DocumentService $service): JsonResponse
    {
        $user = $this->user($request);
        $transfer = $this->transfer($document, $user);

        DocumentPermissions::assert($user, DocumentType::Transfer, 'approve');

        $approved = $service->approve($user, $transfer);

        $this->audit($request, 'document.transfer.approve', $transfer, ['doc_no' => $transfer->doc_no]);

        return ApiResponse::success(
            ['document' => DocumentResource::make($approved->load(self::RELATIONS))->resolve($request)],
            '调拨单已审核，已生成调拨出库单与调拨入库单',
        );
    }

    public function void(Request $request, Document $document, DocumentService $service): JsonResponse
    {
        $user = $this->user($request);
        $transfer = $this->transfer($document, $user);

        DocumentPermissions::assert($user, DocumentType::Transfer, 'void');

        $voided = $service->void($user, $transfer);

        $this->audit($request, 'document.transfer.void', $transfer, ['doc_no' => $transfer->doc_no]);

        return ApiResponse::success(
            ['document' => DocumentResource::make($voided->load(self::RELATIONS))->resolve($request)],
            '调拨单已作废',
        );
    }

    private function transfer(Document $document, User $user): Document
    {
        if ($document->doc_type !== DocumentType::Transfer) {
            throw new BusinessRuleException('该单据不是调拨单');
        }

        WarehouseAccess::assert($user, $document->warehouse_id);

        if ($document->target_warehouse_id !== null) {
            WarehouseAccess::assert($user, $document->target_warehouse_id);
        }

        if (! $user->hasPermission(DocumentPermissions::code(DocumentType::Transfer, 'view'))) {
            throw new AuthorizationException('没有权限查看调拨单');
        }

        return $document;
    }
}
