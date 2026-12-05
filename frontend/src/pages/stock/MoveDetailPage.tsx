import { DocumentDetailRoute } from '../../components/documents/DocumentDetailRoute';
import { MOVE_CONFIG } from '../../lib/documents';

export function MoveDetailPage() {
    return <DocumentDetailRoute config={MOVE_CONFIG} />;
}
