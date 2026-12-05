import { DocumentDetailRoute } from '../../components/documents/DocumentDetailRoute';
import { OUTBOUND_CONFIG } from '../../lib/documents';

export function OutboundDetailPage() {
    return <DocumentDetailRoute config={OUTBOUND_CONFIG} />;
}
