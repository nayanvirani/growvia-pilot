import { useParams } from 'react-router-dom';
import { ReceiptPage } from '../lib/Receipt';

export function Receipt() {
    const { kind, id } = useParams();
    return <ReceiptPage path={`/workspace/receipts/${kind}/${id}`} back="/settings/plan" />;
}
