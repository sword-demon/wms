import { DocumentDetailRoute } from '../../components/documents/DocumentDetailRoute';
import { TRANSFER_CONFIG } from '../../lib/documents';

export function TransferDetailPage() {
    return <DocumentDetailRoute config={TRANSFER_CONFIG} />;
}
