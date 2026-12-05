import type { DocumentStatus, DocumentType } from '../api/types';
import { PERMISSION_PREFIX } from './permissions';

export interface BizTypeOption {
    value: string;
    label: string;
}

export interface DocumentTypeConfig {
    /** 单据类型，对应后端 doc_type。 */
    docType: DocumentType;
    /** 单据名称，如「入库单」。 */
    title: string;
    /** 列表页路由前缀。 */
    basePath: string;
    /** 权限码前缀。 */
    permissionPrefix: string;
    /** 可选业务类型；移库、调拨为空。 */
    bizTypes: BizTypeOption[];
    /** 明细批号来源：input=人工录入批号（入库），stock=选择已有批次。 */
    lotMode: 'input' | 'stock';
    /** 是否需要目标仓库（调拨）。 */
    needTargetWarehouse: boolean;
    /** 是否存在期初标记（只有入库单会有期初单）。 */
    showOpening: boolean;
    /** 是否走调拨专用接口（POST /transfers）。 */
    useTransferApi: boolean;
}

const INBOUND_BIZ_TYPES: BizTypeOption[] = [
    { value: 'purchase_inbound', label: '采购入库' },
    { value: 'production_inbound', label: '生产入库' },
    { value: 'return_inbound', label: '退货入库' },
    { value: 'transfer_inbound', label: '调拨入库' },
    { value: 'other_inbound', label: '其他入库' },
];

const OUTBOUND_BIZ_TYPES: BizTypeOption[] = [
    { value: 'sales_outbound', label: '销售出库' },
    { value: 'production_issue', label: '生产领料' },
    { value: 'transfer_outbound', label: '调拨出库' },
    { value: 'return_outbound', label: '退货出库' },
    { value: 'scrap_outbound', label: '报损出库' },
    { value: 'other_outbound', label: '其他出库' },
];

export const INBOUND_CONFIG: DocumentTypeConfig = {
    docType: 'inbound',
    title: '入库单',
    basePath: '/inbound/orders',
    permissionPrefix: PERMISSION_PREFIX.inbound,
    bizTypes: INBOUND_BIZ_TYPES,
    lotMode: 'input',
    needTargetWarehouse: false,
    showOpening: true,
    useTransferApi: false,
};

export const OUTBOUND_CONFIG: DocumentTypeConfig = {
    docType: 'outbound',
    title: '出库单',
    basePath: '/outbound/orders',
    permissionPrefix: PERMISSION_PREFIX.outbound,
    bizTypes: OUTBOUND_BIZ_TYPES,
    lotMode: 'stock',
    needTargetWarehouse: false,
    showOpening: false,
    useTransferApi: false,
};

export const MOVE_CONFIG: DocumentTypeConfig = {
    docType: 'move',
    title: '移库单',
    basePath: '/stock/moves',
    permissionPrefix: PERMISSION_PREFIX.move,
    bizTypes: [],
    lotMode: 'stock',
    needTargetWarehouse: false,
    showOpening: false,
    useTransferApi: false,
};

export const TRANSFER_CONFIG: DocumentTypeConfig = {
    docType: 'transfer',
    title: '调拨单',
    basePath: '/stock/transfers',
    permissionPrefix: PERMISSION_PREFIX.transfer,
    bizTypes: [],
    lotMode: 'stock',
    needTargetWarehouse: true,
    showOpening: false,
    useTransferApi: true,
};

export const DOCUMENT_STATUS_LABELS: Record<DocumentStatus, string> = {
    draft: '草稿',
    counting: '录入中',
    approved: '已审核',
    voided: '已作废',
};

export const DOCUMENT_STATUS_COLORS: Record<DocumentStatus, string> = {
    draft: 'default',
    counting: 'processing',
    approved: 'success',
    voided: 'error',
};

export const PARTNER_TYPE_OPTIONS: BizTypeOption[] = [
    { value: 'supplier', label: '供应商' },
    { value: 'customer', label: '客户' },
    { value: 'department', label: '部门' },
    { value: 'other', label: '其他' },
];
