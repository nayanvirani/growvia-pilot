import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { day, money, number, when } from '../lib/format';
import { method } from '../lib/payments';
import { Area, Button, Card, Load, Mut, Note, Page, Pager, Pill, Row, Tabs, type Paged } from '../lib/ui';

export type Asked = {
    id: number; tenant_id: number; workspace?: string; kind: 'payment' | 'plan' | 'credits' | 'question'; status: string; plan_id: number | null; plan: { name: string } | null; months: number | null; credits: number | null;
    amount: string | null; currency: string | null; method: string | null; reference: string | null; paid_on: string | null; message: string | null; answer: string | null; created_at: string; answered_at: string | null; user: { name: string; email: string } | null;
};
const KINDS: Record<Asked['kind'], string> = { payment: 'Says it has paid', plan: 'Wants another plan', credits: 'Wants AI credits', question: 'Question' };

export function Requests() {
    const [params, setParams] = useSearchParams();
    const status = params.get('status') === 'done' ? 'done' : 'open';
    const q = useGet<Paged<Asked>>(`/requests?status=${status}&page=${params.get('page') ?? 1}`);
    return (
        <Page title="Requests" lead="What workspaces ask for. The oldest is first.">
            <Tabs items={[['Open', '/requests', status === 'open'], ['Answered', '/requests?status=done', status === 'done']]} />
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.data.length && <Card><Mut>{status === 'open' ? 'Nothing is waiting. New requests show up here and in your e-mail.' : 'Nothing answered yet.'}</Mut></Card>}
                        {d.data.map((r) => <RequestCard key={r.id} r={r} />)}
                        <Pager page={d} go={(n) => setParams({ status, page: String(n) })} />
                    </>
                )}
            </Load>
        </Page>
    );
}

export function RequestCard({ r }: { r: Asked }) {
    const { send, busy, errors } = useSend();
    const [answer, setAnswer] = useState('');
    const [writing, setWriting] = useState(r.kind === 'question');
    const open = r.status === 'open';
    const facts = [r.plan?.name, r.months && `${r.months} ${r.months === 1 ? 'month' : 'months'}`, r.credits && `${number(r.credits)} credits`, r.amount && money(r.amount, r.currency), r.method && method(r.method), r.paid_on && `paid on ${day(r.paid_on.slice(0, 10))}`].filter(Boolean).join(', ');
    const act: [string, string] | null = r.kind === 'credits' ? ['Add AI credits', 'credits'] : r.kind === 'question' ? null : ['Record the payment', 'payment'];
    return (
        <Card title={KINDS[r.kind]} action={!open && <Pill tone="ok">Answered</Pill>}>
            <p>{r.workspace && <><Link className="link font-semibold" to={`/workspaces/${r.tenant_id}`}>{r.workspace}</Link>, </>}{r.user ? `${r.user.name}, ${r.user.email}` : 'a person who left'}, {when(r.created_at)}</p>
            {facts && <p className="font-semibold break-words">{facts}</p>}
            {r.reference && <p className="break-words">Reference: <b>{r.reference}</b></p>}
            {r.message && <p className="break-words whitespace-pre-wrap">{r.message}</p>}
            {r.answer && <Note tone="ok"><p className="break-words whitespace-pre-wrap">{r.answer}</p></Note>}
            {open && (
                <>
                    {r.kind === 'payment' && <Mut small>Check first that the money arrived. Recording it also answers the request.</Mut>}
                    {writing && (
                        <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); send({ path: `/requests/${r.id}/answer`, body: { answer }, say: 'Answer sent' }); }}>
                            <Area label="Your answer" value={answer} onValue={setAnswer} error={errors.answer} required hint="Goes to the person who asked, in the app and by e-mail" />
                            <Row><Button submit kind={act ? 'plain' : 'main'} busy={busy}>Send answer</Button></Row>
                        </form>
                    )}
                    {act && <Row><Button kind="main" to={`/workspaces/${r.tenant_id}/${act[1]}?request=${r.id}`}>{act[0]}</Button>{!writing && <Button onClick={() => setWriting(true)}>Answer without recording</Button>}</Row>}
                </>
            )}
        </Card>
    );
}
