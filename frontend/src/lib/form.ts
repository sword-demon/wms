import type { FormInstance } from 'antd';
import { ApiError } from '../api/client';

/**
 * 内联筛选表单（layout="inline"）的间距类。
 *
 * antd 内联表单项自带 margin-inline-end: 16px，但 margin-bottom 是 0，
 * 窄屏换行后两行会贴在一起。这里补 12px 行间距，并把列间距拉到 24px。
 */
export const FILTER_FORM_CLASS = '!gap-x-2 !gap-y-3';

/**
 * 把后端返回的字段级错误写入 antd 表单。
 *
 * 后端的 errors 可能是嵌套结构（如 lines.0.location_id），这类错误无法直接
 * 映射到表单字段，会被跳过，由调用方用 message 或表格展示。
 *
 * @returns 是否写入了字段错误（没有字段错误时由调用方统一提示 message）
 */
export function applyApiFieldErrors<T extends object>(
    form: FormInstance<T>,
    error: unknown,
): boolean {
    if (!(error instanceof ApiError)) {
        return false;
    }

    const fields = Object.entries(error.errors)
        .filter((entry): entry is [string, string[]] => Array.isArray(entry[1]))
        // 带点号的是行级错误（如 lines.0.location_id），无法直接映射到表单字段
        .filter(([name]) => !name.includes('.'))
        .map(([name, errors]) => ({
            name,
            errors,
        }));

    if (fields.length === 0) {
        return false;
    }

    // antd v6 的 NamePath 是条件类型，这里按 setFields 的入参类型断言。
    form.setFields(fields as Parameters<FormInstance<T>['setFields']>[0]);

    return true;
}
