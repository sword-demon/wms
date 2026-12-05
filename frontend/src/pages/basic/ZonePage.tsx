import { Tag } from 'antd';
import type { TableProps } from 'antd';
import { CrudPage } from '../../components/CrudPage';
import { zoneApi } from '../../api/endpoints';
import type { ZonePayload } from '../../api/endpoints';
import type { Zone } from '../../api/types';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';

export function ZonePage() {
    const warehouseOptions = useWarehouseOptions();

    const columns: TableProps<Zone>['columns'] = [
        {
            title: '所属仓库',
            key: 'warehouse',
            width: 200,
            render: (_, record) =>
                record.warehouse ? `${record.warehouse.code} ${record.warehouse.name}` : '—',
        },
        { title: '库区编码', dataIndex: 'code', key: 'code', width: 160 },
        { title: '库区名称', dataIndex: 'name', key: 'name', width: 200 },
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
        <CrudPage<Zone, ZonePayload>
            title="库区管理"
            permissionCodes={{
                view: permission(PERMISSION_PREFIX.location, 'view'),
                create: permission(PERMISSION_PREFIX.location, 'create'),
                update: permission(PERMISSION_PREFIX.location, 'update'),
                disable: permission(PERMISSION_PREFIX.location, 'disable'),
            }}
            list={zoneApi.list}
            create={zoneApi.create}
            update={zoneApi.update}
            disable={zoneApi.disable}
            filters={[
                { name: 'q', label: '关键字', type: 'text', placeholder: '编码或名称' },
                {
                    name: 'warehouse_id',
                    label: '仓库',
                    type: 'select',
                    options: warehouseOptions,
                },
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
                {
                    name: 'warehouse_id',
                    label: '所属仓库',
                    type: 'select',
                    required: true,
                    options: warehouseOptions,
                },
                { name: 'code', label: '库区编码', type: 'text', required: true, maxLength: 50 },
                { name: 'name', label: '库区名称', type: 'text', required: true, maxLength: 100 },
            ]}
            toFormValues={(record) => ({
                warehouse_id: record.warehouse_id,
                code: record.code,
                name: record.name,
            })}
            columns={columns}
            canDisable={(record) => record.is_active}
        />
    );
}
