import { Tag } from 'antd';
import type { TableProps } from 'antd';
import { CrudPage } from '../../components/CrudPage';
import { itemCategoryApi } from '../../api/endpoints';
import type { ItemCategoryPayload } from '../../api/endpoints';
import type { ItemCategory } from '../../api/types';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';

export function ItemCategoryPage() {
    const columns: TableProps<ItemCategory>['columns'] = [
        { title: '分类名称', dataIndex: 'name', key: 'name', width: 220 },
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

    return (
        <CrudPage<ItemCategory, ItemCategoryPayload>
            title="商品分类管理"
            permissionCodes={{
                view: permission(PERMISSION_PREFIX.category, 'view'),
                create: permission(PERMISSION_PREFIX.category, 'create'),
                update: permission(PERMISSION_PREFIX.category, 'update'),
                disable: permission(PERMISSION_PREFIX.category, 'disable'),
            }}
            list={itemCategoryApi.list}
            create={itemCategoryApi.create}
            update={itemCategoryApi.update}
            disable={itemCategoryApi.disable}
            filters={[
                { name: 'q', label: '分类名称', type: 'text' },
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
                { name: 'name', label: '分类名称', type: 'text', required: true, maxLength: 100 },
            ]}
            toFormValues={(record) => ({ name: record.name })}
            columns={columns}
            canDisable={(record) => record.is_active}
        />
    );
}
