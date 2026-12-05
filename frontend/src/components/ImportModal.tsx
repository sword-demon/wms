import { useRef, useState } from 'react';
import type { ChangeEvent } from 'react';
import { Alert, App, Button, Modal, Space, Table, Typography } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../api/client';
import { buildCsvTemplate, downloadTextFile, parseCsvTable, readFileText } from '../lib/csv';
import type { CsvColumn } from '../lib/csv';
import { collectRowErrors } from '../lib/errors';
import type { RowError } from '../lib/errors';
import { withRowKey } from '../lib/table';

export interface ImportModalProps {
    open: boolean;
    title: string;
    columns: CsvColumn[];
    sampleRows?: Record<string, string>[];
    templateFilename: string;
    /** 提交导入，rows 为按列映射后的数据行。 */
    submit: (rows: Record<string, string>[]) => Promise<{ created: number; skipped: SkippedRow[] }>;
    onClose: () => void;
}

export interface SkippedRow {
    row: number;
    reason: string;
    [key: string]: unknown;
}

/**
 * 通用 CSV 导入弹窗：下载模板、上传文件、预览、提交、展示行级错误。
 */
export function ImportModal({
    open,
    title,
    columns,
    sampleRows = [],
    templateFilename,
    submit,
    onClose,
}: ImportModalProps) {
    const { message } = App.useApp();
    const inputRef = useRef<HTMLInputElement | null>(null);
    const [rows, setRows] = useState<Record<string, string>[]>([]);
    const [parseErrors, setParseErrors] = useState<string[]>([]);
    const [rowErrors, setRowErrors] = useState<RowError[]>([]);
    const [result, setResult] = useState<{ created: number; skipped: SkippedRow[] } | null>(null);
    const [submitting, setSubmitting] = useState(false);
    const [fileName, setFileName] = useState<string | null>(null);

    const reset = () => {
        setRows([]);
        setParseErrors([]);
        setRowErrors([]);
        setResult(null);
        setFileName(null);
    };

    const handleClose = () => {
        reset();
        onClose();
    };

    const handleDownloadTemplate = () => {
        downloadTextFile(templateFilename, buildCsvTemplate(columns, sampleRows));
        message.success('模板已下载');
    };

    const handleFileChange = async (event: ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];

        // 允许重复选择同一个文件
        event.target.value = '';

        if (!file) {
            return;
        }

        try {
            const text = await readFileText(file);
            const parsed = parseCsvTable(text, columns);

            setFileName(file.name);
            setRows(parsed.rows);
            setParseErrors(parsed.errors);
            setRowErrors([]);
            setResult(null);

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
            const response = await submit(rows);
            setResult(response);
            message.success(`导入完成，新增 ${response.created} 条`);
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

    const previewColumns: TableProps<Record<string, string>>['columns'] = columns.map((column) => ({
        title: column.header,
        dataIndex: column.field,
        key: column.field,
        ellipsis: true,
    }));

    const skippedColumns: TableProps<SkippedRow>['columns'] = [
        { title: '行号', dataIndex: 'row', key: 'row', width: 80 },
        { title: '说明', dataIndex: 'reason', key: 'reason' },
    ];

    return (
        <Modal
            open={open}
            title={`导入${title}`}
            onCancel={handleClose}
            width={880}
            footer={null}
            destroyOnHidden
        >
        <div className="flex flex-col gap-3">
            <Typography.Text type="secondary">
                请先下载模板，按模板列顺序填写后上传 CSV 文件。导入只新增数据，不会修改已有记录。
            </Typography.Text>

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
                <Alert type="error" showIcon title="文件格式不正确" description={parseErrors.join('；')} />
            )}

            {rows.length > 0 && (
                <div className="flex flex-col gap-2">
                    <Typography.Text strong>数据预览（共 {rows.length} 行）</Typography.Text>
                    <Table<Record<string, string>>
                        size="small"
                        rowKey="__rowKey"
                        columns={previewColumns}
                        dataSource={withRowKey(rows.slice(0, 10))}
                        pagination={false}
                        scroll={{ x: 'max-content' }}
                    />
                    {rows.length > 10 && (
                        <Typography.Text type="secondary">仅预览前 10 行。</Typography.Text>
                    )}
                </div>
            )}

            {rowErrors.length > 0 && (
                <Alert
                    type="error"
                    showIcon
                    title={`导入失败，共 ${rowErrors.length} 处错误，未导入任何数据`}
                />
            )}

            {rowErrors.length > 0 && (
                <Table<RowError>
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
            )}

            {result && (
                <Alert
                    type="success"
                    showIcon
                    title={`导入完成，新增 ${result.created} 条，跳过 ${result.skipped.length} 条`}
                />
            )}

            {result && result.skipped.length > 0 && (
                <Table<SkippedRow>
                    size="small"
                    rowKey="__rowKey"
                    columns={skippedColumns}
                    dataSource={withRowKey(result.skipped)}
                    pagination={false}
                />
            )}

            <div className="flex justify-end gap-2">
                <Button onClick={handleClose}>关闭</Button>
                <Button
                    type="primary"
                    loading={submitting}
                    disabled={rows.length === 0 || parseErrors.length > 0}
                    onClick={() => void handleSubmit()}
                >
                    开始导入
                </Button>
            </div>
        </div>
        </Modal>
    );
}