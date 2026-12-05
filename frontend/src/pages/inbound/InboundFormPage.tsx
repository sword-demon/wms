import { DocumentFormRoute } from '../../components/documents/DocumentFormRoute';
import { INBOUND_CONFIG } from '../../lib/documents';

export function InboundFormPage() {
    return <DocumentFormRoute config={INBOUND_CONFIG} />;
}
