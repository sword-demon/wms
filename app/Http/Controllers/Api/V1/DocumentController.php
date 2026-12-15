<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentType;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreDocumentRequest;
use App\Http\Requests\Api\V1\UpdateDocumentRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentService;
use App\Support\ApiResponse;
use App\Support\DocumentPermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocumentController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'warehouse',
        'targetWarehouse',
        'partner',
        'creator',
        'approver',
        'voider',
        'sourceDocument',
        'generatedDocuments',
        'recommendationDecisions',
    ];

    private const LINE_RELATIONS = ['lines.item', 'lines.lot', 'lines.location', 'lines.toLocation', 'lines.reservations'];

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $viewable = DocumentPermissions::viewableTypes($user);

        if ($viewable === []) {
            throw new AuthorizationException('没有权限查看单据');
        }

        $types = $viewable;

        if ($request->filled('doc_type')) {
            $type = DocumentType::from($request->string('doc_type')->toString());

            if (! in_array($type, $viewable, true)) {
                throw new AuthorizationException('没有权限查看该类型的单据');
            }

            $types = [$type];
        }

        $query = Document::query()
            ->with(self::RELATIONS)
            ->whereIn('doc_type', array_map(static fn (DocumentType $type): string => $type->value, $types))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->scopeWarehouses($query, $user);

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->integer('warehouse_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('biz_type')) {
            $query->where('biz_type', $request->string('biz_type')->toString());
        }

        if ($request->filled('partner_id')) {
            $query->where('partner_id', $request->integer('partner_id'));
        }

        if ($request->has('is_opening')) {
            $query->where('is_opening', $request->boolean('is_opening'));
        }

        if ($request->filled('q')) {
            $query->where('doc_no', 'like', '%'.$request->string('q')->toString().'%');
        }

        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $request->date('date_from')->startOfDay());
        }

        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', $request->date('date_to')->endOfDay());
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (Document $document): array => DocumentResource::make($document)->resolve($request),
        );
    }

    public function store(StoreDocumentRequest $request, DocumentService $service): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validated();

        DocumentPermissions::assert($user, DocumentType::from($data['doc_type']), 'create');

        $document = $service->create($user, $data);

        $this->audit($request, 'document.'.$document->doc_type->value.'.create', $document, [
            'doc_no' => $document->doc_no,
            'lines' => $document->lines->count(),
        ]);

        return ApiResponse::success(
            ['document' => $this->resource($document, $request)],
            '单据已创建',
            201,
        );
    }

    public function show(Request $request, Document $document): JsonResponse
    {
        $user = $this->user($request);

        DocumentPermissions::assert($user, $document->doc_type, 'view');
        $this->assertWarehouseAccess($user, $document);

        return ApiResponse::success(['document' => $this->resource($document, $request)]);
    }

    public function update(UpdateDocumentRequest $request, Document $document, DocumentService $service): JsonResponse
    {
        $user = $this->user($request);

        DocumentPermissions::assert($user, $document->doc_type, 'update');
        $this->assertWarehouseAccess($user, $document);

        $updated = $service->update($user, $document, $request->validated());

        $this->audit($request, 'document.'.$document->doc_type->value.'.update', $document, [
            'doc_no' => $document->doc_no,
            'lines' => $updated->lines->count(),
        ]);

        return ApiResponse::success(
            ['document' => $this->resource($updated, $request)],
            '单据已更新',
        );
    }

    public function approve(Request $request, Document $document, DocumentService $service): JsonResponse
    {
        $user = $this->user($request);

        DocumentPermissions::assert($user, $document->doc_type, 'approve');
        $this->assertWarehouseAccess($user, $document);

        $approved = $service->approve($user, $document);

        $this->audit($request, 'document.'.$document->doc_type->value.'.approve', $document, [
            'doc_no' => $document->doc_no,
        ]);

        return ApiResponse::success(
            ['document' => $this->resource($approved, $request)],
            '单据已审核',
        );
    }

    public function void(Request $request, Document $document, DocumentService $service): JsonResponse
    {
        $user = $this->user($request);

        DocumentPermissions::assert($user, $document->doc_type, 'void');
        $this->assertWarehouseAccess($user, $document);

        $voided = $service->void($user, $document);

        $this->audit($request, 'document.'.$document->doc_type->value.'.void', $document, [
            'doc_no' => $document->doc_no,
        ]);

        return ApiResponse::success(
            ['document' => $this->resource($voided, $request)],
            '单据已作废',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resource(Document $document, Request $request): array
    {
        return DocumentResource::make($document->load([...self::RELATIONS, ...self::LINE_RELATIONS]))->resolve($request);
    }

    /**
     * @param  Builder<Document>  $query
     */
    private function scopeWarehouses($query, User $user): void
    {
        $allowed = $user->allowedWarehouseIds();

        if ($allowed === null) {
            return;
        }

        $query->where(fn ($sub) => $sub
            ->whereIn('warehouse_id', $allowed)
            ->orWhereIn('target_warehouse_id', $allowed));
    }

    private function assertWarehouseAccess(User $user, Document $document): void
    {
        $allowed = $user->allowedWarehouseIds();

        if ($allowed === null) {
            return;
        }

        if (in_array($document->warehouse_id, $allowed, true)) {
            return;
        }

        if ($document->target_warehouse_id !== null && in_array($document->target_warehouse_id, $allowed, true)) {
            return;
        }

        throw new AuthorizationException('没有该仓库的操作权限');
    }
}
