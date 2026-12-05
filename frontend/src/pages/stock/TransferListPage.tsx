import { DocumentListPage } from '../../components/documents/DocumentListPage';
import { TRANSFER_CONFIG } from '../../lib/documents';

export function TransferListPage() {
    return <DocumentListPage config={TRANSFER_CONFIG} />;
}
