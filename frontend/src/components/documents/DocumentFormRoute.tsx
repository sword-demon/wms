import { Result } from 'antd';
import { useParams } from 'react-router';
import type { DocumentTypeConfig } from '../../lib/documents';
import { DocumentFormPage } from './DocumentFormPage';

/**
 * 从路由参数取出单据 ID 的编辑页包装；没有 ID 时是新建。
 */
export function DocumentFormRoute({ config }: { config: DocumentTypeConfig }) {
    const { id } = useParams();
    const documentId = id === undefined ? undefined : Number(id);

    if (documentId !== undefined && (!Number.isInteger(documentId) || documentId <= 0)) {
        return (
            <Result
                status="404"
                title="单据不存在"
                subTitle="单据编号无效。"
            />
        );
    }

    return <DocumentFormPage config={config} documentId={documentId} />;
}
