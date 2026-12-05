import { DocumentFormRoute } from '../../components/documents/DocumentFormRoute';
import { MOVE_CONFIG } from '../../lib/documents';

export function MoveFormPage() {
    return <DocumentFormRoute config={MOVE_CONFIG} />;
}
