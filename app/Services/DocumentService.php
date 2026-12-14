<?php

namespace App\Services;

use App\Enums\BusinessType;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\StrategyType;
use App\Exceptions\BusinessRuleException;
use App\Models\CustomStrategyVersion;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\RecommendationDecision;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 单据的创建、修改、审核与作废。
 *
 * 库存变动全部委托给 StockService，这里不直接改 stock_balances。
 */
class DocumentService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly DocumentNumberService $numbers,
        private readonly StockReservationService $reservations,
        private readonly InboundTaskService $inboundTasks,
        private readonly OutboundTaskService $outboundTasks,
        private readonly CustomStrategyService $strategies,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Document
    {
        $type = DocumentType::from((string) $data['doc_type']);

        $this->assertWarehouseAccess($actor, $type, $data);

        return DB::transaction(function () use ($actor, $data, $type): Document {
            $warehouse = $this->resolveWarehouse((int) $data['warehouse_id']);
            $targetWarehouse = $type === DocumentType::Transfer
                ? $this->resolveTargetWarehouse($warehouse, (int) $data['target_warehouse_id'])
                : null;

            $document = Document::query()->create([
                'doc_no' => $this->numbers->next($type),
                'doc_type' => $type,
                'biz_type' => $this->resolveBizType($type, $data['biz_type'] ?? null),
                'warehouse_id' => $warehouse->getKey(),
                'target_warehouse_id' => $targetWarehouse?->getKey(),
                'partner_id' => $data['partner_id'] ?? null,
                'status' => DocumentStatus::Draft,
                'is_opening' => (bool) ($data['is_opening'] ?? false),
                'remark' => $data['remark'] ?? null,
                'created_by' => $actor->getKey(),
            ]);

            foreach ($this->prepareLines($type, $warehouse, $targetWarehouse, $data['lines']) as $index => $line) {
                $createdLine = $document->lines()->create($line);
                $this->recordRecommendationDecision($actor, $document, $createdLine, $data['lines'][$index]['recommendation_decision'] ?? null);
            }

            return $document->load('lines');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Document $document, array $data): Document
    {
        if ($document->doc_type === DocumentType::Stocktake) {
            throw new BusinessRuleException('盘点单的范围不能修改，实盘数量请通过录入接口保存');
        }

        if (! $document->isEditable()) {
            throw new BusinessRuleException('只有草稿状态的单据可以修改');
        }

        $type = $document->doc_type;
        $this->assertWarehouseAccess($actor, $type, $data);

        return DB::transaction(function () use ($actor, $document, $data, $type): Document {
            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isEditable()) {
                throw new BusinessRuleException('只有草稿状态的单据可以修改');
            }

            if ($type === DocumentType::Outbound) {
                $this->reservations->resolveForDocument($locked->getKey(), 'released');
                $this->outboundTasks->cancelForDocument($locked->getKey(), $actor, 'source_document_updated');
            }

            $warehouse = $this->resolveWarehouse((int) $data['warehouse_id']);
            $targetWarehouse = $type === DocumentType::Transfer
                ? $this->resolveTargetWarehouse($warehouse, (int) $data['target_warehouse_id'])
                : null;

            $locked->update([
                'biz_type' => $this->resolveBizType($type, $data['biz_type'] ?? null),
                'warehouse_id' => $warehouse->getKey(),
                'target_warehouse_id' => $targetWarehouse?->getKey(),
                'partner_id' => $data['partner_id'] ?? null,
                'remark' => $data['remark'] ?? null,
            ]);

            $locked->lines()->delete();

            foreach ($this->prepareLines($type, $warehouse, $targetWarehouse, $data['lines']) as $index => $line) {
                $createdLine = $locked->lines()->create($line);
                $this->recordRecommendationDecision($actor, $locked, $createdLine, $data['lines'][$index]['recommendation_decision'] ?? null);
            }

            return $locked->load('lines');
        });
    }

    /** @param array<string, mixed>|null $decision */
    private function recordRecommendationDecision(User $actor, Document $document, DocumentLine $line, ?array $decision): void
    {
        if ($decision === null) {
            return;
        }

        $strategyVersionId = isset($decision['strategy_version_id'])
            ? (int) $decision['strategy_version_id']
            : $this->strategies->latestPublishedId(StrategyType::Recommendation);

        if ($strategyVersionId !== null) {
            $version = CustomStrategyVersion::query()->find($strategyVersionId);

            if (! $version instanceof CustomStrategyVersion
                || $version->strategy_type !== StrategyType::Recommendation) {
                throw new BusinessRuleException('推荐决策引用的策略版本无效');
            }
        }

        RecommendationDecision::query()->create([
            'document_id' => $document->getKey(),
            'document_line_id' => $line->getKey(),
            'actor_id' => $actor->getKey(),
            'recommendation_type' => $decision['type'],
            'strategy_version_id' => $strategyVersionId,
            'recommended' => $decision['recommended'],
            'selected' => $decision['selected'],
            'override_reason' => $decision['override_reason'] ?? null,
            'created_at' => now(),
        ]);
    }

    /**
     * 审核：按单据类型写入或扣减库存，并生成调拨子单据。
     */
    public function approve(User $actor, Document $document, bool $fromPicking = false): Document
    {
        return DB::transaction(function () use ($actor, $document, $fromPicking): Document {
            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DocumentStatus::Draft) {
                throw new BusinessRuleException('只有草稿状态的单据可以审核');
            }

            $lines = $locked->lines()->orderBy('id')->get();

            if ($lines->isEmpty()) {
                throw new BusinessRuleException('单据没有明细行，无法审核');
            }

            $this->assertLinesBelongToWarehouse($locked, $lines);

            if ($locked->doc_type === DocumentType::Outbound
                && ! $fromPicking
                && $this->outboundTasks->hasOpenTasksForDocument($locked->getKey())) {
                throw new BusinessRuleException('该出库单已生成出库任务，请通过拣货复核与发货流程审核');
            }

            if ($locked->doc_type === DocumentType::Outbound) {
                $this->reservations->resolveForDocument($locked->getKey(), 'consumed');

                if (! $fromPicking) {
                    $this->outboundTasks->cancelForDocument($locked->getKey(), $actor, 'source_document_approved');
                }
            }

            match ($locked->doc_type) {
                DocumentType::Inbound => $this->applyInbound($locked, $lines, $actor),
                DocumentType::Outbound => $this->applyOutbound($locked, $lines, $actor),
                DocumentType::Move => $this->applyMove($locked, $lines, $actor),
                DocumentType::Transfer => $this->generateTransferDocuments($locked, $lines, $actor),
                DocumentType::Stocktake => throw new BusinessRuleException('盘点单请通过盘点审核接口审核'),
            };

            $locked->update([
                'status' => DocumentStatus::Approved,
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    /**
     * 作废：已审核的单据用反向流水冲回库存；草稿直接作废。
     */
    public function void(User $actor, Document $document): Document
    {
        return DB::transaction(function () use ($actor, $document): Document {
            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === DocumentStatus::Voided) {
                throw new BusinessRuleException('单据已作废');
            }

            if ($locked->status === DocumentStatus::Counting) {
                throw new BusinessRuleException('录入中的盘点单不能作废');
            }

            if ($locked->doc_type === DocumentType::Stocktake && $locked->status === DocumentStatus::Approved) {
                throw new BusinessRuleException('已审核的盘点单不允许作废，请作废它生成的入库单或出库单');
            }

            $this->assertNotTransferChild($locked);

            if ($locked->doc_type === DocumentType::Transfer) {
                $this->voidTransfer($locked, $actor);

                return $locked->refresh();
            }

            if ($locked->status === DocumentStatus::Approved) {
                $this->reverseStock($locked, $actor);
            }

            if ($locked->doc_type === DocumentType::Outbound) {
                $this->reservations->resolveForDocument($locked->getKey(), 'released');
                $this->outboundTasks->cancelForDocument($locked->getKey(), $actor, 'source_document_voided');
            }

            $locked->update([
                'status' => DocumentStatus::Voided,
                'voided_by' => $actor->getKey(),
                'voided_at' => now(),
            ]);

            if ($locked->doc_type === DocumentType::Inbound) {
                $this->inboundTasks->cancelForSourceDocument(
                    $locked->getKey(),
                    $actor,
                    'source_document_voided',
                );
            }

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertWarehouseAccess(User $actor, DocumentType $type, array $data): void
    {
        WarehouseAccess::assert($actor, (int) $data['warehouse_id']);

        if ($type === DocumentType::Transfer) {
            WarehouseAccess::assert($actor, (int) $data['target_warehouse_id']);
        }
    }

    private function resolveWarehouse(int $warehouseId): Warehouse
    {
        $warehouse = Warehouse::query()->findOrFail($warehouseId);

        if (! $warehouse->is_active) {
            throw new BusinessRuleException('仓库已停用，不能开单');
        }

        return $warehouse;
    }

    private function resolveTargetWarehouse(Warehouse $source, int $targetId): Warehouse
    {
        if ($source->getKey() === $targetId) {
            throw new BusinessRuleException('调拨的目标仓库不能与来源仓库相同');
        }

        return $this->resolveWarehouse($targetId);
    }

    private function resolveBizType(DocumentType $type, mixed $bizType): ?BusinessType
    {
        if ($type === DocumentType::Move || $type === DocumentType::Transfer || $type === DocumentType::Stocktake) {
            return null;
        }

        if ($bizType === null) {
            throw new BusinessRuleException('入库单与出库单必须指定业务类型');
        }

        $resolved = BusinessType::from((string) $bizType);

        if ($resolved->documentType() !== $type) {
            throw new BusinessRuleException('业务类型与单据类型不匹配');
        }

        return $resolved;
    }

    /**
     * 校验明细行并把批号解析成 lot_id。
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function prepareLines(DocumentType $type, Warehouse $warehouse, ?Warehouse $targetWarehouse, array $lines): array
    {
        if ($lines === []) {
            throw new BusinessRuleException('单据至少需要一行明细');
        }

        $prepared = [];

        foreach ($lines as $index => $line) {
            $errors = [];
            $item = Item::query()->whereKey((int) ($line['item_id'] ?? 0))->first();

            if ($item === null) {
                throw new BusinessRuleException("第 {$index} 行商品不存在");
            }

            if (! $item->is_active) {
                $errors['lines'][$index]['item_id'][] = '商品已停用';
            }

            $location = $this->resolveLocation($warehouse, (int) $line['location_id'], $index, 'location_id', $errors);
            $toLocation = null;

            if ($type === DocumentType::Move || $type === DocumentType::Transfer) {
                $toWarehouse = $type === DocumentType::Transfer ? $targetWarehouse : $warehouse;
                $toLocation = $this->resolveLocation($toWarehouse, (int) $line['to_location_id'], $index, 'to_location_id', $errors);

                if ($toLocation !== null && $location !== null && $toLocation->getKey() === $location->getKey()) {
                    $errors['lines'][$index]['to_location_id'][] = '目标库位不能与来源库位相同';
                }
            }

            $quantity = Quantity::normalize($line['quantity'] ?? '0');

            if (! Quantity::isPositive($quantity)) {
                $errors['lines'][$index]['quantity'][] = '数量必须大于 0';
            }

            $lotId = $this->resolveLotId($type, $item, $line, $index, $errors);

            if ($errors !== []) {
                throw new BusinessRuleException('单据明细有误', $errors);
            }

            $prepared[] = [
                'item_id' => $item->getKey(),
                'lot_id' => $lotId,
                'location_id' => $location->getKey(),
                'to_location_id' => $toLocation?->getKey(),
                'quantity' => $quantity,
                'remark' => $line['remark'] ?? null,
            ];
        }

        return $prepared;
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    private function resolveLocation(Warehouse $warehouse, int $locationId, int $index, string $field, array &$errors): ?Location
    {
        $location = Location::query()->find($locationId);

        if ($location === null || $location->warehouse_id !== $warehouse->getKey()) {
            $errors['lines'][$index][$field][] = '库位不属于所选仓库';

            return null;
        }

        if (! $location->is_active) {
            $errors['lines'][$index][$field][] = '库位已停用';
        }

        return $location;
    }

    /**
     * 入库按批号人工录入并复用已有批次；出库、移库、调拨必须指定已有批次。
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $errors
     */
    private function resolveLotId(DocumentType $type, Item $item, array $line, int $index, array &$errors): ?int
    {
        if ($type === DocumentType::Inbound) {
            $lotNo = trim((string) ($line['lot_no'] ?? ''));

            if ($lotNo === '') {
                $errors['lines'][$index]['lot_no'][] = '入库必须填写批号';

                return null;
            }

            if ($item->is_expiry_managed && empty($line['expiry_date'])) {
                $errors['lines'][$index]['expiry_date'][] = '该商品启用效期管理，必须填写有效期';
            }

            $lot = Lot::query()->firstOrCreate(
                ['item_id' => $item->getKey(), 'lot_no' => $lotNo],
                [
                    'production_date' => $line['production_date'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                ],
            );

            // 同商品同批号复用：只补齐原本缺失的日期，不覆盖已有值。
            $patch = [];

            if ($lot->production_date === null && ! empty($line['production_date'])) {
                $patch['production_date'] = $line['production_date'];
            }

            if ($lot->expiry_date === null && ! empty($line['expiry_date'])) {
                $patch['expiry_date'] = $line['expiry_date'];
            }

            if ($patch !== []) {
                $lot->update($patch);
            }

            return $lot->getKey();
        }

        $lot = Lot::query()->whereKey((int) ($line['lot_id'] ?? 0))->first();

        if ($lot === null || $lot->item_id !== $item->getKey()) {
            $errors['lines'][$index]['lot_id'][] = '批次不存在或不属于该商品';

            return null;
        }

        return $lot->getKey();
    }

    /**
     * @param  Collection<int, DocumentLine>  $lines
     */
    private function assertLinesBelongToWarehouse(Document $document, Collection $lines): void
    {
        foreach ($lines as $line) {
            $location = Location::query()->find($line->location_id);

            if ($location === null || $location->warehouse_id !== $document->warehouse_id) {
                throw new BusinessRuleException('单据明细的库位与仓库不一致，请重新编辑单据');
            }

            if ($line->to_location_id !== null) {
                $toLocation = Location::query()->find($line->to_location_id);
                $expectedWarehouse = $document->doc_type === DocumentType::Transfer
                    ? $document->target_warehouse_id
                    : $document->warehouse_id;

                if ($toLocation === null || $toLocation->warehouse_id !== $expectedWarehouse) {
                    throw new BusinessRuleException('单据明细的目标库位与仓库不一致，请重新编辑单据');
                }
            }
        }
    }

    /**
     * @param  Collection<int, DocumentLine>  $lines
     */
    private function applyInbound(Document $document, Collection $lines, User $actor): void
    {
        foreach ($lines as $line) {
            $this->stock->change(
                $document->warehouse_id,
                $line->location_id,
                $line->item_id,
                $line->lot_id,
                Quantity::normalize((string) $line->quantity),
                $document->getKey(),
                $line->getKey(),
                $actor->getKey(),
            );
        }
    }

    /**
     * @param  Collection<int, DocumentLine>  $lines
     */
    private function applyOutbound(Document $document, Collection $lines, User $actor): void
    {
        foreach ($lines as $line) {
            $this->stock->change(
                $document->warehouse_id,
                $line->location_id,
                $line->item_id,
                $line->lot_id,
                Quantity::negate((string) $line->quantity),
                $document->getKey(),
                $line->getKey(),
                $actor->getKey(),
            );
        }
    }

    /**
     * @param  Collection<int, DocumentLine>  $lines
     */
    private function applyMove(Document $document, Collection $lines, User $actor): void
    {
        foreach ($lines as $line) {
            $quantity = Quantity::normalize((string) $line->quantity);

            $this->stock->change(
                $document->warehouse_id,
                $line->location_id,
                $line->item_id,
                $line->lot_id,
                Quantity::negate($quantity),
                $document->getKey(),
                $line->getKey(),
                $actor->getKey(),
            );

            $this->stock->change(
                $document->warehouse_id,
                (int) $line->to_location_id,
                $line->item_id,
                $line->lot_id,
                $quantity,
                $document->getKey(),
                $line->getKey(),
                $actor->getKey(),
            );
        }
    }

    /**
     * 调拨单审核后生成调拨出库单与调拨入库单，两张单据各自审核。
     *
     * @param  Collection<int, DocumentLine>  $lines
     */
    private function generateTransferDocuments(Document $transfer, Collection $lines, User $actor): void
    {
        $outbound = Document::query()->create([
            'doc_no' => $this->numbers->next(DocumentType::Outbound),
            'doc_type' => DocumentType::Outbound,
            'biz_type' => BusinessType::TransferOutbound,
            'warehouse_id' => $transfer->warehouse_id,
            'status' => DocumentStatus::Draft,
            'source_document_id' => $transfer->getKey(),
            'remark' => '由调拨单 '.$transfer->doc_no.' 生成',
            'created_by' => $actor->getKey(),
        ]);

        $inbound = Document::query()->create([
            'doc_no' => $this->numbers->next(DocumentType::Inbound),
            'doc_type' => DocumentType::Inbound,
            'biz_type' => BusinessType::TransferInbound,
            'warehouse_id' => $transfer->target_warehouse_id,
            'status' => DocumentStatus::Draft,
            'source_document_id' => $transfer->getKey(),
            'remark' => '由调拨单 '.$transfer->doc_no.' 生成',
            'created_by' => $actor->getKey(),
        ]);

        foreach ($lines as $line) {
            $outbound->lines()->create([
                'item_id' => $line->item_id,
                'lot_id' => $line->lot_id,
                'location_id' => $line->location_id,
                'quantity' => $line->quantity,
                'remark' => $line->remark,
            ]);

            $inbound->lines()->create([
                'item_id' => $line->item_id,
                'lot_id' => $line->lot_id,
                'location_id' => $line->to_location_id,
                'quantity' => $line->quantity,
                'remark' => $line->remark,
            ]);
        }
    }

    private function reverseStock(Document $document, User $actor): void
    {
        $lines = $document->lines()->orderBy('id')->get();

        foreach ($lines as $line) {
            $quantity = Quantity::normalize((string) $line->quantity);

            match ($document->doc_type) {
                DocumentType::Inbound => $this->stock->change(
                    $document->warehouse_id,
                    $line->location_id,
                    $line->item_id,
                    $line->lot_id,
                    Quantity::negate($quantity),
                    $document->getKey(),
                    $line->getKey(),
                    $actor->getKey(),
                ),
                DocumentType::Outbound => $this->stock->change(
                    $document->warehouse_id,
                    $line->location_id,
                    $line->item_id,
                    $line->lot_id,
                    $quantity,
                    $document->getKey(),
                    $line->getKey(),
                    $actor->getKey(),
                ),
                DocumentType::Move => $this->reverseMoveLine($document, $line, $quantity, $actor),
                default => throw new BusinessRuleException('该单据类型不支持作废冲回'),
            };
        }
    }

    private function reverseMoveLine(Document $document, DocumentLine $line, string $quantity, User $actor): void
    {
        $this->stock->change(
            $document->warehouse_id,
            (int) $line->to_location_id,
            $line->item_id,
            $line->lot_id,
            Quantity::negate($quantity),
            $document->getKey(),
            $line->getKey(),
            $actor->getKey(),
        );

        $this->stock->change(
            $document->warehouse_id,
            $line->location_id,
            $line->item_id,
            $line->lot_id,
            $quantity,
            $document->getKey(),
            $line->getKey(),
            $actor->getKey(),
        );
    }

    private function assertNotTransferChild(Document $document): void
    {
        if ($document->source_document_id === null) {
            return;
        }

        $source = Document::query()->find($document->source_document_id);

        if ($source !== null && $source->doc_type === DocumentType::Transfer) {
            throw new BusinessRuleException('该单据由调拨单生成，请作废对应的调拨单');
        }
    }

    private function voidTransfer(Document $transfer, User $actor): void
    {
        $children = $transfer->generatedDocuments()->lockForUpdate()->get();

        foreach ($children as $child) {
            if ($child->status === DocumentStatus::Approved) {
                throw new BusinessRuleException('调拨出库单或入库单已审核，库存已在途或已入账，不能作废调拨单');
            }

            if ($child->status === DocumentStatus::Draft) {
                $child->update([
                    'status' => DocumentStatus::Voided,
                    'voided_by' => $actor->getKey(),
                    'voided_at' => now(),
                ]);
            }
        }

        $transfer->update([
            'status' => DocumentStatus::Voided,
            'voided_by' => $actor->getKey(),
            'voided_at' => now(),
        ]);
    }
}
