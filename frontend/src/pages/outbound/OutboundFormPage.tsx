import { DocumentFormRoute } from '../../components/documents/DocumentFormRoute';
import { OUTBOUND_CONFIG } from '../../lib/documents';

export function OutboundFormPage() {
    return <DocumentFormRoute config={OUTBOUND_CONFIG} />;
}
