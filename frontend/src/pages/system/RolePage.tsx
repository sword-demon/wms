import { useCallback, useEffect, useMemo, useState } from 'react';
import { App, Button, Card, Form, Input, Modal, Space, Table, Tag, Tree, Typography } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { roleApi } from '../../api/endpoints';
import type { PermissionGroup, Role } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { applyApiFieldErrors } from '../../lib/form';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';

interface RoleFormValues {
    code?: string;
    name: string;
    description?: string;
}

interface PermissionTreeNode {
    key: string;
    title: string;
    children?: PermissionTreeNode[];
}

export function RolePage() {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const [form] = Form.useForm<RoleFormValues>();

    const [rows, setRows] = useState<Role[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);

    const [groups, setGroups] = useState<Record<string, PermissionGroup>>({});
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState<Role | null>(null);
    const [saving, setSaving] = useState(false);
    const [selectedCodes, setSelectedCodes] = useState<string[]>([]);

    const load = useCallback(() => {
        let cancelled = false;

        setLoading(true);

        roleApi
            .list({ page, per_page: perPage })
            .then((result) => {
                if (cancelled) {
                    return;
                }

                setRows(result.data);
                setTotal(result.meta.total);
            })
            .catch((error: unknown) => {
                if (!cancelled) {
                    message.error(error instanceof ApiError ? error.message : '加载失败，请稍后重试');
                }
            })
            .finally(() => {
                if (!cancelled) {
                    setLoading(false);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [page, perPage, message]);

    useEffect(() => {
        void load();
    }, [load]);

    useEffect(() => {
        if (!hasPermission(permission(PERMISSION_PREFIX.role, 'view'))) {
            return;
        }

        roleApi
            .permissions()
            .then((result) => setGroups(result.groups))
            .catch(() => setGroups({}));
    }, [hasPermission]);

    const permissionCodes = useMemo(
        () => new Set(Object.values(groups).flatMap((group) => Object.keys(group.items))),
        [groups],
    );

    const treeData: PermissionTreeNode[] = useMemo(
        () =>
            Object.entries(groups).map(([key, group]) => ({
                key: `group:${key}`,
                title: group.label,
                children: Object.entries(group.items).map(([code, label]) => ({
                    key: code,
                    title: label,
                })),
            })),
        [groups],
    );

    /**
     * 树里父节点也要勾上，否则「全选」后父节点仍显示为半选状态。
     */
    const treeCheckedKeys = useMemo(() => {
        const keys = new Set(selectedCodes);

        for (const [key, group] of Object.entries(groups)) {
            const items = Object.keys(group.items);

            if (items.length > 0 && items.every((code) => keys.has(code))) {
                keys.add(`group:${key}`);
            }
        }

        return [...keys];
    }, [groups, selectedCodes]);

    const openCreate = () => {
        setEditing(null);
        form.resetFields();
        form.setFieldsValue({ name: '', code: '', description: '' });
        setSelectedCodes([]);
        setModalOpen(true);
    };

    const openEdit = (record: Role) => {
        setEditing(record);
        form.resetFields();
        form.setFieldsValue({
            code: record.code,
            name: record.name,
            description: record.description ?? undefined,
        });
        setSelectedCodes(record.permissions ?? []);
        setModalOpen(true);
    };

    const handleSubmit = async (values: RoleFormValues) => {
        if (selectedCodes.length === 0) {
            message.warning('请至少勾选一项权限');
            return;
        }

        setSaving(true);

        try {
            const payload = {
                name: values.name,
                description: values.description ?? null,
                permissions: selectedCodes,
            };

            if (editing) {
                await roleApi.update(editing.id, payload);
                message.success('角色已更新');
            } else {
                await roleApi.create({ ...payload, code: values.code ?? '' });
                message.success('角色已创建');
            }

            setModalOpen(false);
            void load();
        } catch (error) {
            if (!applyApiFieldErrors(form, error)) {
                message.error(error instanceof ApiError ? error.message : '保存失败');
            }
        } finally {
            setSaving(false);
        }
    };

    const columns: TableProps<Role>['columns'] = [
        { title: '编码', dataIndex: 'code', key: 'code', width: 160 },
        { title: '名称', dataIndex: 'name', key: 'name', width: 180 },
        {
            title: '描述',
            dataIndex: 'description',
            key: 'description',
            width: 240,
            render: (value: string | null) => value ?? '—',
        },
        {
            title: '权限数',
            key: 'permissions',
            width: 100,
            render: (_, record) => record.permissions?.length ?? 0,
        },
        {
            title: '类型',
            key: 'is_super',
            width: 140,
            render: (_, record) =>
                record.is_super ? <Tag color="gold">超级管理员</Tag> : <Tag>普通角色</Tag>,
        },
        {
            title: '创建时间',
            dataIndex: 'created_at',
            key: 'created_at',
            width: 180,
            render: (value: string | null) => formatDateTime(value),
        },
        {
            title: '操作',
            key: 'action',
            width: 140,
            render: (_, record) =>
                record.is_super ? (
                    <Typography.Text type="secondary">内置，不可修改</Typography.Text>
                ) : hasPermission(permission(PERMISSION_PREFIX.role, 'update')) ? (
                    <Button type="link" size="small" onClick={() => openEdit(record)}>
                        编辑
                    </Button>
                ) : (
                    <Typography.Text type="secondary">—</Typography.Text>
                ),
        },
    ];

    if (!hasPermission(permission(PERMISSION_PREFIX.role, 'view'))) {
        return (
            <Card>
                <Typography.Text type="secondary">没有访问该页面的权限。</Typography.Text>
            </Card>
        );
    }

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <Typography.Title level={4} className="!mb-1">
                        角色管理
                    </Typography.Title>
                    <Typography.Text type="secondary">
                        角色决定用户可以使用的功能权限，用户的仓库授权在用户管理中配置。
                    </Typography.Text>
                </div>
                {hasPermission(permission(PERMISSION_PREFIX.role, 'create')) && (
                    <Button type="primary" onClick={openCreate}>
                        新建角色
                    </Button>
                )}
            </div>

            <Card>
                <Table<Role>
                    rowKey="id"
                    size="small"
                    columns={columns}
                    dataSource={rows}
                    loading={loading}
                    scroll={{ x: 'max-content' }}
                    pagination={{
                        current: page,
                        pageSize: perPage,
                        total,
                        showSizeChanger: true,
                        pageSizeOptions: [10, 20, 50, 100],
                        showTotal: (count) => `共 ${count} 条`,
                        onChange: (nextPage, nextSize) => {
                            setPage(nextPage);
                            setPerPage(nextSize);
                        },
                    }}
                />
            </Card>

            <Modal
                open={modalOpen}
                title={`${editing ? '编辑' : '新建'}角色`}
                onCancel={() => setModalOpen(false)}
                onOk={() => form.submit()}
                confirmLoading={saving}
                forceRender
                width={720}
            >
                <Form<RoleFormValues>
                    form={form}
                    layout="vertical"
                    onFinish={handleSubmit}
                    className="!pt-2"
                >
                    {!editing && (
                        <Form.Item
                            name="code"
                            label="角色编码"
                            rules={[{ required: true, message: '请输入角色编码' }]}
                        >
                            <Input maxLength={50} placeholder="例如：warehouse_keeper" />
                        </Form.Item>
                    )}

                    <Form.Item
                        name="name"
                        label="角色名称"
                        rules={[{ required: true, message: '请输入角色名称' }]}
                    >
                        <Input maxLength={100} placeholder="例如：仓库管理员" />
                    </Form.Item>

                    <Form.Item name="description" label="描述">
                        <Input.TextArea rows={2} maxLength={255} placeholder="选填" />
                    </Form.Item>

                    <div className="mb-2 font-medium">权限</div>
                    <Tree
                        checkable
                        selectable={false}
                        treeData={treeData}
                        checkedKeys={treeCheckedKeys}
                        onCheck={(keys) => {
                            const list = (Array.isArray(keys) ? keys : keys.checked) as string[];
                            setSelectedCodes(list.filter((key) => permissionCodes.has(key)));
                        }}
                    />

                    <Space className="mt-2">
                        <Button size="small" onClick={() => setSelectedCodes([])}>
                            清空勾选
                        </Button>
                        <Button
                            size="small"
                            onClick={() => setSelectedCodes([...permissionCodes])}
                        >
                            全选
                        </Button>
                    </Space>
                </Form>
            </Modal>
        </div>
    );
}
