/**
 * antd v6 弃用 rowKey 函数的 index 参数（控制台会告警）。
 *
 * 预览、报表这类没有主键的数据，改成在数据里补一个稳定键，表格用 rowKey="__rowKey"。
 */
export function withRowKey<T extends object>(rows: T[]): (T & { __rowKey: string })[] {
    return rows.map((row, index) => ({ ...row, __rowKey: String(index) }));
}
