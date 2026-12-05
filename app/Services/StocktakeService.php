<?php

namespace App\Services;

use App\Enums\BusinessType;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\StocktakeScope;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Support\Quantity;
use App\Support\SystemParams;
use App\Support\WarehouseAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 盘点单：创建时按范围抓快照，录入实盘数量，审核后按差异生成并生效盘盈入库单与盘亏出库单。
 *
 * 库存变动仍然只经由 DocumentService → StockService，这里不直接改 stock_balances。
 */
class StocktakeService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly DocumentService $documents,
    ) {}

    /**
     * 创建盘点单并立即抓取快照。
     *
     * 范围创建后不可修改：快照是差异的基准，改范围等于换一张单。
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Document
    {
        $warehouseId = (int) $data['warehouse_id'];

        WarehouseAccess::assert($actor, $warehouseId);

        $warehouse = Warehouse::query()->findOrFail($warehouseId);

        if (! $warehouse->is_active) {
            throw new BusinessRuleException('仓库已停用，不能开单');
        }

        $scope = StocktakeScope::from((string) $data['scope_type']);
        $payload = $this->normalizeScopePayload($scope, $warehouse, $data);
        $movedFrom = $scope === StocktakeScope::Moved ? Carbon::parse((string) $data['moved_from']) : null;
        $movedTo = $scope === StocktakeScope::Moved ? Carbon::parse((string) $data['moved_to']) : null;

        if ($scope === StocktakeScope::Moved && $movedFrom->greaterThan($movedTo)) {
            throw new BusinessRuleException('动碰盘点的开始时间不能晚于结束时间', [
                'moved_from' => ['开始时间不能晚于结束时间'],
            ]);
        }

        $balances = $this->snapshotBalances($warehouse, $scope, $payload, $movedFrom, $movedTo);

        if ($balances->isEmpty()) {
            throw new BusinessRuleException('所选范围内没有库存余额，无法创建盘点单');
        }

        return DB::transaction(function () use ($actor, $warehouse, $scope, $payload, $movedFrom, $movedTo, $balances, $data): Document {
            $document = Document::query()->create([
                'doc_no' => $this->numbers->next(DocumentType::Stocktake),
                'doc_type' => DocumentType::Stocktake,
                'warehouse_id' => $warehouse->getKey(),
                'status' => DocumentStatus::Draft,
                'is_blind' => array_key_exists('is_blind', $data)
                    ? (bool) $data['is_blind']
                    : (bool) SystemParams::get(SystemParams::STOCKTAKE_DEFAULT_BLIND),
                'scope_type' => $scope,
                'scope_payload' => $payload,
                'moved_from' => $movedFrom,
                'moved_to' => $movedTo,
                'remark' => $data['remark'] ?? null,
                'created_by' => $actor->getKey(),
            ]);

            foreach ($balances as $balance) {
                $document->lines()->create([
                    'item_id' => $balance['item_id'],
                    'lot_id' => $balance['lot_id'],
                    'location_id' => $balance['location_id'],
                    'snapshot_quantity' => Quantity::normalize((string) $balance['quantity']),
                ]);
            }

            return $document->load('lines');
        });
    }

    /**
     * 录入实盘数量：草稿进入录入中状态，可以分多次保存。
     *
     * @param  list<array{line_id?: int|string, counted_quantity?: int|float|string}>  $counts
     */
    public function saveCounts(User $actor, Document $document, array $counts): Document
    {
        if ($document->doc_type !== DocumentType::Stocktake) {
            throw new BusinessRuleException('只有盘点单可以录入实盘数量');
        }

        return DB::transaction(function () use ($document, $counts): Document {
            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [DocumentStatus::Draft, DocumentStatus::Counting], true)) {
                throw new BusinessRuleException('只有草稿或录入中的盘点单可以录入实盘数量');
            }

            $lines = $locked->lines()->get()->keyBy('id');
            $errors = [];
            $updates = [];

            foreach ($counts as $index => $count) {
                $lineId = (int) ($count['line_id'] ?? 0);
                $line = $lines->get($lineId);

                if ($line === null) {
                    $errors['counts'][$index]['line_id'][] = '明细行不存在或不属于该盘点单';

                    continue;
                }

                $quantity = (string) ($count['counted_quantity'] ?? '');

                if (! is_numeric($quantity)) {
                    $errors['counts'][$index]['counted_quantity'][] = '实盘数量必须是数字';

                    continue;
                }

                $normalized = Quantity::normalize($quantity);

                if (Quantity::isNegative($normalized)) {
                    $errors['counts'][$index]['counted_quantity'][] = '实盘数量不能为负';

                    continue;
                }

                $updates[$lineId] = $normalized;
            }

            if ($errors !== []) {
                throw new BusinessRuleException('实盘数量录入有误', $errors);
            }

            foreach ($updates as $lineId => $quantity) {
                DocumentLine::query()->whereKey($lineId)->update(['counted_quantity' => $quantity]);
            }

            $locked->update(['status' => DocumentStatus::Counting]);

            return $locked->refresh()->load('lines');
        });
    }

    /**
     * 审核盘点单：按差异生成盘盈入库单与盘亏出库单，并立即生效。
     */
    public function approve(User $actor, Document $document): Document
    {
        if ($document->doc_type !== DocumentType::Stocktake) {
            throw new BusinessRuleException('只有盘点单可以按盘点流程审核');
        }

        return DB::transaction(function () use ($actor, $document): Document {
            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DocumentStatus::Counting) {
                throw new BusinessRuleException('只有录入中的盘点单可以审核');
            }

            $lines = $locked->lines()->orderBy('id')->get();
            $uncounted = $lines->filter(fn (DocumentLine $line): bool => $line->counted_quantity === null)->count();

            if ($uncounted > 0) {
                throw new BusinessRuleException("还有 {$uncounted} 行未录入实盘数量，无法审核");
            }

            $gains = [];
            $losses = [];

            foreach ($lines as $line) {
                $diff = Quantity::sub((string) $line->counted_quantity, (string) $line->snapshot_quantity);

                if (Quantity::isPositive($diff)) {
                    $gains[] = ['line' => $line, 'quantity' => $diff];
                } elseif (Quantity::isNegative($diff)) {
                    $losses[] = ['line' => $line, 'quantity' => Quantity::negate($diff)];
                }
            }

            try {
                if ($gains !== []) {
                    $this->documents->approve($actor, $this->makeAdjustment(
                        $locked,
                        $actor,
                        DocumentType::Inbound,
                        BusinessType::OtherInbound,
                        $gains,
                    ));
                }

                if ($losses !== []) {
                    $this->documents->approve($actor, $this->makeAdjustment(
                        $locked,
                        $actor,
                        DocumentType::Outbound,
                        BusinessType::OtherOutbound,
                        $losses,
                    ));
                }
            } catch (InsufficientStockException $exception) {
                throw new BusinessRuleException(
                    '盘点审核失败：'.$exception->getMessage().'。盘点期间库存已被其它单据扣减，请重新录入实盘数量后再审核',
                );
            }

            $locked->update([
                'status' => DocumentStatus::Approved,
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    /**
     * @param  list<array{line: DocumentLine, quantity: string}>  $adjustments
     */
    private function makeAdjustment(
        Document $stocktake,
        User $actor,
        DocumentType $type,
        BusinessType $bizType,
        array $adjustments,
    ): Document {
        $document = Document::query()->create([
            'doc_no' => $this->numbers->next($type),
            'doc_type' => $type,
            'biz_type' => $bizType,
            'warehouse_id' => $stocktake->warehouse_id,
            'status' => DocumentStatus::Draft,
            'source_document_id' => $stocktake->getKey(),
            'remark' => '由盘点单 '.$stocktake->doc_no.' 生成',
            'created_by' => $actor->getKey(),
        ]);

        foreach ($adjustments as $adjustment) {
            $document->lines()->create([
                'item_id' => $adjustment['line']->item_id,
                'lot_id' => $adjustment['line']->lot_id,
                'location_id' => $adjustment['line']->location_id,
                'quantity' => $adjustment['quantity'],
                'remark' => $adjustment['line']->remark,
            ]);
        }

        return $document->load('lines');
    }

    /**
     * 校验范围里的 id 是否属于该仓库，并整理成落库用的载荷。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function normalizeScopePayload(StocktakeScope $scope, Warehouse $warehouse, array $data): ?array
    {
        $key = $scope->payloadKey();

        if ($key === null) {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', (array) ($data[$key] ?? []))));

        if ($ids === []) {
            throw new BusinessRuleException('请选择盘点范围', [$key => ['至少选择一项']]);
        }

        if ($scope === StocktakeScope::Zone) {
            $found = Zone::query()->where('warehouse_id', $warehouse->getKey())->whereIn('id', $ids)->pluck('id')->all();
        } elseif ($scope === StocktakeScope::Location) {
            $found = Location::query()->where('warehouse_id', $warehouse->getKey())->whereIn('id', $ids)->pluck('id')->all();
        } else {
            $found = Item::query()->whereIn('id', $ids)->pluck('id')->all();
        }

        if (count($found) !== count($ids)) {
            throw new BusinessRuleException('盘点范围包含无效的选项', [$key => ['存在不属于该仓库或已删除的选项']]);
        }

        return [$key => $ids];
    }

    /**
     * 抓取范围内的库存余额快照。
     *
     * @param  array<string, mixed>|null  $payload
     * @return Collection<int, array{location_id: int, item_id: int, lot_id: int, quantity: string}>
     */
    private function snapshotBalances(
        Warehouse $warehouse,
        StocktakeScope $scope,
        ?array $payload,
        ?Carbon $movedFrom,
        ?Carbon $movedTo,
    ): Collection {
        $query = StockBalance::query()
            ->where('warehouse_id', $warehouse->getKey())
            ->select(['location_id', 'item_id', 'lot_id', 'quantity'])
            ->orderBy('location_id')
            ->orderBy('item_id')
            ->orderBy('lot_id');

        if ($scope === StocktakeScope::Zone) {
            $locationIds = Location::query()
                ->where('warehouse_id', $warehouse->getKey())
                ->whereIn('zone_id', $payload['zone_ids'] ?? [])
                ->pluck('id');

            $query->whereIn('location_id', $locationIds);
        } elseif ($scope === StocktakeScope::Location) {
            $query->whereIn('location_id', $payload['location_ids'] ?? []);
        } elseif ($scope === StocktakeScope::Item) {
            $query->whereIn('item_id', $payload['item_ids'] ?? []);
        }

        $balances = $query->get();

        if ($scope !== StocktakeScope::Moved) {
            return $balances->map(fn (StockBalance $balance): array => [
                'location_id' => (int) $balance->location_id,
                'item_id' => (int) $balance->item_id,
                'lot_id' => (int) $balance->lot_id,
                'quantity' => (string) $balance->quantity,
            ])->values();
        }

        // 动碰盘点：只取时间段内发生过变动的四元组，数量取当前余额。
        $movedKeys = StockTransaction::query()
            ->where('warehouse_id', $warehouse->getKey())
            ->whereBetween('created_at', [$movedFrom, $movedTo])
            ->distinct()
            ->get(['location_id', 'item_id', 'lot_id'])
            ->map(fn (StockTransaction $row): string => $row->location_id.':'.$row->item_id.':'.$row->lot_id)
            ->all();

        return $balances
            ->filter(fn (StockBalance $balance): bool => in_array(
                $balance->location_id.':'.$balance->item_id.':'.$balance->lot_id,
                $movedKeys,
                true,
            ))
            ->map(fn (StockBalance $balance): array => [
                'location_id' => (int) $balance->location_id,
                'item_id' => (int) $balance->item_id,
                'lot_id' => (int) $balance->lot_id,
                'quantity' => (string) $balance->quantity,
            ])
            ->values();
    }
}
