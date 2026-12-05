import { MovementReportPage } from '../../components/reports/MovementReportPage';
import { INBOUND_CONFIG } from '../../lib/documents';

export function ReportInboundPage() {
    return (
        <MovementReportPage kind="inbound" title="入库报表" bizTypes={INBOUND_CONFIG.bizTypes} />
    );
}
