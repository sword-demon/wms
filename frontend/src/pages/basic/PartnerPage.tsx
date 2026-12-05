import { Tag } from 'antd';
import type { TableProps } from 'antd';
import { CrudPage } from '../../components/CrudPage';
import { partnerApi } from '../../api/endpoints';
import type { PartnerPayload } from '../../api/endpoints';
import type { Partner } from '../../api/types';
import { formatDateTime } from '../../lib/format';
import { PARTNER_TYPE_OPTIONS } from '../../lib/documents';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';

export function PartnerPage() {
    const columns: TableProps<Partner>['columns'] = [
        { title: '编码', dataIndex: 'code', key: 'code', width: 140 },
        { title: '名称', dataIndex: 'name', key: 'name', width: 200 },
        {
            title: '类型',
            dataIndex: 'type_label',
            key: 'type_label',
            width: 120,
            render: (value: string | null, record) => value ?? record.type,
        },
        {
            title: '联系人',
            dataIndex: 'contact',
            key: 'contact',
            width: 140,
            render: (value: string | null) => value ?? '—',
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

    return (
        <CrudPage<Partner, PartnerPayload>
            title="往来单位管理"
            permissionCodes={{
                view: permission(PERMISSION_PREFIX.partner, 'view'),
                create: permission(PERMISSION_PREFIX.partner, 'create'),
                update: permission(PERMISSION_PREFIX.partner, 'update'),
                disable: permission(PERMISSION_PREFIX.partner, 'disable'),
            }}
            list={partnerApi.list}
            create={partnerApi.create}
            update={partnerApi.update}
            disable={partnerApi.disable}
            filters={[
                { name: 'q', label: '关键字', type: 'text', placeholder: '编码或名称' },
                { name: 'type', label: '类型', type: 'select', options: PARTNER_TYPE_OPTIONS },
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
                { name: 'code', label: '编码', type: 'text', required: true, maxLength: 50 },
                { name: 'name', label: '名称', type: 'text', required: true, maxLength: 150 },
                {
                    name: 'type',
                    label: '类型',
                    type: 'select',
                    required: true,
                    options: PARTNER_TYPE_OPTIONS,
                },
                { name: 'contact', label: '联系人', type: 'text', maxLength: 100 },
            ]}
            toFormValues={(record) => ({
                code: record.code,
                name: record.name,
                type: record.type,
                contact: record.contact ?? undefined,
            })}
            columns={columns}
            canDisable={(record) => record.is_active}
        />
    );
}
