import { DocumentListPage } from '../../components/documents/DocumentListPage';
import { INBOUND_CONFIG } from '../../lib/documents';

export function InboundListPage() {
    return <DocumentListPage config={INBOUND_CONFIG} />;
}
