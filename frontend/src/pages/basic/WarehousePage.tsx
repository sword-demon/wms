import { Tag } from 'antd';
import type { TableProps } from 'antd';
import { CrudPage } from '../../components/CrudPage';
import { warehouseApi } from '../../api/endpoints';
import type { WarehousePayload } from '../../api/endpoints';
import type { Warehouse } from '../../api/types';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';

export function WarehousePage() {
    const columns: TableProps<Warehouse>['columns'] = [
        { title: '仓库编码', dataIndex: 'code', key: 'code', width: 160 },
        { title: '仓库名称', dataIndex: 'name', key: 'name', width: 200 },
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
        <CrudPage<Warehouse, WarehousePayload>
            title="仓库管理"
            permissionCodes={{
                view: permission(PERMISSION_PREFIX.warehouse, 'view'),
                create: permission(PERMISSION_PREFIX.warehouse, 'create'),
                update: permission(PERMISSION_PREFIX.warehouse, 'update'),
                disable: permission(PERMISSION_PREFIX.warehouse, 'disable'),
            }}
            list={warehouseApi.list}
            create={warehouseApi.create}
            update={warehouseApi.update}
            disable={warehouseApi.disable}
            filters={[
                { name: 'q', label: '关键字', type: 'text', placeholder: '编码或名称' },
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
                { name: 'code', label: '仓库编码', type: 'text', required: true, maxLength: 50 },
                { name: 'name', label: '仓库名称', type: 'text', required: true, maxLength: 100 },
            ]}
            toFormValues={(record) => ({ code: record.code, name: record.name })}
            columns={columns}
            canDisable={(record) => record.is_active}
        />
    );
}
