import { useEffect, useState } from 'react';
import { Button, Tag } from 'antd';
import type { TableProps } from 'antd';
import { CrudPage } from '../../components/CrudPage';
import { ImportModal } from '../../components/ImportModal';
import { locationApi, zoneApi } from '../../api/endpoints';
import type { LocationPayload } from '../../api/endpoints';
import type { Location, Zone } from '../../api/types';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';
import type { CsvColumn } from '../../lib/csv';

const IMPORT_COLUMNS: CsvColumn[] = [
    { header: '仓库编码', field: 'warehouse_code', required: true },
    { header: '库区编码', field: 'zone_code' },
    { header: '库位编码', field: 'code', required: true },
];

export function LocationPage() {
    const warehouseOptions = useWarehouseOptions();
    const [zones, setZones] = useState<Zone[]>([]);
    const [importOpen, setImportOpen] = useState(false);

    useEffect(() => {
        let cancelled = false;

        zoneApi
            .list({ per_page: 100 })
            .then((result) => {
                if (!cancelled) {
                    setZones(result.data);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setZones([]);
                }
            });

        return () => {
            cancelled = true;
        };
    }, []);

    const columns: TableProps<Location>['columns'] = [
        {
            title: '所属仓库',
            key: 'warehouse',
            width: 200,
            render: (_, record) =>
                record.warehouse ? `${record.warehouse.code} ${record.warehouse.name}` : '—',
        },
        {
            title: '所属库区',
            key: 'zone',
            width: 160,
            render: (_, record) => record.zone?.code ?? '—',
        },
        { title: '库位编码', dataIndex: 'code', key: 'code', width: 160 },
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
        <>
            <CrudPage<Location, LocationPayload>
                title="库位管理"
                permissionCodes={{
                    view: permission(PERMISSION_PREFIX.location, 'view'),
                    create: permission(PERMISSION_PREFIX.location, 'create'),
                    update: permission(PERMISSION_PREFIX.location, 'update'),
                    disable: permission(PERMISSION_PREFIX.location, 'disable'),
                }}
                list={locationApi.list}
                create={locationApi.create}
                update={locationApi.update}
                disable={locationApi.disable}
                filters={[
                    { name: 'q', label: '库位编码', type: 'text' },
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
                formFields={(values) => [
                    {
                        name: 'warehouse_id',
                        label: '所属仓库',
                        type: 'select',
                        required: true,
                        options: warehouseOptions,
                    },
                    {
                        name: 'zone_id',
                        label: '所属库区',
                        type: 'select',
                        options: zones
                            .filter((zone) => zone.warehouse_id === Number(values.warehouse_id))
                            .map((zone) => ({ label: zone.code, value: zone.id })),
                    },
                    { name: 'code', label: '库位编码', type: 'text', required: true, maxLength: 50 },
                ]}
                toFormValues={(record) => ({
                    warehouse_id: record.warehouse_id,
                    zone_id: record.zone_id ?? undefined,
                    code: record.code,
                })}
                columns={columns}
                canDisable={(record) => record.is_active}
                extraActions={
                    <Button onClick={() => setImportOpen(true)}>批量导入库位</Button>
                }
            />

            <ImportModal
                open={importOpen}
                title="库位"
                columns={IMPORT_COLUMNS}
                sampleRows={[{ warehouse_code: 'WH01', zone_code: 'A', code: 'A-01' }]}
                templateFilename="库位导入模板.csv"
                onClose={() => setImportOpen(false)}
                submit={async (rows) => {
                    const result = await locationApi.import(
                        rows.map((row) => ({
                            warehouse_code: row.warehouse_code,
                            zone_code: row.zone_code === '' ? null : row.zone_code,
                            code: row.code,
                        })),
                    );

                    return { created: result.created, skipped: result.skipped };
                }}
            />
        </>
    );
}
