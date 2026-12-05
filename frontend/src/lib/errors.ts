/**
 * 后端 errors 字段的结构化解析。
 *
 * 后端可能返回两种结构：
 * 1. 扁平：{ email: ['该邮箱已被占用'] } —— 对应表单字段；
 * 2. 嵌套：{ rows: { 0: { warehouse_code: ['仓库不存在'] } } } —— 对应导入的行。
 */

export interface RowError {
    /** 从 1 开始的行号，与表格展示一致。 */
    row: number;
    field: string;
    message: string;
}

/**
 * 取出嵌套的行级错误（导入、明细行校验等）。
 *
 * 后端有两种写法：
 * 1. Laravel 校验产生的点号形式：{ "rows.0.warehouse_code": ["仓库不存在"] }；
 * 2. 业务异常里手工拼的嵌套形式：{ rows: { 0: { warehouse_code: ["仓库不存在"] } } }。
 */
export function collectRowErrors(
    errors: Record<string, unknown>,
    key = 'rows',
): RowError[] {
    const result: RowError[] = [];

    for (const [name, value] of Object.entries(errors)) {
        if (!name.startsWith(`${key}.`)) {
            continue;
        }

        const parts = name.split('.');
        const index = Number(parts[1]);

        if (!Number.isInteger(index)) {
            continue;
        }

        const field = parts.slice(2).join('.');
        const messages = Array.isArray(value) ? value : [value];

        for (const message of messages) {
            result.push({ row: index + 1, field, message: String(message) });
        }
    }

    const container = errors[key];

    if (container && typeof container === 'object' && !Array.isArray(container)) {
        for (const [index, fields] of Object.entries(container as Record<string, unknown>)) {
            if (!fields || typeof fields !== 'object' || Array.isArray(fields)) {
                continue;
            }

            const row = Number(index);

            if (!Number.isInteger(row)) {
                continue;
            }

            for (const [field, messages] of Object.entries(fields as Record<string, unknown>)) {
                const list = Array.isArray(messages) ? messages : [messages];

                for (const message of list) {
                    result.push({ row: row + 1, field, message: String(message) });
                }
            }
        }
    }

    return result;
}

/**
 * 把 errors 压平成可读的中文提示。
 */
export function flattenErrorMessages(errors: Record<string, unknown>): string[] {
    const messages: string[] = [];

    for (const [field, value] of Object.entries(errors)) {
        if (Array.isArray(value)) {
            for (const message of value) {
                messages.push(`${field}：${String(message)}`);
            }

            continue;
        }

        if (value && typeof value === 'object') {
            const nested = collectRowErrors({ rows: value });

            if (nested.length > 0) {
                for (const item of nested) {
                    messages.push(`第 ${item.row} 行 ${item.field}：${item.message}`);
                }

                continue;
            }

            messages.push(`${field}：${JSON.stringify(value)}`);
            continue;
        }

        messages.push(`${field}：${String(value)}`);
    }

    return messages;
}
