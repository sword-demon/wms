import { DocumentDetailRoute } from '../../components/documents/DocumentDetailRoute';
import { INBOUND_CONFIG } from '../../lib/documents';

export function InboundDetailPage() {
    return <DocumentDetailRoute config={INBOUND_CONFIG} />;
}
