import { Result } from 'antd';
import { useParams } from 'react-router';
import type { DocumentTypeConfig } from '../../lib/documents';
import { DocumentDetailPage } from './DocumentDetailPage';

/**
 * 从路由参数取出单据 ID 的详情页包装。
 */
export function DocumentDetailRoute({ config }: { config: DocumentTypeConfig }) {
    const { id } = useParams();
    const documentId = Number(id);

    if (!Number.isInteger(documentId) || documentId <= 0) {
        return (
            <Result
                status="404"
                title="单据不存在"
                subTitle="单据编号无效。"
            />
        );
    }

    return <DocumentDetailPage config={config} documentId={documentId} />;
}
