import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import {
    App,
    Button,
    Card,
    Form,
    Input,
    InputNumber,
    Modal,
    Popconfirm,
    Result,
    Select,
    Space,
    Switch,
    Table,
    Typography,
} from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../api/client';
import type { PaginatedResult } from '../api/types';
import { useAuth } from '../context/AuthContext';
import { applyApiFieldErrors, FILTER_FORM_CLASS } from '../lib/form';

export interface CrudOption {
    label: string;
    value: string | number;
}

export interface CrudFilter {
    name: string;
    label: string;
    type: 'text' | 'select';
    options?: CrudOption[];
    placeholder?: string;
}

export interface CrudFormField {
    name: string;
    label: string;
    type: 'text' | 'textarea' | 'number' | 'select' | 'multiselect' | 'switch';
    required?: boolean;
    placeholder?: string;
    options?: CrudOption[];
    maxLength?: number;
    rows?: number;
    extra?: string;
}

export interface CrudPermissionCodes {
    view: string;
    create: string;
    update: string;
    disable: string;
}

export interface CrudPageProps<T extends { id: number }, P = Record<string, unknown>> {
    title: string;
    permissionCodes: CrudPermissionCodes;
    list: (params: Record<string, unknown>) => Promise<PaginatedResult<T>>;
    create: (payload: P) => Promise<unknown>;
    update: (id: number, payload: P) => Promise<unknown>;
    disable: (id: number) => Promise<unknown>;
    filters?: CrudFilter[];
    formFields:
        | CrudFormField[]
        | ((values: Record<string, unknown>, context: { editing: boolean }) => CrudFormField[]);
    columns: TableProps<T>['columns'];
    /** 编辑时把记录转换成表单初始值。 */
    toFormValues?: (record: T) => Record<string, unknown>;
    /** 列表上方的额外操作（如导入）。 */
    extraActions?: ReactNode;
    /** 行内额外操作。 */
    rowActions?: (record: T, actions: { reload: () => void }) => ReactNode;
    /** 某一行是否允许停用，默认都允许。 */
    canDisable?: (record: T) => boolean;
    disableConfirmText?: string;
    description?: ReactNode;
    /** 新建时的表单初始值。 */
    initialValues?: Record<string, unknown>;
}

/**
 * 基础数据列表页的通用实现：搜索 + 分页 + 新建/编辑弹窗 + 停用。
 */
export function CrudPage<T extends { id: number }, P = Record<string, unknown>>({
    title,
    permissionCodes,
    list,
    create,
    update,
    disable,
    filters = [],
    formFields,
    columns,
    toFormValues,
    extraActions,
    rowActions,
    canDisable,
    disableConfirmText = '确认停用该记录？停用后不可再用于新单据。',
    description,
    initialValues,
}: CrudPageProps<T, P>) {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const [filterForm] = Form.useForm<Record<string, unknown>>();
    const [form] = Form.useForm<Record<string, unknown>>();

    const [rows, setRows] = useState<T[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filtersValue, setFiltersValue] = useState<Record<string, unknown>>({});
    const [reloadToken, setReloadToken] = useState(0);

    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState<T | null>(null);
    const [saving, setSaving] = useState(false);
    const [formValues, setFormValues] = useState<Record<string, unknown>>({});

    const listRef = useRef(list);

    useEffect(() => {
        listRef.current = list;
    }, [list]);

    useEffect(() => {
        let cancelled = false;

        setLoading(true);

        listRef
            .current({ ...filtersValue, page, per_page: perPage })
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
    }, [filtersValue, page, perPage, reloadToken, message]);

    const reload = useCallback(() => setReloadToken((token) => token + 1), []);

    const resolvedFields = useMemo(
        () =>
            typeof formFields === 'function'
                ? formFields(formValues, { editing: editing !== null })
                : formFields,
        [formFields, formValues, editing],
    );

    const openCreate = () => {
        setEditing(null);
        form.resetFields();

        if (initialValues) {
            form.setFieldsValue(initialValues);
        }

        setFormValues(initialValues ?? {});
        setModalOpen(true);
    };

    const openEdit = (record: T) => {
        setEditing(record);
        form.resetFields();

        if (toFormValues) {
            const values = toFormValues(record);
            form.setFieldsValue(values);
            setFormValues(values);
        }

        setModalOpen(true);
    };

    const handleSubmit = async (values: Record<string, unknown>) => {
        setSaving(true);

        try {
            const payload = values as unknown as P;

            if (editing) {
                await update(editing.id, payload);
                message.success('保存成功');
            } else {
                await create(payload);
                message.success('创建成功');
            }

            setModalOpen(false);
            reload();
        } catch (error) {
            if (!applyApiFieldErrors(form, error)) {
                message.error(error instanceof ApiError ? error.message : '保存失败');
            }
        } finally {
            setSaving(false);
        }
    };

    const handleDisable = async (record: T) => {
        try {
            await disable(record.id);
            message.success('已停用');
            reload();
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '停用失败');
        }
    };

    const canView = hasPermission(permissionCodes.view);

    const actionColumn: TableProps<T>['columns'] = [
        {
            title: '操作',
            key: 'action',
            fixed: 'right',
            width: 160,
            render: (_, record) => (
                <Space size="small">
                    {hasPermission(permissionCodes.update) && (
                        <Button type="link" size="small" onClick={() => openEdit(record)}>
                            编辑
                        </Button>
                    )}
                    {hasPermission(permissionCodes.disable) && (canDisable?.(record) ?? true) && (
                        <Popconfirm
                            title={disableConfirmText}
                            okText="停用"
                            cancelText="取消"
                            okButtonProps={{ danger: true }}
                            onConfirm={() => handleDisable(record)}
                        >
                            <Button type="link" size="small" danger>
                                停用
                            </Button>
                        </Popconfirm>
                    )}
                    {rowActions?.(record, { reload })}
                </Space>
            ),
        },
    ];

    const tableColumns = [...(columns ?? []), ...actionColumn];

    if (!canView) {
        return (
            <Result
                status="403"
                title="403"
                subTitle="没有访问该页面的权限。"
                extra={
                    <Button type="primary" onClick={() => window.history.back()}>
                        返回
                    </Button>
                }
            />
        );
    }

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <Typography.Title level={4} className="!mb-1">
                        {title}
                    </Typography.Title>
                    {description && (
                        <Typography.Text type="secondary">{description}</Typography.Text>
                    )}
                </div>
                <Space>
                    {extraActions}
                    {hasPermission(permissionCodes.create) && (
                        <Button type="primary" onClick={openCreate}>
                            新建
                        </Button>
                    )}
                </Space>
            </div>

            <Card>
                {filters.length > 0 && (
                    <Form<Record<string, unknown>>
                        form={filterForm}
                        layout="inline"
                        className={`!mb-4 ${FILTER_FORM_CLASS}`}
                        onFinish={(values) => {
                            setFiltersValue(values);
                            setPage(1);
                        }}
                    >
                        {filters.map((filter) => (
                            <Form.Item key={filter.name} name={filter.name} label={filter.label}>
                                {filter.type === 'select' ? (
                                    <Select
                                        style={{ width: 160 }}
                                        placeholder={filter.placeholder ?? `请选择${filter.label}`}
                                        options={filter.options ?? []}
                                        allowClear
                                    />
                                ) : (
                                    <Input
                                        style={{ width: 160 }}
                                        placeholder={filter.placeholder ?? `请输入${filter.label}`}
                                        allowClear
                                    />
                                )}
                            </Form.Item>
                        ))}
                        <Form.Item>
                            <Space>
                                <Button type="primary" htmlType="submit">
                                    查询
                                </Button>
                                <Button
                                    onClick={() => {
                                        filterForm.resetFields();
                                        setFiltersValue({});
                                        setPage(1);
                                    }}
                                >
                                    重置
                                </Button>
                            </Space>
                        </Form.Item>
                    </Form>
                )}

                <Table<T>
                    rowKey="id"
                    size="small"
                    columns={tableColumns}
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
                title={`${editing ? '编辑' : '新建'}${title}`}
                onCancel={() => setModalOpen(false)}
                onOk={() => form.submit()}
                confirmLoading={saving}
                forceRender
                width={560}
            >
                <Form<Record<string, unknown>>
                    form={form}
                    layout="vertical"
                    onFinish={handleSubmit}
                    onValuesChange={(_, values) => setFormValues(values)}
                    initialValues={initialValues}
                    className="!pt-2"
                >
                    {resolvedFields.map((field) => (
                        <Form.Item
                            key={field.name}
                            name={field.name}
                            label={field.label}
                            extra={field.extra}
                            valuePropName={field.type === 'switch' ? 'checked' : 'value'}
                            rules={
                                field.required
                                    ? [{ required: true, message: `请填写${field.label}` }]
                                    : undefined
                            }
                        >
                            {field.type === 'textarea' ? (
                                <Input.TextArea
                                    rows={field.rows ?? 3}
                                    maxLength={field.maxLength}
                                    placeholder={field.placeholder}
                                />
                            ) : field.type === 'number' ? (
                                <InputNumber
                                    style={{ width: '100%' }}
                                    min={0}
                                    placeholder={field.placeholder}
                                />
                            ) : field.type === 'select' ? (
                                <Select
                                    allowClear
                                    placeholder={field.placeholder ?? `请选择${field.label}`}
                                    options={field.options ?? []}
                                />
                            ) : field.type === 'multiselect' ? (
                                <Select
                                    mode="multiple"
                                    allowClear
                                    placeholder={field.placeholder ?? `请选择${field.label}`}
                                    options={field.options ?? []}
                                />
                            ) : field.type === 'switch' ? (
                                <Switch />
                            ) : (
                                <Input
                                    maxLength={field.maxLength}
                                    placeholder={field.placeholder ?? `请输入${field.label}`}
                                />
                            )}
                        </Form.Item>
                    ))}
                </Form>
            </Modal>
        </div>
    );
}
