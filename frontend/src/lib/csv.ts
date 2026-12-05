/**
 * 轻量 CSV 解析与导出，不引入任何第三方依赖。
 *
 * 支持：引号包裹、字段内逗号、双引号转义（""）、CRLF 换行、UTF-8 BOM。
 */

export interface CsvColumn {
    /** 表头中文名，与下载的模板保持一致。 */
    header: string;
    /** 映射到后端接口的字段名。 */
    field: string;
    /** 是否必填列（缺少该列时直接报错）。 */
    required?: boolean;
}

export function parseCsv(text: string): string[][] {
    const content = text.replace(/^\uFEFF/, '');
    const rows: string[][] = [];
    let row: string[] = [];
    let field = '';
    let inQuotes = false;

    for (let index = 0; index < content.length; index += 1) {
        const char = content[index];

        if (inQuotes) {
            if (char === '"') {
                if (content[index + 1] === '"') {
                    field += '"';
                    index += 1;
                } else {
                    inQuotes = false;
                }
            } else {
                field += char;
            }

            continue;
        }

        if (char === '"') {
            inQuotes = true;
            continue;
        }

        if (char === ',') {
            row.push(field);
            field = '';
            continue;
        }

        if (char === '\r') {
            continue;
        }

        if (char === '\n') {
            row.push(field);
            rows.push(row);
            row = [];
            field = '';
            continue;
        }

        field += char;
    }

    if (field !== '' || row.length > 0) {
        row.push(field);
        rows.push(row);
    }

    // 去掉完全空白的行
    return rows.filter((line) => line.some((cell) => cell.trim() !== ''));
}

export interface ParsedCsvTable {
    rows: Record<string, string>[];
    errors: string[];
}

/**
 * 按列定义解析 CSV，返回可直接提交给后端的行数据。
 */
export function parseCsvTable(text: string, columns: CsvColumn[]): ParsedCsvTable {
    const table = parseCsv(text);

    if (table.length === 0) {
        return { rows: [], errors: ['文件内容为空'] };
    }

    const header = table[0].map((cell) => cell.trim());
    const indexByField = new Map<string, number>();
    const errors: string[] = [];

    for (const column of columns) {
        const index = header.indexOf(column.header);

        if (index === -1) {
            errors.push(`缺少列「${column.header}」`);
            continue;
        }

        indexByField.set(column.field, index);
    }

    if (errors.length > 0) {
        return { rows: [], errors };
    }

    const rows = table.slice(1).map((line) => {
        const record: Record<string, string> = {};

        for (const column of columns) {
            const index = indexByField.get(column.field) ?? -1;
            record[column.field] = index === -1 ? '' : (line[index] ?? '').trim();
        }

        return record;
    });

    return { rows, errors };
}

function escapeCsvCell(value: string | number | boolean | null | undefined): string {
    const text = value === null || value === undefined ? '' : String(value);

    if (/[",\r\n]/.test(text)) {
        return `"${text.replace(/"/g, '""')}"`;
    }

    return text;
}

export function buildCsv(
    headers: string[],
    rows: (string | number | boolean | null | undefined)[][],
): string {
    const lines = [headers, ...rows].map((line) =>
        line.map((cell) => escapeCsvCell(cell)).join(','),
    );

    // 带 BOM，Excel 双击打开中文不乱码
    return `\uFEFF${lines.join('\r\n')}\r\n`;
}

/**
 * 生成 CSV 模板文本（可带示例行）。
 */
export function buildCsvTemplate(
    columns: CsvColumn[],
    sampleRows: Record<string, string>[] = [],
): string {
    const headers = columns.map((column) => column.header);
    const rows = sampleRows.map((sample) =>
        columns.map((column) => sample[column.field] ?? ''),
    );

    return buildCsv(headers, rows);
}

/**
 * 触发浏览器下载文本文件。
 */
export function downloadTextFile(filename: string, content: string, mime = 'text/csv;charset=utf-8'): void {
    const blob = new Blob([content], { type: mime });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

/**
 * 读取上传的文件内容（按 UTF-8 解码）。
 */
export function readFileText(file: File): Promise<string> {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();

        reader.onload = () => resolve(String(reader.result ?? ''));
        reader.onerror = () => reject(new Error('文件读取失败'));
        reader.readAsText(file, 'utf-8');
    });
}
