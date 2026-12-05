import { MovementReportPage } from '../../components/reports/MovementReportPage';
import { OUTBOUND_CONFIG } from '../../lib/documents';

export function ReportOutboundPage() {
    return (
        <MovementReportPage kind="outbound" title="出库报表" bizTypes={OUTBOUND_CONFIG.bizTypes} />
    );
}
