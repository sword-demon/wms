import { DocumentListPage } from '../../components/documents/DocumentListPage';
import { MOVE_CONFIG } from '../../lib/documents';

export function MoveListPage() {
    return <DocumentListPage config={MOVE_CONFIG} />;
}
