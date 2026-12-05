import { DocumentFormRoute } from '../../components/documents/DocumentFormRoute';
import { TRANSFER_CONFIG } from '../../lib/documents';

export function TransferFormPage() {
    return <DocumentFormRoute config={TRANSFER_CONFIG} />;
}
