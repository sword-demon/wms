import { DocumentListPage } from '../../components/documents/DocumentListPage';
import { OUTBOUND_CONFIG } from '../../lib/documents';

export function OutboundListPage() {
    return <DocumentListPage config={OUTBOUND_CONFIG} />;
}
