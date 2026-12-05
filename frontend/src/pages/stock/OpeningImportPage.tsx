import { useRef, useState } from 'react';
import type { ChangeEvent } from 'react';
import { Alert, App, Button, Card, Space, Table, Typography } from 'antd';
import { ApiError } from '../../api/client';
import { stockApi } from '../../api/endpoints';
import type { Document } from '../../api/types';
import { buildCsvTemplate, downloadTextFile, parseCsvTable, readFileText } from '../../lib/csv';
import type { CsvColumn } from '../../lib/csv';
import { collectRowErrors } from '../../lib/errors';
import type { RowError } from '../../lib/errors';
import { withRowKey } from '../../lib/table';
import { formatQuantity } from '../../lib/format';

const IMPORT_COLUMNS: CsvColumn[] = [
    { header: '仓库编码', field: 'warehouse_code', required: true },
    { header: '库位编码', field: 'location_code', required: true },
    { header: '商品编码', field: 'item_sku', required: true },
    { header: '批号', field: 'lot_no', required: true },
    { header: '生产日期', field: 'production_date' },
    { header: '有效期', field: 'expiry_date' },
    { header: '数量', field: 'quantity', required: true },
];

/**
 * 期初库存导入：按仓库生成期初入库单并立即审核生效。
 */
export function OpeningImportPage() {
    const { message } = App.useApp();
    const inputRef = useRef<HTMLInputElement | null>(null);
    const [rows, setRows] = useState<Record<string, string>[]>([]);
    const [parseErrors, setParseErrors] = useState<string[]>([]);
    const [rowErrors, setRowErrors] = useState<RowError[]>([]);
    const [documents, setDocuments] = useState<Document[]>([]);
    const [submitting, setSubmitting] = useState(false);
    const [fileName, setFileName] = useState<string | null>(null);

    const handleDownloadTemplate = () => {
        downloadTextFile(
            '期初库存导入模板.csv',
            buildCsvTemplate(IMPORT_COLUMNS, [
                {
                    warehouse_code: 'WH01',
                    location_code: 'A-01',
                    item_sku: 'SKU001',
                    lot_no: 'LOT20260101',
                    production_date: '2026-01-01',
                    expiry_date: '2027-01-01',
                    quantity: '100',
                },
            ]),
        );
        message.success('模板已下载');
    };

    const handleFileChange = async (event: ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];

        event.target.value = '';

        if (!file) {
            return;
        }

        try {
            const text = await readFileText(file);
            const parsed = parseCsvTable(text, IMPORT_COLUMNS);

            setFileName(file.name);
            setRows(parsed.rows);
            setParseErrors(parsed.errors);
            setRowErrors([]);
            setDocuments([]);

            if (parsed.errors.length === 0) {
                message.success(`已解析 ${parsed.rows.length} 行数据`);
            }
        } catch {
            message.error('文件读取失败，请重试');
        }
    };

    const handleSubmit = async () => {
        if (rows.length === 0) {
            message.warning('请先选择要导入的 CSV 文件');
            return;
        }

        setSubmitting(true);
        setRowErrors([]);

        try {
            const result = await stockApi.importOpening(
                rows.map((row) => ({
                    warehouse_code: row.warehouse_code,
                    location_code: row.location_code,
                    item_sku: row.item_sku,
                    lot_no: row.lot_no,
                    production_date: row.production_date === '' ? null : row.production_date,
                    expiry_date: row.expiry_date === '' ? null : row.expiry_date,
                    quantity: row.quantity,
                })),
            );

            setDocuments(result.documents);
            message.success(`期初库存已导入，生成 ${result.documents.length} 张入库单`);
        } catch (error) {
            if (error instanceof ApiError) {
                const nested = collectRowErrors(error.errors, 'rows');
                setRowErrors(nested);

                if (nested.length === 0) {
                    message.error(error.message);
                }
            } else {
                message.error('导入失败，请稍后重试');
            }
        } finally {
            setSubmitting(false);
        }
    };

    const previewColumns = IMPORT_COLUMNS.map((column) => ({
        title: column.header,
        dataIndex: column.field,
        key: column.field,
        ellipsis: true,
    }));

    return (
        <div className="flex flex-col gap-4">
            <Alert
                type="info"
                showIcon
                title="期初库存导入说明"
                description="导入会按仓库生成期初入库单并立即审核生效，仅用于系统首次上线初始化库存。数量必须大于 0。"
            />

            <Card title="导入文件">
                <Space wrap>
                    <Button onClick={handleDownloadTemplate}>下载 CSV 模板</Button>
                    <Button type="primary" onClick={() => inputRef.current?.click()}>
                        选择 CSV 文件
                    </Button>
                    <input
                        ref={inputRef}
                        type="file"
                        accept=".csv,text/csv"
                        className="hidden"
                        onChange={(event) => void handleFileChange(event)}
                    />
                    {fileName && <Typography.Text type="secondary">已选择：{fileName}</Typography.Text>}
                </Space>

                {parseErrors.length > 0 && (
                    <Alert
                        className="!mt-3"
                        type="error"
                        showIcon
                        title="文件格式不正确"
                        description={parseErrors.join('；')}
                    />
                )}

                {rows.length > 0 && (
                    <div className="mt-4 flex flex-col gap-2">
                        <Typography.Text strong>数据预览（共 {rows.length} 行）</Typography.Text>
                        <Table<Record<string, string>>
                            size="small"
                            rowKey="__rowKey"
                            columns={previewColumns}
                            dataSource={withRowKey(rows.slice(0, 10))}
                            pagination={false}
                            scroll={{ x: 'max-content' }}
                        />
                    </div>
                )}

                <div className="mt-4">
                    <Button
                        type="primary"
                        loading={submitting}
                        disabled={rows.length === 0 || parseErrors.length > 0}
                        onClick={() => void handleSubmit()}
                    >
                        开始导入
                    </Button>
                </div>
            </Card>

            {rowErrors.length > 0 && (
                <Card title="导入错误">
                    <Alert
                        type="error"
                        showIcon
                        title={`共 ${rowErrors.length} 处错误，未导入任何数据`}
                    />
                    <Table<RowError>
                        className="!mt-3"
                        size="small"
                        rowKey="__rowKey"
                        columns={[
                            { title: '行号', dataIndex: 'row', key: 'row', width: 80 },
                            { title: '字段', dataIndex: 'field', key: 'field', width: 160 },
                            { title: '错误说明', dataIndex: 'message', key: 'message' },
                        ]}
                        dataSource={withRowKey(rowErrors)}
                        pagination={false}
                    />
                </Card>
            )}

            {documents.length > 0 && (
                <Card title="生成的期初入库单">
                    <Table<Document>
                        rowKey="id"
                        size="small"
                        pagination={false}
                        dataSource={documents}
                        columns={[
                            { title: '单号', dataIndex: 'doc_no', key: 'doc_no', width: 180 },
                            {
                                title: '仓库',
                                key: 'warehouse',
                                width: 200,
                                render: (_, record) =>
                                    record.warehouse
                                        ? `${record.warehouse.code} ${record.warehouse.name}`
                                        : '—',
                            },
                            { title: '状态', dataIndex: 'status_label', key: 'status_label', width: 100 },
                            {
                                title: '明细行数',
                                key: 'lines',
                                width: 100,
                                render: (_, record) => record.lines?.length ?? 0,
                            },
                            {
                                title: '数量合计',
                                key: 'quantity',
                                width: 120,
                                render: (_, record) =>
                                    formatQuantity(
                                        (record.lines ?? []).reduce(
                                            (sum, line) => sum + Number(line.quantity ?? 0),
                                            0,
                                        ),
                                    ),
                            },
                        ]}
                    />
                </Card>
            )}
        </div>
    );
}
