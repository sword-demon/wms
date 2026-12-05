import { useEffect, useState } from 'react';
import { Button, Tag } from 'antd';
import type { TableProps } from 'antd';
import { CrudPage } from '../../components/CrudPage';
import { ImportModal } from '../../components/ImportModal';
import { itemApi, itemCategoryApi } from '../../api/endpoints';
import type { ItemPayload } from '../../api/endpoints';
import type { Item, ItemCategory } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import type { CsvColumn } from '../../lib/csv';

const IMPORT_COLUMNS: CsvColumn[] = [
    { header: '商品编码', field: 'sku', required: true },
    { header: '商品名称', field: 'name', required: true },
    { header: '商品分类', field: 'category_name' },
    { header: '条码', field: 'barcode' },
    { header: '单位', field: 'unit', required: true },
    { header: '启用效期管理', field: 'is_expiry_managed' },
];

/**
 * 把模板里的「是 / 否」转换成布尔值。
 */
function toBoolean(value: string): boolean | undefined {
    const text = value.trim().toLowerCase();

    if (text === '' ) {
        return undefined;
    }

    if (['是', '1', 'true', 'yes', 'y'].includes(text)) {
        return true;
    }

    if (['否', '0', 'false', 'no', 'n'].includes(text)) {
        return false;
    }

    return undefined;
}

export function ItemPage() {
    const { hasPermission } = useAuth();
    const [categories, setCategories] = useState<ItemCategory[]>([]);
    const [importOpen, setImportOpen] = useState(false);

    useEffect(() => {
        let cancelled = false;

        itemCategoryApi
            .list({ per_page: 100 })
            .then((result) => {
                if (!cancelled) {
                    setCategories(result.data);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setCategories([]);
                }
            });

        return () => {
            cancelled = true;
        };
    }, []);

    const columns: TableProps<Item>['columns'] = [
        { title: '商品编码', dataIndex: 'sku', key: 'sku', width: 160 },
        { title: '商品名称', dataIndex: 'name', key: 'name', width: 200 },
        {
            title: '分类',
            key: 'category',
            width: 140,
            render: (_, record) => record.category?.name ?? '—',
        },
        {
            title: '条码',
            dataIndex: 'barcode',
            key: 'barcode',
            width: 160,
            render: (value: string | null) => value ?? '—',
        },
        { title: '单位', dataIndex: 'unit', key: 'unit', width: 90 },
        {
            title: '效期管理',
            dataIndex: 'is_expiry_managed',
            key: 'is_expiry_managed',
            width: 110,
            render: (value: boolean) =>
                value ? <Tag color="blue">启用</Tag> : <Tag>不启用</Tag>,
        },
        {
            title: '状态',
            dataIndex: 'is_active',
            key: 'is_active',
            width: 100,
            render: (value: boolean) =>
                value ? <Tag color="success">启用</Tag> : <Tag color="error">停用</Tag>,
        },
        {
            title: '创建时间',
            dataIndex: 'created_at',
            key: 'created_at',
            width: 180,
            render: (value: string | null) => formatDateTime(value),
        },
    ];

    const categoryOptions = categories.map((category) => ({
        label: category.name,
        value: category.id,
    }));

    return (
        <>
            <CrudPage<Item, ItemPayload>
                title="商品管理"
                permissionCodes={{
                    view: permission(PERMISSION_PREFIX.item, 'view'),
                    create: permission(PERMISSION_PREFIX.item, 'create'),
                    update: permission(PERMISSION_PREFIX.item, 'update'),
                    disable: permission(PERMISSION_PREFIX.item, 'disable'),
                }}
                list={itemApi.list}
                create={itemApi.create}
                update={itemApi.update}
                disable={itemApi.disable}
                filters={[
                    { name: 'q', label: '关键字', type: 'text', placeholder: '编码、名称或条码' },
                    { name: 'category_id', label: '分类', type: 'select', options: categoryOptions },
                    {
                        name: 'is_active',
                        label: '状态',
                        type: 'select',
                        options: [
                            { label: '启用', value: 1 },
                            { label: '停用', value: 0 },
                        ],
                    },
                ]}
                formFields={[
                    { name: 'sku', label: '商品编码', type: 'text', required: true, maxLength: 50 },
                    { name: 'name', label: '商品名称', type: 'text', required: true, maxLength: 150 },
                    { name: 'category_id', label: '商品分类', type: 'select', options: categoryOptions },
                    { name: 'barcode', label: '条码', type: 'text', maxLength: 50 },
                    { name: 'unit', label: '单位', type: 'text', required: true, maxLength: 20 },
                    {
                        name: 'is_expiry_managed',
                        label: '启用效期管理',
                        type: 'switch',
                        required: true,
                    },
                ]}
                initialValues={{ is_expiry_managed: false }}
                toFormValues={(record) => ({
                    sku: record.sku,
                    name: record.name,
                    category_id: record.category_id ?? undefined,
                    barcode: record.barcode ?? undefined,
                    unit: record.unit,
                    is_expiry_managed: record.is_expiry_managed,
                })}
                columns={columns}
                canDisable={(record) => record.is_active}
                extraActions={
                    hasPermission(permission(PERMISSION_PREFIX.item, 'import')) ? (
                        <Button onClick={() => setImportOpen(true)}>批量导入商品</Button>
                    ) : null
                }
            />

            <ImportModal
                open={importOpen}
                title="商品"
                columns={IMPORT_COLUMNS}
                sampleRows={[
                    {
                        sku: 'SKU001',
                        name: '示例商品',
                        category_name: '',
                        barcode: '',
                        unit: '个',
                        is_expiry_managed: '否',
                    },
                ]}
                templateFilename="商品导入模板.csv"
                onClose={() => setImportOpen(false)}
                submit={async (rows) => {
                    const result = await itemApi.import(
                        rows.map((row) => ({
                            sku: row.sku,
                            name: row.name,
                            category_name: row.category_name === '' ? null : row.category_name,
                            barcode: row.barcode === '' ? null : row.barcode,
                            unit: row.unit,
                            is_expiry_managed: toBoolean(row.is_expiry_managed ?? ''),
                        })),
                    );

                    return { created: result.created, skipped: result.skipped };
                }}
            />
        </>
    );
}
